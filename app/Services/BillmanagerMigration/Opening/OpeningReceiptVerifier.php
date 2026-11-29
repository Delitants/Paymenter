<?php

namespace App\Services\BillmanagerMigration\Opening;

use App\Models\AccountOpeningBatch;
use App\Models\AccountOpeningReceipt;
use App\Models\AccountWallet;
use App\Services\Accounts\AccountAmount;
use App\Services\Accounts\AccountWriteContext;
use App\Services\Accounts\OpeningEvidence;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class OpeningReceiptVerifier
{
    private const READ_BATCH_SIZE = 128;

    public static function evidence(OpeningBundle $bundle, AccountOpeningBatch $batch, array $account): OpeningEvidence
    {
        return self::fromSourceFacts($batch, $account, $bundle->snapshot()->checksum(), $bundle->data()['policy_sha256']);
    }

    private static function fromSourceFacts(AccountOpeningBatch $batch, array $account, string $snapshotHash, string $policyHash): OpeningEvidence
    {
        return new OpeningEvidence($account['source_system'], $account['source_account'], $account['owner_id'], $account['currency'], $account['opening'], $account['limit_exact'],
            $snapshotHash, $policyHash, $batch->grant_sha256, false);
    }

    public static function assertBatch(OpeningBundle $bundle, AccountOpeningBatch $batch): void
    {
        $data = $bundle->data();
        $expected = ['bundle_sha256' => $bundle->digest(), 'source_identity' => $data['source_identity'], 'import_id' => $data['import_id'], 'target_identity' => $bundle->target(),
            'release_sha256' => $data['release_sha256'], 'baseline_sql_sha256' => $data['baseline_sql_sha256'], 'policy_sha256' => $data['policy_sha256'], 'scope_sha256' => $data['scope_fingerprint'],
            'snapshot_sha256' => $bundle->snapshot()->checksum(), 'freeze_receipt_sha256' => $data['freeze_receipt_sha256'], 'freeze_id' => $data['freeze_id']];
        if (!$batch->exists || $batch->only(array_keys($expected)) !== $expected || !in_array($batch->state, ['opening', 'sealed'], true) ||
            ($batch->state === 'opening' && ($batch->sealed_at !== null || $batch->verification_sha256 !== null)) ||
            ($batch->state === 'sealed' && ($batch->sealed_at === null || $batch->verification_sha256 === null))) {
            throw new RuntimeException('Original opening batch identity changed.');
        }
        ProofSchema::hash($batch->grant_sha256);
        if ((array) DB::table('account_opening_batches')->where('id', $batch->id)->sole() !== $batch->getRawOriginal()) {
            throw new RuntimeException('Opening batch readback changed.');
        }
        $journal = new OpeningAttemptJournal($batch->grant_sha256);
        if ($journal->path($bundle) !== $batch->journal_path) {
            throw new RuntimeException('Original journal path changed.');
        }
        $file = PrivateProofFile::read($batch->journal_path, 0);
        $rows = OpeningAttemptJournal::decodeRecords($file['bytes'], $bundle->digest(), $batch->grant_sha256);
        if ($file['device'] !== $batch->journal_device || $file['inode'] !== $batch->journal_inode || $rows[0]['sha256'] !== $batch->journal_header_sha256) {
            throw new RuntimeException('Original journal identity changed.');
        }
    }

    public static function committedRows(OpeningBundle $bundle, AccountOpeningBatch $batch, ?OpeningTargetState $state = null): array
    {
        return self::verifyRows($bundle, $batch, $state, null);
    }

    public static function committingRows(OpeningBundle $bundle, AccountOpeningBatch $batch, OpeningTargetState $state, InactiveOpeningAuthority $authority, OpeningEvidence $evidence): array
    {
        // The current transaction already verified the original source facts.
        // The authority still rebuilds them before committing the account.
        return self::verifyRows($bundle, $batch, $state, $authority->captureForReceipt($bundle, $state, $evidence));
    }

    /** @param array{lineage:array, originals:ControlProofGraph, live_history:array, live_originals:ControlProofGraph}|null $capture */
    private static function verifyRows(OpeningBundle $bundle, AccountOpeningBatch $batch, ?OpeningTargetState $state, ?array $capture): array
    {
        self::assertBatch($bundle, $batch);
        $receipts = AccountOpeningReceipt::where('batch_id', $batch->id)->orderBy('id')->get();
        $lineage = null;
        $originals = null;
        $trustPath = null;
        $preparation = $state?->preparation();
        if ($bundle->usesCaptureLineage() && $receipts->isNotEmpty()) {
            $trustPath = config('account-opening.trust_path');
            if (!is_string($trustPath) || $trustPath === '') {
                throw new RuntimeException('Original fence verification trust is required.');
            }
            $originals = $capture === null ? new ControlProofGraph : clone $capture['originals'];
            $lineage = $capture['lineage'] ?? CaptureLineageVerifier::verify($bundle, $originals, $trustPath, $preparation);
        }
        $source = $lineage['source_facts'] ?? ($preparation ?? new OpeningPreparation)->sourceFacts($bundle);
        $historyVerifier = new OpeningFenceHistoryVerifier;
        $recordedOriginals = $originals?->forRecordedReceipts();
        $accounts = $source['accounts'];
        $attempts = (new OpeningAttemptJournal($batch->grant_sha256))->attempts($bundle);
        $attemptIndex = [];
        foreach ($attempts as $attempt) {
            $matches = array_values(array_filter($accounts, fn ($row) => $row['source_account'] === $attempt['source_account'] && $row['currency'] === $attempt['currency'] && $row['owner_id'] === $attempt['owner_id']));
            if (count($matches) !== 1 || $matches[0]['disposition'] !== 'candidate') {
                throw new RuntimeException('Journal attempted an unapproved account.');
            }
            $attemptIndex[$attempt['sha256']] = $attempt;
        }
        $batchRaw = (array) DB::table('account_opening_batches')->where('id', $batch->id)->sole();
        $rows = [['batch_row' => $batchRaw, 'receipt_row' => null, 'wallet_row' => null, 'credit_before' => null, 'credit_after' => null, 'attempts' => $attempts, 'batch_attempts' => (new OpeningAttemptJournal($batch->grant_sha256))->batchAttempts($bundle)]];
        $usedAttempts = [];
        $verifiedPrefixLength = 0;
        foreach (self::readReceiptRows($receipts) as [$receipt, $raw, $wallet, $rawWallet, $cash, $postingIssue]) {
            if ($raw !== $receipt->getRawOriginal() || OpeningBatchStore::receiptHash($raw) !== $receipt->receipt_sha256) {
                throw new RuntimeException('Durable opening receipt bytes changed.');
            }
            $delta = StrictProofJson::decode($raw['delta']);
            ProofSchema::keys($delta, ['wallet_row', 'credit_before', 'credit_after', 'fence_proof']);
            $matches = array_values(array_filter($accounts, fn ($row) => $row['source_account'] === $receipt->source_account && $row['currency'] === $receipt->currency));
            if (count($matches) !== 1 || $matches[0]['disposition'] !== 'candidate') {
                throw new RuntimeException('Durable receipt is outside the original scope.');
            }
            $evidence = self::fromSourceFacts($batch, $matches[0], $source['snapshot_sha256'], $source['policy_sha256']);
            $expected = AccountWriteContext::openingAttributesFrom($evidence);
            $balance = AccountAmount::parse($expected['balance']);
            $expectedCash = $balance->compare(AccountAmount::parse('0')) > 0 ? $balance->floorCents() : '0.00';
            if ($wallet === null || $receipt->owner_id !== $evidence->ownerId || $receipt->opening_identity !== $expected['opening_identity'] || $wallet->only(array_keys($expected)) !== $expected ||
                $receipt->evidence_sha256 !== hash('sha256', CanonicalPolicy::bytes(get_object_vars($evidence))) ||
                $delta['wallet_row'] !== $rawWallet || $cash?->count() !== 1 || $delta['credit_after'] !== (array) $cash->first() ||
                $delta['credit_after']['amount'] !== $expectedCash || $wallet->movements_exists || $wallet->allocations_exists || $wallet->reservations_exists ||
                $postingIssue) {
                throw new RuntimeException('Opening wallet or cash projection facts changed.');
            }
            if ($delta['credit_before'] !== null) {
                $before = $delta['credit_before'];
                if (!is_array($before) || AccountAmount::parse($before['amount'])->exact() !== '0.0000' || $before['user_id'] !== $evidence->ownerId || $before['currency_code'] !== $evidence->currency ||
                    array_diff_key($before, ['amount' => true, 'updated_at' => true]) !== array_diff_key($delta['credit_after'], ['amount' => true, 'updated_at' => true])) {
                    throw new RuntimeException('Original zero cash row was not preserved.');
                }
            }
            $attempt = $attemptIndex[$receipt->attempt_sha256] ?? null;
            if (!$attempt || isset($usedAttempts[$receipt->attempt_sha256]) || $attempt['source_account'] !== $evidence->sourceAccount || $attempt['currency'] !== $evidence->currency || $attempt['owner_id'] !== $evidence->ownerId ||
                $attempt['budgets']['credits'] !== ($delta['credit_before'] === null ? 1 : 0)) {
                throw new RuntimeException('Receipt lacks its unique original bounded attempt.');
            }
            $usedAttempts[$receipt->attempt_sha256] = true;
            foreach (['account_wallets' => $wallet->id, 'credits' => $delta['credit_before'] === null ? $delta['credit_after']['id'] : null, 'account_opening_receipts' => $receipt->id] as $table => $id) {
                if ($id !== null && ($id < $attempt['allocators'][$table] || $id >= $attempt['allocators'][$table] + $attempt['budgets'][$table])) {
                    throw new RuntimeException('Opening allocation exceeded its durable attempt.');
                }
            }
            $fence = $lineage === null
                ? self::historicalFence($bundle, $delta['fence_proof'])
                : self::historicalFenceV2($delta['fence_proof'], $lineage, clone $recordedOriginals, $trustPath,
                    $historyVerifier, $capture, $verifiedPrefixLength);
            $row = ['batch_row' => $batchRaw, 'receipt_row' => $raw, 'wallet_row' => $delta['wallet_row'], 'credit_before' => $delta['credit_before'], 'credit_after' => $delta['credit_after'], 'attempts' => $attempts, 'fence' => $fence];
            if ($bundle->usesCaptureLineage()) {
                $created = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw['created_at'], new \DateTimeZone('UTC'));
                if (!$created || $created->format('Y-m-d H:i:s') !== $raw['created_at'] || $created < ProofSchema::date($fence['issued_at']) || $created >= ProofSchema::date($fence['expires_at'])) {
                    throw new RuntimeException('Receipt creation is outside its recorded readiness interval.');
                }
                $row['fence_history'] = $delta['fence_proof']['history'];
            }
            $rows[] = $row;
        }
        if ($lineage !== null) {
            $recordedOriginals->assertUnchanged();
            if ($verifiedPrefixLength > 0) {
                $originalPaths = [];
                foreach (array_slice($capture['live_history']['entries'], 0, $verifiedPrefixLength) as $entry) {
                    $originalPaths[$entry['payload_ref']['path']] = true;
                    $originalPaths[$entry['signature_ref']['path']] = true;
                }
                $capture['live_originals']->assertUnchanged(array_keys($originalPaths));
            }
            if (PrivateProofFile::fingerprint($trustPath, 0)['sha256'] !== $lineage['trust_sha256']) {
                throw new RuntimeException('Opening trust changed during receipt verification.');
            }
        }

        return $rows;
    }

    /** Read each batch again as raw rows and hydrate the wallet relations separately. */
    private static function readReceiptRows(Collection $receipts): iterable
    {
        foreach ($receipts->chunk(self::READ_BATCH_SIZE) as $group) {
            $walletIds = $group->pluck('wallet_id')->all();
            $rawReceipts = DB::table('account_opening_receipts')->whereIn('id', $group->modelKeys())->get()->keyBy('id');
            $wallets = AccountWallet::whereKey($walletIds)->withExists(['movements', 'allocations', 'reservations'])->get()->keyBy('id');
            $rawWallets = DB::table('account_wallets')->whereIn('id', $walletIds)->get()->keyBy('id');
            $postingIssues = DB::table('account_posting_issues')->whereIn('wallet_id', $walletIds)->distinct()->pluck('wallet_id')->flip();
            $credits = [];
            foreach ($group->groupBy('currency') as $currency => $owners) {
                $credits[$currency] = DB::table('credits')->where('currency_code', $currency)
                    ->whereIn('user_id', $owners->pluck('owner_id')->all())->get()->groupBy('user_id');
            }

            foreach ($group as $receipt) {
                yield [$receipt, (array) $rawReceipts->get($receipt->id), $wallets->get($receipt->wallet_id),
                    (array) $rawWallets->get($receipt->wallet_id), $credits[$receipt->currency]->get($receipt->owner_id),
                    $postingIssues->has($receipt->wallet_id)];
            }
        }
    }

    private static function historicalFence(OpeningBundle $bundle, array $proof): array
    {
        ProofSchema::keys($proof, ['payload_b64', 'signature']);
        $bytes = is_string($proof['payload_b64']) ? base64_decode($proof['payload_b64'], true) : false;
        if ($bytes === false || base64_encode($bytes) !== $proof['payload_b64']) {
            throw new RuntimeException('Recorded fence bytes are invalid.');
        }
        $payload = StrictProofJson::decode($bytes);
        $trustPath = config('account-opening.trust_path');
        if (!is_string($trustPath) || $trustPath === '') {
            throw new RuntimeException('Original fence verification trust is required.');
        }
        $trust = StrictProofJson::decode(PrivateProofFile::read($trustPath, 0)['bytes']);
        $fence = SignedAttestation::verifyBytes($bytes, $proof['signature'], 'account-opening-fence', $trust, ProofSchema::date($payload['issued_at']));
        $initial = StrictProofJson::decode(PrivateProofFile::read($bundle->reference('freeze_receipt'), 0)['bytes']);
        if ($fence['schema_version'] !== 1 || $initial['schema_version'] !== 1) {
            throw new RuntimeException('Legacy receipts require original legacy fence evidence.');
        }
        foreach (['issuer', 'freeze_id', 'source_identity', 'source_population_fingerprint', 'target_identity', 'target_baseline_sql_sha256', 'controlled_writers_fingerprint', 'incoming_payment_boundary_fingerprint'] as $key) {
            if ($fence[$key] !== $initial[$key]) {
                throw new RuntimeException('Recorded fence lineage changed.');
            }
        }
        if ($fence['sequence'] < $initial['sequence'] || ProofSchema::date($fence['issued_at']) < ProofSchema::date($initial['issued_at'])) {
            throw new RuntimeException('Recorded fence regressed.');
        }

        return $fence;
    }

    private static function historicalFenceV2(array $proof, array $lineage, ControlProofGraph $graph, string $trustPath,
        OpeningFenceHistoryVerifier $verifier, ?array $capture, int &$verifiedPrefixLength): array
    {
        ProofSchema::keys($proof, ['schema_version', 'payload_b64', 'signature', 'history']);
        if ($proof['schema_version'] !== 2 || !is_string($proof['payload_b64']) || strlen($proof['payload_b64']) > 87384 || !is_array($proof['signature']) || !is_array($proof['history'])) {
            throw new RuntimeException('A bounded original v2 receipt proof is required.');
        }
        $bytes = base64_decode($proof['payload_b64'], true);
        if ($bytes === false || strlen($bytes) > 65536 || base64_encode($bytes) !== $proof['payload_b64']) {
            throw new RuntimeException('Recorded v2 fence bytes are invalid.');
        }
        $history = null;
        if ($capture !== null) {
            $history = OpeningFenceHistoryVerifier::readVerifiedPrefix($proof['history'], $graph,
                $capture['live_history'], $capture['live_originals']);
            if ($history !== null) {
                if (PrivateProofFile::fingerprint($trustPath, 0)['sha256'] !== $lineage['trust_sha256']) {
                    throw new RuntimeException('Opening trust changed during receipt verification.');
                }
                $verifiedPrefixLength = max($verifiedPrefixLength, count($history['entries']));
            }
        }
        $history ??= $verifier->verifyHistory($proof['history'], $graph, $trustPath);
        OpeningFenceHistoryVerifier::assertPrefix($lineage['preparation_history'], $history);
        $first = $history['entries'][count($lineage['preparation_history']['entries'])] ?? null;
        if ($first === null) {
            throw new RuntimeException('Recorded history has no original ready stage.');
        }
        foreach (['payload_ref', 'signature_ref', 'payload_bytes', 'signature'] as $key) {
            if ($first[$key] !== $lineage['first_ready'][$key]) {
                throw new RuntimeException('Recorded history substituted the original ready pair.');
            }
        }
        OpeningFenceHistoryVerifier::assertRecordedHead($history, $bytes, $proof['signature']);

        return $history['entries'][array_key_last($history['entries'])]['payload'];
    }

    public function verify(OpeningBundle $bundle, AccountOpeningBatch $batch, ?OpeningTargetState $state = null): array
    {
        $process = OpeningProcessContext::capture();
        if ($process->targetIdentity() !== $bundle->target()) {
            throw new RuntimeException('Verification target changed.');
        }
        $rows = self::committedRows($bundle, $batch, $state);
        $baseline = StrictProofJson::decode(PrivateProofFile::read($bundle->reference('target_inventory'), 0)['bytes']);
        ($state ?? new OpeningTargetState)->assertExpected($baseline, $rows);
        $identities = array_map(fn ($row) => ['receipt_id' => $row['receipt_row']['id'], 'receipt_sha256' => $row['receipt_row']['receipt_sha256'], 'wallet_id' => $row['wallet_row']['id']], array_slice($rows, 1));
        $hash = self::verificationHash($bundle->digest(), $batch->grant_sha256, $batch->scope_sha256, $identities);
        $expected = count($bundle->accounts());
        $committed = count($identities);
        if ($committed > $expected || ($batch->state === 'sealed' && ($committed !== $expected || $batch->verification_sha256 !== $hash))) {
            throw new RuntimeException('Terminal opening verification changed.');
        }
        $process->assertCurrent();

        return ['status' => $batch->state === 'sealed' ? 'sealed' : ($committed === $expected ? 'complete_inactive' : 'partial_inactive'), 'expected' => $expected, 'committed' => $committed,
            'sealed' => $batch->state === 'sealed', 'verification_sha256' => $hash];
    }

    /** @param list<array{receipt_id:int,receipt_sha256:string,wallet_id:int}> $receipts */
    public static function verificationHash(string $bundleHash, string $grantHash, string $scopeHash, array $receipts): string
    {
        return hash('sha256', CanonicalPolicy::bytes([
            'bundle_sha256' => $bundleHash, 'grant_sha256' => $grantHash, 'scope_sha256' => $scopeHash, 'receipts' => $receipts,
        ]));
    }
}
