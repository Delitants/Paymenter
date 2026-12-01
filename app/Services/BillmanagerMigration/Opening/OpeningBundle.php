<?php

namespace App\Services\BillmanagerMigration\Opening;

use App\Services\BillmanagerMigration\ImportContext;
use App\Services\BillmanagerMigration\Snapshot;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class OpeningBundle
{
    private const LINEAGE_FIELDS = ['source_capture_id', 'control_epoch_sha256', 'capture_fence_sha256', 'capture_acceptance_sha256', 'preparation_history_sha256'];

    private const CAPTURE_REFERENCES = ['control_epoch', 'capture_fence', 'capture_fence_signature', 'collector_receipt', 'capture_history', 'capture_acceptance', 'capture_acceptance_signature', 'preparation_history'];

    /** @var array{identity:array{string,string,string},snapshot:Snapshot}|null */
    private static ?array $parsedSnapshot = null;

    private ?OpeningBackupFile $backupFile = null;

    private function __construct(private readonly array $data, private readonly string $hash, private readonly string $path, private readonly int $device, private readonly int $inode) {}

    public static function load(string $bundlePath): self
    {
        $file = PrivateProofFile::read($bundlePath, 0);
        $data = StrictProofJson::decode($file['bytes']);
        $full = ($data['purpose'] ?? '') === 'billmanager-inactive-opening-bundle';
        if (!$full && ($data['purpose'] ?? '') !== 'billmanager-inactive-opening-input') {
            throw new RuntimeException('Unknown opening input purpose.');
        }
        $version = $data['schema_version'] ?? null;
        if (!in_array($version, $full ? [1, 2, 3] : [1, 2], true)) {
            throw new RuntimeException('Unsupported opening input or bundle version.');
        }
        $activity = $version === ($full ? 3 : 2);
        $cutoffField = $activity ? 'activity_cutoff' : 'login_cutoff';
        $lineage = $full && $version >= 2;
        ProofSchema::keys($data, ['schema_version', 'purpose', 'source_identity', $cutoffField, 'activation_cutoff', 'source_timezone', 'import_id', 'scope', 'references',
            ...($full ? ['target_identity', 'baseline_sql_sha256', 'release_sha256', 'freeze_id', 'freeze_receipt_sha256', 'policy_sha256', 'scope_fingerprint'] : []), ...($lineage ? self::LINEAGE_FIELDS : [])]);
        if (!is_string($data['source_identity']) || $data['source_identity'] === '' || strlen($data['source_identity']) > 45 ||
            !is_int($data['import_id']) || $data['import_id'] < 1 || !is_array($data['scope']) || !array_is_list($data['scope']) || !is_array($data['references'])) {
            throw new RuntimeException('Invalid opening input identity.');
        }
        foreach ([$cutoffField, 'activation_cutoff'] as $key) {
            $date = is_string($data[$key]) ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $data[$key]) : false;
            if (!$date || $date->format('Y-m-d H:i:s') !== $data[$key]) {
                throw new RuntimeException('Invalid source-local opening cutoff.');
            }
        }
        if ($activity && $data['activation_cutoff'] !== $data[$cutoffField]) {
            throw new RuntimeException('Activation must use the approved activity cutoff.');
        }
        if ($data['activation_cutoff'] < $data[$cutoffField]) {
            throw new RuntimeException('Activation cannot expand archive retention.');
        }
        $required = ['snapshot', 'snapshot_checksum', 'policy', 'population_review'];
        if ($full) {
            array_push($required, 'preparation_input', 'preparation', 'target_inventory', 'target_sql', 'backup_acceptance', 'backup_signature', 'release', 'release_signature', 'freeze_receipt', 'freeze_signature');
            foreach (['baseline_sql_sha256', 'release_sha256', 'freeze_receipt_sha256', 'policy_sha256', 'scope_fingerprint'] as $key) {
                ProofSchema::hash($data[$key]);
            }
            if (!is_array($data['target_identity']) || !$data['target_identity'] || !is_string($data['freeze_id']) || $data['freeze_id'] === '') {
                throw new RuntimeException('Executable opening target and freeze identity are missing.');
            }
            if ($lineage) {
                ProofSchema::openingTargetIdentity($data['target_identity']);
                if (!is_string($data['source_capture_id']) || $data['source_capture_id'] === '' || strlen($data['source_capture_id']) > 128 || str_contains($data['source_capture_id'], "\0")) {
                    throw new RuntimeException('Exact source capture identity is required.');
                }
                foreach (array_slice(self::LINEAGE_FIELDS, 1) as $field) {
                    ProofSchema::hash($data[$field]);
                }
                array_push($required, ...self::CAPTURE_REFERENCES);
            }
        }
        ProofSchema::keys($data['references'], $required);
        $bundle = new self($data, $file['sha256'], $bundlePath, $file['device'], $file['inode']);
        $graph = new ControlProofGraph;
        // snapshot() verifies both of these original files before use.
        foreach (array_diff($required, ['snapshot', 'snapshot_checksum']) as $name) {
            $kind = $bundle->controlKind($name);
            if ($kind !== null) {
                $graph->read($bundle->referenceRecord($name), $kind);
            } else {
                $bundle->reference($name);
            }
        }
        $snapshot = $bundle->snapshot();
        if ($snapshot->sourceTimezone() !== $data['source_timezone'] || !is_string($data['source_timezone'])) {
            throw new RuntimeException('Source timezone is not bound.');
        }
        try {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|\+00:00)$/D', $snapshot->capturedAt())) {
                throw new RuntimeException('Invalid source capture UTC.');
            }
            $captured = new \DateTimeImmutable($snapshot->capturedAt());
            $localCapture = $captured->setTimezone(new \DateTimeZone($data['source_timezone']));
        } catch (\Throwable $e) {
            throw new RuntimeException('Invalid source capture clock.', previous: $e);
        }
        if ($activity && $data[$cutoffField] > $localCapture->format('Y-m-d H:i:s')) {
            throw new RuntimeException('Activity cutoff is after the source capture.');
        }
        if (!$activity && $localCapture->modify('-2 years')->format('Y-m-d H:i:s') !== $data['activation_cutoff']) {
            throw new RuntimeException('Activation must use the frozen rolling two-year cutoff.');
        }
        $bundle->contextForSnapshot($snapshot);
        $bundle->policy();

        return $bundle;
    }

    public function digest(): string
    {
        $this->assertCurrent();

        return $this->hash;
    }

    public function data(): array
    {
        $this->assertCurrent();

        return $this->data;
    }

    public function executable(): bool
    {
        return $this->data['purpose'] === 'billmanager-inactive-opening-bundle';
    }

    public function usesCaptureLineage(): bool
    {
        return $this->executable() && $this->data['schema_version'] >= 2;
    }

    public function eligibilityCutoffField(): string
    {
        return array_key_exists('activity_cutoff', $this->data) ? 'activity_cutoff' : 'login_cutoff';
    }

    public function accounts(): array
    {
        $this->assertCurrent();

        return $this->data['scope'];
    }

    public function target(): array
    {
        $this->assertCurrent();

        return $this->data['target_identity'] ?? [];
    }

    public function assertCurrent(): void
    {
        $current = PrivateProofFile::read($this->path, 0);
        if ($current['sha256'] !== $this->hash || $current['device'] !== $this->device || $current['inode'] !== $this->inode) {
            throw new RuntimeException('Loaded opening bundle bytes or identity changed.');
        }
    }

    public function reference(string $name, bool $fresh = false): string
    {
        $ref = $this->referenceRecord($name);
        $kind = $this->controlKind($name);
        if ($kind !== null) {
            (new ControlProofGraph)->read($ref, $kind);

            return $ref['path'];
        }
        $file = $name === 'target_sql' ? $this->backupFile()->fingerprint(fresh: $fresh) : PrivateProofFile::fingerprint($ref['path'], 0);
        if (!hash_equals($ref['sha256'], $file['sha256'])) {
            throw new RuntimeException('Opening evidence bytes changed.');
        }

        return $ref['path'];
    }

    public function backupFile(): OpeningBackupFile
    {
        $reference = $this->referenceRecord('target_sql');

        return $this->backupFile ??= new OpeningBackupFile($reference['path']);
    }

    /** @return array{path:string,sha256:string} Reference syntax only, not target verification. */
    public function referenceRecord(string $name): array
    {
        $this->assertCurrent();
        $ref = $this->data['references'][$name] ?? throw new RuntimeException('Missing opening evidence reference.');
        if (!is_array($ref)) {
            throw new RuntimeException('Invalid opening reference.');
        }
        ProofSchema::keys($ref, ['path', 'sha256']);
        if (!is_string($ref['path']) || $ref['path'] === '' || $ref['path'][0] !== '/' || str_contains($ref['path'], '://') || str_contains($ref['path'], "\0") || str_contains($ref['path'], '/../') || str_contains($ref['path'], '/./')) {
            throw new RuntimeException('Invalid opening reference path.');
        }
        ProofSchema::hash($ref['sha256']);

        return $ref;
    }

    private function controlKind(string $name): ?string
    {
        if ($this->usesCaptureLineage() && in_array($name, [...self::CAPTURE_REFERENCES, 'freeze_receipt', 'freeze_signature', 'backup_acceptance', 'backup_signature', 'release', 'release_signature'], true)) {
            return in_array($name, ['capture_history', 'preparation_history'], true) ? 'history' : 'control';
        }

        return null;
    }

    public function snapshot(): Snapshot
    {
        $reference = $this->referenceRecord('snapshot');
        $checksum = $this->referenceRecord('snapshot_checksum');
        if ($checksum['path'] !== $reference['path'] . '.sha256') {
            throw new RuntimeException('Snapshot checksum path conflicts.');
        }
        $sidecar = PrivateProofFile::read($checksum['path'], 0);
        if (!hash_equals($checksum['sha256'], $sidecar['sha256']) || trim($sidecar['bytes']) !== $reference['sha256']) {
            throw new RuntimeException('Opening snapshot checksum changed.');
        }
        $cutoffField = $this->eligibilityCutoffField();
        $identity = [$reference['sha256'], $this->data['source_identity'], $this->data[$cutoffField], $cutoffField === 'activity_cutoff'];
        $cached = self::$parsedSnapshot;
        $same = $cached !== null && $cached['identity'] === $identity;
        // Revalidate the exact current bytes and their custody on every call.
        // Only the decoding of an already verified original can be reused.
        $file = $same ? PrivateProofFile::fingerprint($reference['path'], 0) : PrivateProofFile::read($reference['path'], 0);
        if (!hash_equals($reference['sha256'], $file['sha256'])) {
            throw new RuntimeException('Opening evidence bytes changed.');
        }
        if ($same) {
            return $cached['snapshot'];
        }
        StrictProofJson::decode($file['bytes']);
        $snapshot = Snapshot::fromBytes($file['bytes'], ...$identity);
        self::$parsedSnapshot = ['identity' => $identity, 'snapshot' => $snapshot];

        return $snapshot;
    }

    /** @return array{Snapshot, ImportContext} */
    public function snapshotAndContext(): array
    {
        $snapshot = $this->snapshot();

        return [$snapshot, $this->contextForSnapshot($snapshot)];
    }

    public function context(): ImportContext
    {
        return $this->contextForSnapshot($this->snapshot());
    }

    private function contextForSnapshot(Snapshot $snapshot): ImportContext
    {
        $row = DB::table('billmanager_imports')->where(['source_host' => $this->data['source_identity'], 'snapshot_sha256' => $snapshot->checksum()])->sole();
        if ($row->id !== $this->data['import_id']) {
            throw new RuntimeException('The exact selected financial import changed.');
        }

        return new ImportContext($row->id, $row->source_host);
    }

    public function policy(): array
    {
        $bytes = PrivateProofFile::read($this->reference('policy'), 0)['bytes'];
        $policy = StrictProofJson::decode($bytes);
        $hasRetention = array_key_exists('retained_source_account_ids', $policy);
        ProofSchema::keys($policy, ['schema_version', 'purpose', 'inactive_only', 'credit_limit_policy', 'rounding', 'shared_access', 'currencies', 'reviewed_reasons',
            ...($hasRetention ? ['retained_source_account_ids'] : [])]);
        if ($policy['schema_version'] !== 1 || $policy['purpose'] !== 'inactive-opening-policy' || $policy['inactive_only'] !== true || $policy['credit_limit_policy'] !== 'preserve' ||
            $policy['rounding'] !== 'positive_half_up_cents_debt_exact_four' || $policy['shared_access'] !== 'owner_spend_members_read_only' ||
            !is_array($policy['currencies']) || !array_is_list($policy['currencies']) || !$policy['currencies'] || !is_array($policy['reviewed_reasons']) || !array_is_list($policy['reviewed_reasons']) ||
            array_diff($policy['reviewed_reasons'], ['debt', 'credit_limit_activation', 'shared_account', 'below_native_precision'])) {
            throw new RuntimeException('Unsupported inactive opening policy.');
        }
        foreach ($policy['currencies'] as $code) {
            if (!is_string($code) || !preg_match('/^[A-Z]{3}$/D', $code)) {
                throw new RuntimeException('Invalid policy currency.');
            }
        }
        if ($hasRetention) {
            $ids = json_decode($bytes, flags: JSON_THROW_ON_ERROR)->retained_source_account_ids;
            if ($this->eligibilityCutoffField() !== 'activity_cutoff' || !is_array($ids)) {
                throw new RuntimeException('Retained source accounts require a list in an activity opening policy.');
            }
            $seen = [];
            foreach ($ids as $id) {
                if (!is_string($id) || !preg_match('/^[1-9][0-9]*$/D', $id) || isset($seen[$id])) {
                    throw new RuntimeException('Retained source accounts must be unique source identifiers.');
                }
                $seen[$id] = true;
            }
        }
        if ($this->executable() && $this->data['policy_sha256'] !== hash('sha256', CanonicalPolicy::bytes($policy))) {
            throw new RuntimeException('Canonical policy changed.');
        }

        return $policy;
    }
}
