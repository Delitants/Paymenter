<?php

namespace Tests\Feature\BillmanagerMigration;

use App\Helpers\ExtensionHelper;
use App\Models\ConfigOption;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use App\Services\SavedServiceCredentials;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class IspmanagerProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private function service(): Service
    {
        $fixture = $this->createProduct();
        $server = Server::create(['name' => 'Synthetic hosting', 'extension' => 'ISPmanager', 'type' => 'server', 'enabled' => true]);
        foreach (['url' => 'https://panel.example.test/manager', 'username' => 'reseller', 'password' => 'synthetic-provider-password',
            'lifecycle_enabled' => '1', 'lifecycle_endpoint' => 'https://panel.example.test/manager'] as $key => $value) {
            $server->settings()->create(['key' => $key, 'value' => $value]);
        }
        $fixture->product->update(['server_id' => $server->id]);
        foreach (['ispmanager_preset' => 'Test Hosting', 'ispmanager_min_disk_gib' => '30',
            'ispmanager_max_disk_gib' => '59', 'ispmanager_shell_option' => '1'] as $key => $value) {
            $fixture->product->settings()->create(['key' => $key, 'value' => $value]);
        }
        $s = Service::factory()->create([
            'product_id' => $fixture->product->id, 'plan_id' => $fixture->plan->id,
            'user_id' => User::factory()->create()->id, 'status' => Service::STATUS_ACTIVE,
        ]);
        foreach (['ispmanager_disk_gib' => '37', 'ispmanager_allow_shell' => '1'] as $key => $selection) {
            $option = ConfigOption::create(['name' => $key, 'type' => 'select', 'env_variable' => $key]);
            $option->products()->attach($fixture->product->id);
            $value = $option->children()->create(['name' => $selection, 'env_variable' => $selection]);
            $s->configs()->create(['config_option_id' => $option->id, 'config_value_id' => $value->id]);
        }
        Http::preventStrayRequests();

        return $s;
    }

    private function simulate(?array &$created, int &$writes, bool $loseReply = false, bool $showCreated = true): void
    {
        $active = 'on';
        Http::fake(['https://panel.example.test/manager' => function ($request) use (&$created, &$writes, &$active, $loseReply, $showCreated) {
            $data = $request->data();
            $xml = fn ($value) => Http::response($value);
            if ($data['func'] === 'preset') {
                return $xml('<doc><elem><name>Test Hosting</name><level>16</level></elem></doc>');
            }
            if ($data['func'] === 'user') {
                if (!$showCreated || $created === null) {
                    return $xml('<doc/>');
                }
                $identity = '';
                foreach (['name', 'owner', 'preset', 'comment'] as $field) {
                    $identity .= '<'.$field.'>'.htmlspecialchars($created[$field], ENT_XML1).'</'.$field.'>';
                }

                return $xml('<doc><elem>'.$identity.'<active>'.$active.'</active></elem></doc>');
            }
            if (in_array($data['func'], ['user.suspend', 'user.resume'], true)) {
                $this->assertSame($created['name'], $data['elid']);
                $active = $data['func'] === 'user.suspend' ? 'off' : 'on';

                return $xml('<doc><ok/></doc>');
            }
            $this->assertSame('user.edit', $data['func']);
            if (isset($data['sok'])) {
                $this->assertArrayNotHasKey('elid', $data);
                $created = $data;
                $writes++;
                if ($loseReply) {
                    throw new ConnectionException('synthetic lost response');
                }

                return $xml('<doc><ok/></doc>');
            }
            if (!$showCreated || $created === null) {
                return $xml('<doc><error/></doc>');
            }
            $this->assertSame($created['name'], $data['elid']);
            $result = '<doc>';
            foreach (['name', 'owner', 'preset', 'comment', 'limit_quota', 'limit_shell'] as $field) {
                $result .= '<'.$field.'>'.htmlspecialchars($created[$field], ENT_XML1).'</'.$field.'>';
            }

            return $xml($result.'</doc>');
        }]);
    }

    public function test_hosting_creation_uses_saved_tariff_and_ordered_limits_and_reconciles_a_lost_response(): void
    {
        $service = $this->service();
        $request = null;
        $writes = 0;
        $this->simulate($request, $writes, loseReply: true);

        $result = ExtensionHelper::createServer($service);
        $this->assertSame(1, $writes);
        $this->assertSame('Test Hosting', $request['preset']);
        $this->assertSame('37888', $request['limit_quota']);
        $this->assertSame('on', $request['limit_shell']);
        $this->assertSame('reseller', $request['owner']);
        $this->assertSame($request['passwd'], $request['confirm']);
        $this->assertMatchesRegularExpression('/^[a-zA-Z0-9!@#$]+$/', $request['passwd']);
        $this->assertGreaterThanOrEqual(32, strlen($request['passwd']));
        $this->assertSame($request['name'], $service->properties()->where('key', 'provider_username')->value('value'));
        $this->assertStringNotContainsString($request['passwd'], json_encode($result));
        $this->assertStringNotContainsString($request['passwd'], $service->properties()->pluck('value')->implode(' '));
        $saved = (new SavedServiceCredentials)->read($service);
        $this->assertSame($request['name'], $saved['hosting_username']);
        $this->assertSame($request['passwd'], $saved['hosting_password']);
        $this->assertSame('https://panel.example.test/manager', $saved['hosting_panel_url']);

        $this->assertSame($result, ExtensionHelper::createServer($service));
        $this->assertSame(1, $writes);

        $this->withoutVite();
        $this->actingAs($service->user)->withSession($this->loginUser($service->user));
        $this->get($result['credentials_url'])->assertOk()
            ->assertSee('Hosting credentials')->assertSee($request['name'])->assertSee($request['passwd']);
        $other = User::factory()->create();
        $this->actingAs($other)->withSession($this->loginUser($other));
        $this->get($result['credentials_url'])->assertNotFound()->assertDontSee($request['passwd']);
    }

    public function test_newly_created_account_has_lifecycle_controls_bound_to_its_provider_marker(): void
    {
        $service = $this->service();
        $request = null;
        $writes = 0;
        $this->simulate($request, $writes);
        ExtensionHelper::createServer($service);
        ExtensionHelper::suspendServer($service);
        ExtensionHelper::unsuspendServer($service);
        $this->assertCount(2, Http::recorded(fn ($call) => in_array($call['func'], ['user.suspend', 'user.resume'], true)));

        $request['comment'] = 'Changed account identity';
        try {
            ExtensionHelper::suspendServer($service);
            $this->fail('The provider identity changed');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('conflicts or is missing', $error->getMessage());
        }
        $this->assertCount(2, Http::recorded(fn ($call) => in_array($call['func'], ['user.suspend', 'user.resume'], true)));
    }

    public function test_unconfirmed_create_is_never_resubmitted_or_locally_bound(): void
    {
        $service = $this->service();
        $request = null;
        $writes = 0;
        $this->simulate($request, $writes, loseReply: true, showCreated: false);

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                ExtensionHelper::createServer($service);
                $this->fail('An unconfirmed account was accepted');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('could not be confirmed', $error->getMessage());
            }
        }

        $this->assertSame(1, $writes);
        $this->assertFalse($service->properties()->where('key', 'provider_username')->exists());
    }

    public function test_existing_provider_binding_does_not_attempt_to_provision_a_second_account(): void
    {
        $service = $this->service();
        $service->properties()->create(['key' => 'provider_username', 'value' => 'existing']);
        Http::fake();
        try {
            ExtensionHelper::createServer($service);
            $this->fail('An existing account was accepted for provisioning');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('existing ISPmanager account', $error->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_a_privileged_provider_template_is_rejected_before_any_account_write(): void
    {
        $service = $this->service();
        Http::fake(['*' => Http::response('<doc><elem><name>Test Hosting</name><level>8</level></elem></doc>')]);
        try {
            ExtensionHelper::createServer($service);
            $this->fail('A reseller template was accepted for a customer');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('ordinary user template', $error->getMessage());
        }
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['func'] === 'preset' && !isset($request['sok']));
        $this->assertFalse($service->properties()->exists());
    }
}
