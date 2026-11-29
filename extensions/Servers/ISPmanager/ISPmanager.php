<?php

namespace Paymenter\Extensions\Servers\ISPmanager;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\ReadOnlyServer;
use App\Models\BillmanagerRecord;
use App\Models\Service;
use App\Services\BillmanagerMigration\MigrationHold;
use App\Services\Providers\XmlResponse;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use SimpleXMLElement;
use Throwable;

#[ExtensionMeta(name: 'ISPmanager', description: 'Hosting account provisioning, status, suspension and reactivation', version: '0.3.0', author: 'Paymenter Community')]
class ISPmanager extends ReadOnlyServer
{
    public const LIFECYCLE_JOB_TIMEOUT = 85;

    private const LIFECYCLE_REQUEST_TIMEOUT = 12;

    private const PENDING_OPERATION = 'ispmanager_pending_operation';

    private const PROVISIONING = 'ispmanager_provisioning';

    public function getConfig($values = []): array
    {
        $fields = [
            ['name' => 'url', 'label' => 'Manager HTTPS endpoint', 'type' => 'text', 'required' => true],
            ['name' => 'username', 'label' => 'Reseller username', 'type' => 'text', 'required' => true],
            ['name' => 'password', 'label' => 'Reseller password', 'type' => 'password', 'encrypted' => true, 'required' => true],
        ];
        if (static::class === self::class) {
            $fields[] = ['name' => 'lifecycle_enabled', 'label' => 'Enable suspension and reactivation', 'type' => 'checkbox', 'default' => false];
            $fields[] = ['name' => 'lifecycle_endpoint', 'label' => 'Confirmed lifecycle HTTPS endpoint', 'type' => 'text', 'encrypted' => true];
        }

        return $fields;
    }

    public function getProductConfig($values = []): array
    {
        if (static::class !== self::class) {
            return [];
        }

        return [
            ['name' => 'ispmanager_preset', 'label' => 'ISPmanager template', 'type' => 'text', 'default' => $values['ispmanager_preset'] ?? null],
            ['name' => 'ispmanager_min_disk_gib', 'label' => 'Included storage (GiB)', 'type' => 'number', 'min_value' => 1,
                'database_type' => 'integer', 'default' => $values['ispmanager_min_disk_gib'] ?? null],
            ['name' => 'ispmanager_max_disk_gib', 'label' => 'Maximum storage (GiB)', 'type' => 'number', 'min_value' => 1,
                'database_type' => 'integer', 'default' => $values['ispmanager_max_disk_gib'] ?? null],
            ['name' => 'ispmanager_shell_option', 'label' => 'Allow checkout SSH selection', 'type' => 'checkbox',
                'default' => (bool) ($values['ispmanager_shell_option'] ?? false)],
        ];
    }

    public function createServer(Service $service, $settings = [], $properties = []): array
    {
        MigrationHold::assertAllowed($service, 'create');
        try {
            return Cache::lock('ispmanager:provision:'.$service->id, 120)->block(6, function () use ($service) {
                $current = $service->fresh(['product.server.settings', 'product.settings', 'configs.configOption', 'configs.configValue']);
                if (!$current) {
                    throw new RuntimeException('Provider service no longer exists');
                }
                MigrationHold::assertAllowed($current, 'create');
                $server = $current->product?->server;
                if (static::class !== self::class || $server?->extension !== 'ISPmanager' || !$server->enabled
                    || $current->status !== Service::STATUS_ACTIVE) {
                    $this->unavailable($current, 'create');
                }
                $client = new self($server->settings->pluck('value', 'key')->all());
                $endpoint = XmlResponse::httpsEndpoint((string) $client->config('url'));
                $owner = (string) $client->config('username');
                if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/D', $owner)) {
                    throw new RuntimeException('An ISPmanager reseller is required for provisioning');
                }
                $form = $this->hostingForm($current);
                $identity = [
                    'endpoint' => $endpoint, 'server' => $server->id, 'user' => $current->user_id,
                    'product' => $current->product_id, 'owner' => $owner, 'form' => $form,
                ];
                $pending = $this->provisioningState($current);
                if ($pending !== null && $pending['identity'] !== $identity) {
                    throw new RuntimeException('ISPmanager provisioning settings changed after the first attempt');
                }
                if ($pending === null) {
                    if ($current->properties()->whereIn('key', ['provider_username', 'provider_owner'])->exists()
                        || $this->hasImportedIdentity($current)) {
                        throw new RuntimeException('An existing ISPmanager account cannot be provisioned again');
                    }
                    $pending = [
                        'identity' => $identity, 'username' => 'pm'.bin2hex(random_bytes(7)),
                        'marker' => 'Paymenter-'.bin2hex(random_bytes(16)),
                        'password' => 'Aa1!'.bin2hex(random_bytes(24)), 'confirmed' => false,
                    ];
                    $client->verifyUserTemplate($form['preset']);
                    foreach ($client->inventory() as $account) {
                        if (strcasecmp($account['username'], $pending['username']) === 0) {
                            throw new RuntimeException('The generated ISPmanager account name already exists');
                        }
                    }
                    $current->properties()->create(['key' => self::PROVISIONING, 'value' => Crypt::encryptString(json_encode($pending, JSON_THROW_ON_ERROR))]);
                    try {
                        $client->request('user.edit', [
                            'name' => $pending['username'], 'owner' => $owner, 'comment' => $pending['marker'],
                            'passwd' => $pending['password'], 'confirm' => $pending['password'], 'sok' => 'ok',
                        ] + $form, self::LIFECYCLE_REQUEST_TIMEOUT);
                    } catch (RuntimeException) {
                        // A missing acknowledgement does not establish whether the account was created.
                    }
                }
                if (!$pending['confirmed']) {
                    $client->confirmProvisioning($pending);
                    DB::transaction(function () use ($current, $owner, $endpoint, $pending) {
                        $locked = Service::whereKey($current->id)->with([
                            'product.server.settings', 'product.settings', 'configs.configOption', 'configs.configValue',
                        ])->lockForUpdate()->sole();
                        MigrationHold::assertAllowed($locked, 'create');
                        $server = $locked->product?->server;
                        $settings = $server?->settings->pluck('value', 'key')->all() ?? [];
                        if ($locked->status !== Service::STATUS_ACTIVE || $locked->product_id !== $current->product_id
                            || $locked->user_id !== $current->user_id || $server?->id !== $pending['identity']['server']
                            || $server->extension !== 'ISPmanager' || !$server->enabled
                            || ($settings['username'] ?? null) !== $owner || XmlResponse::httpsEndpoint((string) ($settings['url'] ?? '')) !== $endpoint
                            || $this->hostingForm($locked) !== $pending['identity']['form']
                            || $locked->properties()->whereIn('key', ['provider_username', 'provider_owner'])->exists()
                            || $this->provisioningState($locked) !== $pending) {
                            throw new RuntimeException('ISPmanager provisioning ownership changed during the request');
                        }
                        foreach (['provider_username' => $pending['username'], 'provider_owner' => $owner,
                            'ispmanager_panel_url' => $endpoint,
                            'ispmanager_password_encrypted' => Crypt::encryptString($pending['password'])] as $key => $value) {
                            $locked->properties()->create(['key' => $key, 'value' => $value]);
                        }
                        unset($pending['password']);
                        $pending['confirmed'] = true;
                        $locked->properties()->where('key', self::PROVISIONING)
                            ->update(['value' => Crypt::encryptString(json_encode($pending, JSON_THROW_ON_ERROR))]);
                    });
                } elseif ($this->accountIdentity($current) !== [$pending['username'], $owner]) {
                    throw new RuntimeException('The saved ISPmanager account binding changed');
                }

                return ['username' => $pending['username'], 'panel_url' => $endpoint, 'credentials_url' => route('services.credentials', $current)];
            });
        } catch (LockTimeoutException) {
            throw new RuntimeException('Another operation is already provisioning this ISPmanager account');
        }
    }

    private function hostingForm(Service $service): array
    {
        $settings = $service->product->settings->pluck('value', 'key')->all();
        $preset = (string) ($settings['ispmanager_preset'] ?? '');
        $min = filter_var($settings['ispmanager_min_disk_gib'] ?? null, FILTER_VALIDATE_INT);
        $max = filter_var($settings['ispmanager_max_disk_gib'] ?? null, FILTER_VALIDATE_INT);
        $choices = [];
        $keys = ['ispmanager_disk_gib', 'ispmanager_allow_shell'];
        $options = $service->product->configOptions()->whereIn('env_variable', $keys)->pluck('config_options.id')->all();
        foreach ($service->configs as $config) {
            $key = $config->configOption?->env_variable;
            if (in_array($key, $keys, true)) {
                if (isset($choices[$key]) || !in_array($config->config_option_id, $options, true)
                    || $config->configValue?->parent_id !== $config->config_option_id) {
                    throw new RuntimeException('The ISPmanager order contains an invalid option');
                }
                $choices[$key] = (string) $config->configValue->env_variable;
            }
        }
        $quota = filter_var($choices['ispmanager_disk_gib'] ?? $min, FILTER_VALIDATE_INT);
        $shell = $choices['ispmanager_allow_shell'] ?? '0';
        if (!preg_match('/^[\pL\pN .@_-]{1,64}$/uD', $preset) || !$min || !$max || $min < 1 || $max > 100000
            || $quota === false || $quota < $min || $quota > $max || !in_array($shell, ['0', '1'], true)
            || ($shell === '1' && !filter_var($settings['ispmanager_shell_option'] ?? false, FILTER_VALIDATE_BOOLEAN))) {
            throw new RuntimeException('The ISPmanager template or service limits are invalid');
        }

        return ['preset' => $preset, 'limit_quota' => (string) ($quota*1024), 'limit_shell' => $shell === '1' ? 'on' : 'off'];
    }

    private function provisioningState(Service $service): ?array
    {
        $rows = $service->properties()->where('key', self::PROVISIONING)->limit(2)->pluck('value');
        if ($rows->isEmpty()) {
            return null;
        }
        if ($rows->count() !== 1) {
            throw new RuntimeException('Duplicate ISPmanager provisioning state');
        }

        return json_decode(Crypt::decryptString($rows->sole()), true, flags: JSON_THROW_ON_ERROR);
    }

    private function verifyUserTemplate(string $preset): void
    {
        $levels = [];
        foreach ($this->request('preset', timeout: self::LIFECYCLE_REQUEST_TIMEOUT)->elem as $row) {
            if ((string) $row->name === $preset) {
                $levels[] = (string) $row->level;
            }
        }
        if ($levels !== ['16']) {
            throw new RuntimeException('The ISPmanager template must identify one ordinary user template');
        }
    }

    private function confirmProvisioning(array $pending): void
    {
        try {
            $account = $this->request('user.edit', ['elid' => $pending['username']], self::LIFECYCLE_REQUEST_TIMEOUT);
            $form = $pending['identity']['form'];
            $shell = strtolower((string) $account->limit_shell);
            $confirmed = (string) $account->name === $pending['username'] && (string) $account->owner === $pending['identity']['owner']
                && (string) $account->comment === $pending['marker'] && (string) $account->preset === $form['preset']
                && (string) ($account->limit_quota ?? $account->quota) === $form['limit_quota']
                && in_array($shell, $form['limit_shell'] === 'on' ? ['on', '1'] : ['', 'off', '0'], true);
        } catch (RuntimeException) {
            $confirmed = false;
        }
        if (!$confirmed) {
            throw new RuntimeException('The new ISPmanager account could not be confirmed');
        }
    }

    private function hasImportedIdentity(Service $service): bool
    {
        return DB::table('billmanager_mappings')->where('source_table', 'items')
            ->where('target_table', 'services')->where('target_id', $service->id)->exists();
    }

    private function request(string $function, array $parameters = [], int $timeout = 30): SimpleXMLElement
    {
        $url = XmlResponse::httpsEndpoint((string) $this->config('url'));
        if (!$this->config('username') || !$this->config('password')) {
            throw new RuntimeException('Provider credentials are not configured');
        }
        try {
            $response = Http::asForm()->connectTimeout(10)->timeout($timeout)->withOptions(['verify' => true, 'allow_redirects' => false])
                ->post($url, ['func' => $function, 'out' => 'xml', 'authinfo' => $this->config('username') . ':' . $this->config('password')] + $parameters);
        } catch (Throwable) {
            throw new RuntimeException('Provider request failed; account status is unknown');
        }
        if (!$response->successful()) {
            throw new RuntimeException('Provider request rejected (HTTP ' . $response->status() . ')');
        }
        $xml = XmlResponse::parse($response->body());
        if ($xml->getName() !== 'doc') {
            throw new RuntimeException('Provider XML response is invalid');
        }

        return $xml;
    }

    private function accountStatus(SimpleXMLElement $row, bool $lifecycle): string
    {
        if (!isset($row->active)) {
            return 'suspended';
        }

        return match (strtolower(trim((string) $row->active))) {
            '', '1', 'on', 'true', 'yes' => 'active',
            '0', 'off', 'false', 'no' => 'suspended',
            // A legacy active marker is enough for display. A write requires a known status.
            default => $lifecycle ? throw new RuntimeException('Provider account status is invalid') : 'active',
        };
    }

    public function getResourceInventory(): array
    {
        return $this->inventory();
    }

    private function inventory(bool $lifecycle = false, bool $includeMarker = false): array
    {
        $resources = [];
        foreach ($this->request('user', timeout: $lifecycle ? self::LIFECYCLE_REQUEST_TIMEOUT : 30)->elem as $row) {
            if (!isset($row->name, $row->owner)) {
                throw new RuntimeException('Provider account identity is incomplete');
            }
            $status = $lifecycle || static::class === self::class
                ? $this->accountStatus($row, $lifecycle)
                : (isset($row->active) ? 'active' : 'suspended');
            $identity = ['username' => (string) $row->name, 'owner' => (string) $row->owner, 'status' => $status, 'plan' => (string) $row->preset];
            $resources[] = $includeMarker ? $identity + ['marker' => (string) $row->comment] : $identity;
        }

        return $resources;
    }

    public function testConfig(): bool|string
    {
        try {
            $this->getResourceInventory();

            return true;
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
    }

    private function accountIdentity(Service $service): array
    {
        $rows = $service->properties()->whereIn('key', ['provider_username', 'provider_owner'])->get();
        $p = $rows->pluck('value', 'key')->all();
        if ($service->product?->server?->extension !== class_basename(static::class) || $rows->count() !== 2
            || empty($p['provider_username']) || empty($p['provider_owner'])) {
            throw new RuntimeException('Provider account identity is not configured');
        }

        return [$p['provider_username'], $p['provider_owner']];
    }

    private function matchingAccount(string $username, string $owner, bool $lifecycle = false, ?string $marker = null): array
    {
        $matches = array_values(array_filter($this->inventory($lifecycle, $marker !== null), fn ($row) => $row['username'] === $username));
        if (count($matches) !== 1 || $matches[0]['owner'] !== $owner || ($marker !== null && $matches[0]['marker'] !== $marker)) {
            throw new RuntimeException('Provider account identity conflicts or is missing');
        }

        return $matches[0];
    }

    public function getServerInfo(Service $service): array
    {
        $account = $this->matchingAccount(...$this->accountIdentity($service));

        return ['username' => $account['username'], 'status' => $account['status'], 'plan' => $account['plan']];
    }

    public function suspendServer(Service $service, $settings = [], $properties = []): void
    {
        $this->setAccountStatus($service, Service::STATUS_SUSPENDED);
    }

    public function unsuspendServer(Service $service, $settings = [], $properties = []): void
    {
        $this->setAccountStatus($service, Service::STATUS_ACTIVE);
    }

    public function applyQueuedSuspension(Service $service, bool $suspended): bool
    {
        return $this->setAccountStatus($service, $suspended ? Service::STATUS_SUSPENDED : Service::STATUS_ACTIVE, queued: true);
    }

    private function lifecycleBinding(Service $service, string $status, bool $queued): ?array
    {
        $current = $service->fresh(['product.server.settings']);
        if (!$current) {
            throw new RuntimeException('Provider service no longer exists');
        }
        $operation = $status === Service::STATUS_SUSPENDED ? 'suspend' : 'unsuspend';
        MigrationHold::assertAllowed($current, $operation);
        // A service may be cancelled in the same cron transaction that suspends it.
        $expectedStatuses = $status === Service::STATUS_SUSPENDED ? [Service::STATUS_SUSPENDED, Service::STATUS_CANCELLED] : [Service::STATUS_ACTIVE];
        if ($queued && !in_array($current->status, $expectedStatuses, true)) {
            return null;
        }
        $server = $current->product?->server;
        if (static::class !== self::class || $server?->extension !== 'ISPmanager' || !$server->enabled) {
            $this->unavailable($current, $operation);
        }
        $settings = $server->settings->pluck('value', 'key')->all();
        if (!in_array($settings['lifecycle_enabled'] ?? false, [true, 1, '1'], true)) {
            $this->unavailable($current, $operation);
        }
        $endpoint = XmlResponse::httpsEndpoint((string) ($settings['url'] ?? ''));
        if (empty($settings['lifecycle_endpoint']) || XmlResponse::httpsEndpoint($settings['lifecycle_endpoint']) !== $endpoint) {
            throw new RuntimeException('The ISPmanager lifecycle endpoint must be confirmed');
        }

        [$username, $owner] = $this->accountIdentity($current);
        if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}$/D', $username)) {
            throw new RuntimeException('Provider account identity must identify one account');
        }
        $binding = ['server_id' => (int) $server->id, 'extension' => 'ISPmanager', 'username' => $username, 'owner' => $owner];
        if (($provisioned = $this->provisioningState($current)) !== null && !$this->hasImportedIdentity($current)) {
            $identity = $provisioned['identity'];
            if (!$provisioned['confirmed'] || $provisioned['username'] !== $username || $identity['owner'] !== $owner
                || $identity['server'] !== $server->id || $identity['endpoint'] !== $endpoint
                || $identity['user'] !== $current->user_id || $identity['product'] !== $current->product_id) {
                throw new RuntimeException('The ISPmanager account does not match its provisioning record');
            }
            $binding['marker'] = $provisioned['marker'];
        } else {
            $this->verifyImportedBinding($current, $binding);
        }

        $origin = $this->panelOrigin($endpoint);
        $duplicate = Service::query()->whereKeyNot($current->id)
            ->whereHas('product.server', fn ($query) => $query->whereIn('extension', ['ISPmanager', 'DNSmanager']))
            ->whereHas('properties', fn ($query) => $query->where('key', 'provider_username')->where('value', $username))
            ->with('product.server.settings')->get()
            ->contains(fn (Service $other) => $this->panelOrigin((string) $other->product->server->settings->firstWhere('key', 'url')?->value) === $origin);
        if ($duplicate) {
            throw new RuntimeException('Duplicate provider account binding on the same panel');
        }

        ksort($settings);

        return $binding + ['origin' => $origin, 'settings' => $settings];
    }

    private function panelOrigin(string $url): string
    {
        $parts = parse_url(XmlResponse::httpsEndpoint($url));

        return strtolower(rtrim($parts['host'], '.')) . ':' . ($parts['port'] ?? 443);
    }

    private function verifyImportedBinding(Service $service, array $binding): void
    {
        $mapping = DB::table('billmanager_mappings')->where('source_table', 'items')
            ->where('target_table', 'services')->where('target_id', $service->id)->sole();
        $record = BillmanagerRecord::query()
            ->join('billmanager_imports', 'billmanager_imports.id', '=', 'billmanager_records.import_id')
            ->where('billmanager_imports.source_host', $mapping->source_host)
            ->where('billmanager_records.source_table', 'provider_bindings')->where('billmanager_records.source_id', $mapping->source_id)
            ->orderByDesc('billmanager_records.import_id')->first(['billmanager_records.*']);
        try {
            $matches = $record?->payload === $binding;
        } catch (DecryptException) {
            $matches = false;
        }
        if (!$matches || !DB::table('billmanager_accounts')->where('source_account_id', $record->source_account_id)
            ->where('owner_user_id', $service->user_id)->exists()) {
            throw new RuntimeException('Provider account does not match its imported binding');
        }
    }

    private function setAccountStatus(Service $service, string $status, bool $queued = false): bool
    {
        $binding = $this->lifecycleBinding($service, $status, $queued);
        if ($binding === null) {
            return false;
        }

        $client = new self($binding['settings']);
        ['username' => $username, 'owner' => $owner, 'origin' => $origin] = $binding;
        $marker = $binding['marker'] ?? null;
        $lock = Cache::lock('ispmanager:lifecycle:' . hash('sha256', $origin . "\n" . strtolower($username)), 120);
        $identity = [$binding['server_id'], XmlResponse::httpsEndpoint($binding['settings']['url']), $username, $owner];
        if ($marker !== null) {
            $identity[] = $marker;
        }
        $fingerprint = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
        try {
            // Three requests take up to 36 seconds. A later job can wait for an in-flight change.
            return $lock->block(40, function () use ($client, $username, $owner, $marker, $status, $queued, $service, $binding, $fingerprint): bool {
                $verifyBinding = function () use ($service, $status, $queued, $binding): bool {
                    $current = $this->lifecycleBinding($service, $status, $queued);
                    if ($current !== null && $current !== $binding) {
                        throw new RuntimeException('Provider account binding changed during the lifecycle operation');
                    }

                    return $current !== null;
                };
                if (!$verifyBinding()) {
                    return false;
                }
                $before = $client->matchingAccount($username, $owner, lifecycle: true, marker: $marker)['status'];
                if (!$verifyBinding()) {
                    return false;
                }
                $this->resolvePendingOperation($service, $fingerprint, $before);
                if ($before === $status) {
                    return true;
                }
                // Keep an unconfirmed attempt visible to later jobs, including after a worker exits.
                $pending = $service->properties()->create(['key' => self::PENDING_OPERATION, 'value' => $fingerprint . ':' . $status]);
                $client->changeAccountStatus($username, $owner, $status, $marker);
                $pending->delete();

                return $verifyBinding();
            });
        } catch (LockTimeoutException) {
            throw new RuntimeException('Another operation is already running for this ISPmanager account');
        }
    }

    private function resolvePendingOperation(Service $service, string $fingerprint, string $observedStatus): void
    {
        $pending = $service->properties()->where('key', self::PENDING_OPERATION)->limit(2)->get();
        if ($pending->isEmpty()) {
            return;
        }
        if ($pending->count() !== 1 || $pending->first()->value !== $fingerprint . ':' . $observedStatus) {
            throw new RuntimeException('An earlier ISPmanager operation is still unconfirmed');
        }
        $pending->first()->delete();
    }

    private function changeAccountStatus(string $username, string $owner, string $status, ?string $marker): void
    {
        try {
            $this->request($status === Service::STATUS_SUSPENDED ? 'user.suspend' : 'user.resume', ['elid' => $username], self::LIFECYCLE_REQUEST_TIMEOUT);
        } catch (RuntimeException) {
            // The provider may have applied the request before the response failed.
        }
        try {
            $confirmed = $this->matchingAccount($username, $owner, lifecycle: true, marker: $marker)['status'] === $status;
        } catch (RuntimeException) {
            $confirmed = false;
        }
        if (!$confirmed) {
            throw new RuntimeException('The ISPmanager account status could not be confirmed');
        }
    }

    public function getActions(Service $service): array
    {
        Gate::authorize('view', $service);
        $info = $this->getServerInfo($service);

        $actions = array_map(fn ($key) => ['type' => 'text', 'label' => ucfirst($key), 'text' => $info[$key]], array_keys($info));
        if (static::class === self::class && Gate::allows('update', $service)
            && $service->properties()->where('key', 'ispmanager_password_encrypted')->exists()) {
            $actions[] = ['type' => 'button', 'label' => 'Hosting credentials', 'url' => route('services.credentials', $service)];
        }

        return $actions;
    }
}
