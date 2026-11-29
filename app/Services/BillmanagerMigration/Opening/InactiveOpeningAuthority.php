<?php

namespace App\Services\BillmanagerMigration\Opening;

use App\Models\AccountWallet;
use App\Models\User;
use App\Services\Accounts\NativeOpeningHistory;
use App\Services\Accounts\OpeningAuthority;
use App\Services\Accounts\OpeningEvidence;
use Closure;
use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class InactiveOpeningAuthority implements OpeningAuthority
{
    private array $approvalFile;

    private ?string $token = null;

    private ?OpeningEvidence $current = null;

    private ?HeldOpeningPermit $permit = null;

    private ?Connection $connection = null;

    private ?\PDO $pdo = null;

    private int $level = 0;

    private bool $issuing = false;

    private ?array $lastFence = null;

    private ?array $lastFenceProof = null;

    private ?array $lastHistory = null;

    private ?array $committingFence = null;

    private ?array $accountVerification = null;

    private OpeningFenceHistoryVerifier $historyVerifier;

    public function __construct(
        private OpeningBundle $bundle,
        private string $approvalPath,
        private string $signaturePath,
        private OpeningProcessContext $process,
        private ?OpeningTargetState $targetState = null,
    )
    {
        if (!$bundle->executable() || $bundle->target() !== $process->targetIdentity()) {
            throw new RuntimeException('An executable bundle for this operator target is required.');
        }
        $this->approvalFile = PrivateProofFile::read($approvalPath, 0);
        $this->historyVerifier = new OpeningFenceHistoryVerifier;
        $weak = \WeakReference::create($this);
        $listener = static function ($event) use ($weak) {
            $scope = $weak->get();
            if ($scope && $scope->connection === $event->connection && $scope->level > 0 && $event->connection->transactionLevel() < $scope->level) {
                $scope->token = null;
            }
        };
        DB::connection()->getEventDispatcher()->listen(TransactionCommitted::class, $listener);
        DB::connection()->getEventDispatcher()->listen(TransactionRolledBack::class, $listener);
    }

    private function trust(): string
    {
        $path = config('account-opening.trust_path');
        if (!is_string($path) || $path === '') {
            throw new RuntimeException('External opening trust is required.');
        }

        return $path;
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function grantHash(): string
    {
        return $this->approvalFile['sha256'];
    }

    public function assertAcceptedRelease(): void
    {
        ReleaseVerifier::assertCurrent($this->acceptedRelease());
    }

    private function acceptedRelease(): array
    {
        $this->process->assertCurrent();
        $this->bundle->assertCurrent();
        if ($this->bundle->usesCaptureLineage()) {
            $graph = new ControlProofGraph;
            $payload = $graph->read($this->bundle->referenceRecord('release'), 'control');
            $signature = StrictProofJson::decode($graph->read($this->bundle->referenceRecord('release_signature'), 'control')['bytes']);
            $trust = StrictProofJson::decode(PrivateProofFile::read($this->trust(), 0)['bytes']);
            $release = SignedAttestation::verifyBytes($payload['bytes'], $signature, 'account-funding-release', $trust, $this->now());
        } else {
            $release = SignedAttestation::verify($this->bundle->reference('release'), $this->bundle->reference('release_signature'), 'account-funding-release', $this->trust(), $this->now());
        }
        if (hash_file('sha256', $this->bundle->reference('release')) !== $this->bundle->data()['release_sha256']) {
            throw new RuntimeException('Accepted opening release identity changed.');
        }

        return $release;
    }

    public function assertFenceCurrent(): void
    {
        if ($this->bundle->usesCaptureLineage()) {
            if ($this->current !== null) {
                $this->assertScope($this->current);
            }
            $this->assertFenceV2($this->accountVerification);

            return;
        }
        $this->process->assertCurrent();
        $data = $this->bundle->data();
        $initialBytes = PrivateProofFile::read($this->bundle->reference('freeze_receipt'), 0);
        $initial = StrictProofJson::decode($initialBytes['bytes']);
        $initial = SignedAttestation::verify($this->bundle->reference('freeze_receipt'), $this->bundle->reference('freeze_signature'), 'account-opening-fence', $this->trust(), ProofSchema::date($initial['issued_at']));
        if ($initial['schema_version'] !== 1) {
            throw new RuntimeException('Legacy bundles require legacy opening fences.');
        }
        $captured = new DateTimeImmutable($this->bundle->snapshot()->capturedAt());
        if ($captured < ProofSchema::date($initial['issued_at']) || $captured >= ProofSchema::date($initial['expires_at'])) {
            throw new RuntimeException('Snapshot capture is outside the original writer fence.');
        }
        $reference = OpeningFenceReference::current();
        $payload = PrivateProofFile::read($reference['payload'], 0);
        $signature = StrictProofJson::decode(PrivateProofFile::read($reference['signature'], 0)['bytes']);
        $trust = StrictProofJson::decode(PrivateProofFile::read($this->trust(), 0)['bytes']);
        $lease = SignedAttestation::verifyBytes($payload['bytes'], $signature, 'account-opening-fence', $trust, $this->now());
        if ($lease['schema_version'] !== 1) {
            throw new RuntimeException('Legacy bundles cannot borrow v2 renewal authority.');
        }
        foreach (['issuer', 'freeze_id', 'source_identity', 'source_population_fingerprint', 'target_identity', 'target_baseline_sql_sha256', 'controlled_writers_fingerprint', 'incoming_payment_boundary_fingerprint'] as $key) {
            if ($lease[$key] !== $initial[$key]) {
                throw new RuntimeException('Current writer fence lineage changed.');
            }
        }
        if ($initialBytes['sha256'] !== $data['freeze_receipt_sha256'] || $lease['freeze_id'] !== $data['freeze_id'] || $lease['source_identity'] !== $data['source_identity'] ||
            $lease['target_identity'] !== $this->process->targetIdentity() || $lease['target_baseline_sql_sha256'] !== $data['baseline_sql_sha256'] || $lease['sequence'] < $initial['sequence'] ||
            $lease['source_population_fingerprint'] !== hash_file('sha256', $this->bundle->reference('population_review'))) {
            throw new RuntimeException('The approved frozen population or target changed.');
        }
        if (ProofSchema::date($lease['issued_at']) < ProofSchema::date($initial['issued_at']) || ($this->lastFence !== null &&
            ($lease['sequence'] < $this->lastFence['sequence'] || ProofSchema::date($lease['issued_at']) < ProofSchema::date($this->lastFence['issued_at']) ||
                ($lease['sequence'] === $this->lastFence['sequence'] && $lease !== $this->lastFence)))) {
            throw new RuntimeException('Current writer fence regressed.');
        }
        $this->lastFence = $lease;
        $this->lastFenceProof = ['payload_b64' => base64_encode($payload['bytes']), 'signature' => $signature];
    }

    /** @return array{lineage:array, originals:ControlProofGraph} */
    private function assertFenceV2(?array $verification = null): array
    {
        $this->process->assertCurrent();
        if ($verification === null) {
            $graph = new ControlProofGraph;
            $lineage = CaptureLineageVerifier::verify($this->bundle, $graph, $this->trust(), $this->targetState?->preparation());
            $verification = ['lineage' => $lineage, 'originals' => clone $graph];
        } else {
            // The original capture controls are fixed. The live head below
            // may advance and is read in full on every use.
            $graph = clone $verification['originals'];
            $graph->assertUnchanged();
            $lineage = $verification['lineage'];
        }
        $reference = OpeningFenceReference::currentV2($graph);
        $history = $this->historyVerifier->verifyHistory($reference['history'], $graph, $this->trust());
        OpeningFenceHistoryVerifier::assertPrefix($lineage['preparation_history'], $history);
        $position = count($lineage['preparation_history']['entries']);
        $firstReady = $history['entries'][$position] ?? null;
        if ($firstReady === null) {
            throw new RuntimeException('Current v2 history has no opening-ready stage.');
        }
        foreach (['payload_ref', 'signature_ref', 'payload_bytes', 'signature'] as $key) {
            if ($firstReady[$key] !== $lineage['first_ready'][$key]) {
                throw new RuntimeException('Current history substituted the original ready pair.');
            }
        }
        if ($this->lastHistory !== null) {
            OpeningFenceHistoryVerifier::assertPrefix($this->lastHistory, $history);
        }
        $head = $history['entries'][array_key_last($history['entries'])];
        if ($head['payload_ref'] !== $reference['payload'] || $head['signature_ref'] !== $reference['signature'] || $head['payload']['schema_version'] !== 2 || $head['payload']['purpose'] !== 'account-opening-fence') {
            throw new RuntimeException('Current v2 readiness head changed.');
        }
        $trustFile = PrivateProofFile::read($this->trust(), 0);
        if ($trustFile['sha256'] !== $lineage['trust_sha256']) {
            throw new RuntimeException('Opening trust changed during capture verification.');
        }
        $trust = StrictProofJson::decode($trustFile['bytes']);
        $lease = SignedAttestation::verifyBytes($head['payload_bytes'], $head['signature'], 'account-opening-fence', $trust, $this->now());
        if ($lease['target_identity'] !== $this->process->targetIdentity()) {
            throw new RuntimeException('Current readiness does not belong to the actual root operator.');
        }
        $this->process->assertCurrent();
        $this->lastHistory = $history;
        $this->lastFence = $lease;
        $this->lastFenceProof = ['schema_version' => 2, 'payload_b64' => base64_encode($head['payload_bytes']), 'signature' => $head['signature'], 'history' => $reference['history']];
        $verification['live_history'] = $history;
        $verification['live_originals'] = $graph;

        return $verification;
    }

    public function fenceFacts(): array
    {
        $this->assertFenceCurrent();

        return $this->lastFence;
    }

    public function fenceProof(): array
    {
        $this->assertFenceCurrent();

        return $this->lastFenceProof;
    }

    public function assertFenceNotBefore(array $prior): void
    {
        $current = $this->fenceFacts();
        if ($current['sequence'] < $prior['sequence'] || ProofSchema::date($current['issued_at']) < ProofSchema::date($prior['issued_at']) ||
            ($current['sequence'] === $prior['sequence'] && $current !== $prior)) {
            throw new RuntimeException('Current writer fence regressed.');
        }
    }

    public function assertRecordedFenceNotBefore(array $priorFence, array $priorHistoryRef): void
    {
        if (!$this->bundle->usesCaptureLineage()) {
            throw new RuntimeException('Recorded custody history requires a capture-linked batch.');
        }
        $prior = $this->historyVerifier->verifyHistory($priorHistoryRef, new ControlProofGraph, $this->trust());
        $head = $prior['entries'][array_key_last($prior['entries'])];
        OpeningFenceHistoryVerifier::assertRecordedHead($prior, $head['payload_bytes'], $head['signature']);
        if ($head['payload'] !== $priorFence) {
            throw new RuntimeException('Recorded receipt fence differs from its original history head.');
        }
        $this->assertFenceCurrent();
        OpeningFenceHistoryVerifier::assertPrefix($prior, $this->lastHistory);
        if ($this->current !== null) {
            OpeningBatchOperator::assertAccountScope($this, $this->current);
            $this->committingFence = $priorFence;
        }
    }

    public function assertApproved(OpeningEvidence $evidence): void
    {
        $this->verifyApproval($evidence);
    }

    /** @return array{lineage:array, originals:ControlProofGraph, live_history:array, live_originals:ControlProofGraph}|null */
    public function captureForReceipt(OpeningBundle $bundle, ?OpeningTargetState $state, OpeningEvidence $evidence): ?array
    {
        $this->assertScope($evidence);
        OpeningBatchOperator::assertAccountScope($this, $evidence);
        if ($bundle !== $this->bundle || $state !== $this->targetState) {
            throw new RuntimeException('Receipt verification requires the original opening scope.');
        }

        return $this->accountVerification;
    }

    /** @return array{lineage:array, originals:ControlProofGraph, live_history:array, live_originals:ControlProofGraph}|null */
    private function verifyApproval(OpeningEvidence $evidence): ?array
    {
        $this->assertAcceptedRelease();
        $verification = null;
        if ($this->bundle->usesCaptureLineage()) {
            $verification = $this->assertFenceV2();
        } else {
            $this->assertFenceCurrent();
        }
        $this->assertFinancialApprovalCurrent($evidence);
        $report = $verification['lineage']['source_facts'] ?? ($this->targetState?->preparation() ?? new OpeningPreparation)->sourceFacts($this->bundle);
        $this->assertAccountFacts($evidence, $report);
        if ($verification !== null) {
            $this->assertFinancialApprovalCurrent($evidence);
        }

        return $verification;
    }

    private function assertAccountFacts(OpeningEvidence $evidence, array $report): void
    {
        $matches = array_values(array_filter($report['accounts'], fn ($row) => $row['source_account'] === $evidence->sourceAccount && $row['currency'] === $evidence->currency));
        if (count($matches) !== 1 || $matches[0]['disposition'] !== 'candidate') {
            throw new RuntimeException('Opening account is not an approved candidate.');
        }
        $row = $matches[0];
        if ($row['source_system'] !== $evidence->sourceSystem || $row['owner_id'] !== $evidence->ownerId || $row['opening'] !== $evidence->opening || $row['limit_exact'] !== $evidence->limit ||
            $row['hold_fingerprint'] !== OpeningPreparation::holdFingerprint(DB::transactionLevel() > 0) || NativeOpeningHistory::forOpening($evidence->ownerId, $evidence->currency) !== $row['receipt_exclusions']) {
            throw new RuntimeException('Original owner, amount, holds or receipt exclusions changed.');
        }
    }

    private function assertCommitSourcesCurrent(OpeningEvidence $evidence): void
    {
        $this->assertScope($evidence);
        $this->assertAcceptedRelease();
        foreach (['preparation_input', 'preparation', 'policy', 'population_review', 'target_inventory'] as $name) {
            $this->bundle->reference($name);
        }
        $this->bundle->reference('target_sql');
        $this->assertAccountFacts($evidence, $this->accountVerification['lineage']['source_facts']);
    }

    private function assertFinancialApprovalCurrent(OpeningEvidence $evidence, ?string $verifiedSnapshotHash = null): void
    {
        $current = PrivateProofFile::read($this->approvalPath, 0);
        foreach (['sha256', 'device', 'inode'] as $key) {
            if ($current[$key] !== $this->approvalFile[$key]) {
                throw new RuntimeException('Original approval was replaced.');
            }
        }
        $approval = SignedAttestation::verify($this->approvalPath, $this->signaturePath, 'billmanager-inactive-opening-approval', $this->trust(), $this->now());
        $data = $this->bundle->data();
        if ($approval['schema_version'] !== $data['schema_version']) {
            throw new RuntimeException('Opening bundle and human approval versions differ.');
        }
        if ($approval['bundle_sha256'] !== $this->bundle->digest() || $approval['capabilities'] !== ['inactive_opening'] || $approval['status'] !== 'approved' || $evidence->active ||
            $evidence->grantHash !== $current['sha256'] || $evidence->snapshotHash !== ($verifiedSnapshotHash ?? $this->bundle->snapshot()->checksum()) || $evidence->policyHash !== $data['policy_sha256']) {
            throw new RuntimeException('An external exact inactive opening approval is required.');
        }
        foreach (['release_sha256', 'target_identity', 'baseline_sql_sha256', 'freeze_id', 'freeze_receipt_sha256', $this->bundle->eligibilityCutoffField(), 'activation_cutoff', 'policy_sha256', 'scope_fingerprint'] as $key) {
            if ($approval[$key] !== $data[$key]) {
                throw new RuntimeException('Opening approval scope or lineage changed.');
            }
        }
        if ($this->bundle->usesCaptureLineage()) {
            foreach (['source_capture_id', 'control_epoch_sha256', 'capture_fence_sha256', 'capture_acceptance_sha256', 'preparation_history_sha256'] as $key) {
                if ($approval[$key] !== $data[$key]) {
                    throw new RuntimeException('Human approval capture lineage changed.');
                }
            }
        }
        if (CanonicalPolicy::bytes($approval['accounts']) !== CanonicalPolicy::bytes($this->bundle->accounts())) {
            throw new RuntimeException('Approval account scope changed.');
        }
    }

    public function duringAccount(OpeningEvidence $evidence, Closure $write): mixed
    {
        if ($this->current !== null) {
            throw new RuntimeException('Nested opening authority is denied.');
        }
        if (!$this->bundle->usesCaptureLineage()) {
            $this->assertApproved($evidence);
        }
        $container = app();
        $bindings = $container->getBindings();
        $bound = $container->bound(OpeningAuthority::class);
        $resolved = $bound && $container->resolved(OpeningAuthority::class);
        $previous = $resolved ? $container->make(OpeningAuthority::class) : null;
        $enabled = config('account-funding.enabled');
        $container->instance(OpeningAuthority::class, $this);
        config(['account-funding.enabled' => true]);
        try {
            return DB::transaction(function () use ($evidence, $write) {
                $this->connection = DB::connection();
                $this->pdo = $this->connection->getPdo();
                $this->level = DB::transactionLevel();
                User::whereKey($evidence->ownerId)->lockForUpdate()->firstOrFail();
                if (DB::table('currencies')->where('code', $evidence->currency)->sharedLock()->first() === null) {
                    throw new RuntimeException('Opening currency identity is missing.');
                }
                NativeOpeningHistory::current($evidence->ownerId, $evidence->currency);
                $this->accountVerification = $this->verifyApproval($evidence);
                $this->current = $evidence;
                $this->committingFence = null;
                $this->token = bin2hex(random_bytes(32));
                try {
                    $this->issuing = true;
                    try {
                        $this->permit = HeldOpeningPermit::issue($this, $evidence, $this->token);
                    } finally {
                        $this->issuing = false;
                    }
                    $result = $write($this->permit);
                    $this->permit->assertFor($evidence);
                    $batchAccount = OpeningBatchOperator::ownsAccount($this, $evidence);
                    if ($batchAccount ||
                        AccountWallet::where('user_id', $evidence->ownerId)->where('currency_code', $evidence->currency)->exists()) {
                        if ($batchAccount && $this->accountVerification !== null) {
                            $this->assertCommitSourcesCurrent($evidence);
                        }
                        // Compare the current database to its accepted inventory
                        // after the release and source proof files were reread.
                        OpeningBatchOperator::assertAccountCommitted($this, $evidence);
                    } elseif ($this->accountVerification !== null) {
                        $this->verifyApproval($evidence);
                    }
                    $this->assertFenceCurrent();
                    if ($this->bundle->usesCaptureLineage()) {
                        $this->assertFinancialApprovalCurrent($evidence);
                        if ($this->now() >= ProofSchema::date($this->lastFence['expires_at'])) {
                            throw new RuntimeException('Readiness expired before account commit.');
                        }
                        if ($this->committingFence !== null && $this->now() >= ProofSchema::date($this->committingFence['expires_at'])) {
                            throw new RuntimeException('Recorded readiness expired before account commit.');
                        }
                    }

                    return $result;
                } finally {
                    $this->permit = null;
                    $this->current = null;
                    $this->committingFence = null;
                    $this->accountVerification = null;
                    $this->token = null;
                    $this->level = 0;
                    $this->connection = null;
                    $this->pdo = null;
                }
            });
        } finally {
            config(['account-funding.enabled' => $enabled]);
            $container->offsetUnset(OpeningAuthority::class);
            if (isset($bindings[OpeningAuthority::class])) {
                $container->bind(OpeningAuthority::class, $bindings[OpeningAuthority::class]['concrete'], $bindings[OpeningAuthority::class]['shared']);
            }
            if ($resolved) {
                $container->instance(OpeningAuthority::class, $previous);
            }
        }
    }

    public function assertIssuing(OpeningEvidence $evidence, string $token): void
    {
        if (!$this->issuing || $this->permit !== null || $token !== $this->token) {
            throw new RuntimeException('Permit issuance is outside its private authority scope.');
        }
        $this->assertScope($evidence);
        $this->assertScopedApproval($evidence);
    }

    public function assertPermit(HeldOpeningPermit $permit, OpeningEvidence $evidence, string $token): void
    {
        $this->assertPermitScope($permit, $evidence, $token);
        $this->assertScopedApproval($evidence);
    }

    private function assertScopedApproval(OpeningEvidence $evidence): void
    {
        if ($this->accountVerification === null) {
            $this->assertApproved($evidence);

            return;
        }
        ReleaseVerifier::assertConfiguration($this->acceptedRelease());
        $sourceFacts = $this->accountVerification['lineage']['source_facts'];
        $this->assertAccountFacts($evidence, $sourceFacts);
        $this->assertFenceCurrent();
        // This permit is bound to the transaction that already read the snapshot.
        // The final commit checks reread both the snapshot and its checksum file.
        $this->assertFinancialApprovalCurrent($evidence, $sourceFacts['snapshot_sha256']);
    }

    public function assertPermitScope(HeldOpeningPermit $permit, OpeningEvidence $evidence, string $token): void
    {
        if ($this->permit !== $permit || $token !== $this->token) {
            throw new RuntimeException('Held opening permit expired or belongs to another scope.');
        }
        $this->assertScope($evidence);
    }

    private function assertScope(OpeningEvidence $evidence): void
    {
        if ($this->current !== $evidence || $evidence->active || app(OpeningAuthority::class) !== $this || config('account-funding.enabled') !== true || $this->token === null ||
            $this->connection !== DB::connection() || $this->pdo !== DB::connection()->getPdo() || DB::transactionLevel() < $this->level || $this->level < 1 || !$this->pdo->inTransaction()) {
            throw new RuntimeException('Held opening authority requires its original live transaction.');
        }
    }
}
