<?php

namespace App\Services\BillmanagerMigration\Opening;

use App\Models\AccountWallet;
use App\Models\Credit;
use App\Services\Accounts\AccountAmount;
use App\Services\Accounts\NativeOpeningHistory;
use App\Services\BillmanagerMigration\BalancePreview;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class OpeningPreparation
{
    public function __construct(private readonly BalancePreview $balancePreview = new BalancePreview) {}

    public function prepare(OpeningBundle $bundle): array
    {
        return $this->prepareInternal($bundle, true);
    }

    public function sourceFacts(OpeningBundle $bundle): array
    {
        if (!$bundle->executable()) {
            throw new RuntimeException('Source replay requires the original executable bundle.');
        }

        return $this->prepareInternal($bundle, false);
    }

    private function prepareInternal(OpeningBundle $bundle, bool $initial): array
    {
        $data = $bundle->data();
        $cutoffField = $bundle->eligibilityCutoffField();
        if ($bundle->executable()) {
            $input = OpeningBundle::load($bundle->reference('preparation_input'));
            if ($input->executable()) {
                throw new RuntimeException('Preparation input cannot be executable.');
            }
            if ($input->eligibilityCutoffField() !== $cutoffField) {
                throw new RuntimeException('Executable eligibility rule changed.');
            }
            $report = $this->prepareInternal($input, $initial);
            $stored = StrictProofJson::decode(PrivateProofFile::read($bundle->reference('preparation'), 0)['bytes']);
            $candidates = array_values(array_filter($report['accounts'], fn ($row) => $row['disposition'] === 'candidate'));
            if (CanonicalPolicy::bytes($stored) !== CanonicalPolicy::bytes($report) || CanonicalPolicy::bytes($bundle->accounts()) !== CanonicalPolicy::bytes($candidates) || $data['scope_fingerprint'] !== hash('sha256', CanonicalPolicy::bytes($candidates))) {
                throw new RuntimeException('Executable preparation or reviewed scope changed.');
            }
            foreach (['source_identity', $cutoffField, 'activation_cutoff', 'source_timezone', 'import_id'] as $key) {
                if ($input->data()[$key] !== $data[$key]) {
                    throw new RuntimeException('Executable input lineage changed.');
                }
            }
            foreach (['snapshot', 'snapshot_checksum', 'policy', 'population_review'] as $name) {
                if ($input->data()['references'][$name] !== $data['references'][$name]) {
                    throw new RuntimeException('Executable evidence lineage changed.');
                }
            }

            return $report;
        }
        $policy = $bundle->policy();
        [$snapshot, $context] = $bundle->snapshotAndContext();
        $activity = $snapshot->hasActivityScope();
        ['plan' => $preview, 'customer_lineage' => $customerLineage] = $this->balancePreview
            ->prepareWithCustomerLineage($snapshot, $context, $data['activation_cutoff'], 'preserve');
        $populationBytes = PrivateProofFile::read($bundle->reference('population_review'), 0)['bytes'];
        $population = StrictProofJson::decode($populationBytes);
        $idLists = ['selected_account_ids', 'eligible_account_ids', 'eligible_source_user_ids'];
        ProofSchema::keys($population, ['schema_version', 'purpose', 'source_identity', 'snapshot_sha256', 'activation_cutoff', ...$idLists, ...($activity ? ['activity_cutoff'] : [])]);
        if ($activity) {
            // The associative proof decoder cannot distinguish an array from a
            // JSON object with sequential numeric keys.
            $source = json_decode($populationBytes, flags: JSON_THROW_ON_ERROR);
            foreach ($idLists as $field) {
                $ids = $source->{$field};
                if (!is_array($ids)) {
                    throw new RuntimeException('Activity population IDs must be lists.');
                }
                $seen = [];
                foreach ($ids as $id) {
                    if (!is_string($id) || !preg_match('/^[1-9][0-9]*$/D', $id) || isset($seen[$id])) {
                        throw new RuntimeException('Activity population IDs must be unique source identifiers.');
                    }
                    $seen[$id] = true;
                }
            }
        }
        $eligibleAccounts = [];
        $eligibleUsers = [];
        $usersByAccount = [];
        foreach ($snapshot->rows('users') as $user) {
            $usersByAccount[(string) $user['account']][] = $user;
            if ($activity || $user['last_login'] >= $data['activation_cutoff']) {
                $eligibleAccounts[] = (string) $user['account'];
                $eligibleUsers[] = (string) $user['id'];
            }
        }
        $sorted = static function (array $values): array {
            $values = array_values(array_unique($values));
            sort($values, SORT_STRING);

            return $values;
        };
        $sourceAccounts = array_map('strval', array_column($snapshot->rows('accounts'), 'id'));
        if ($population['schema_version'] !== ($activity ? 2 : 1) || $population['purpose'] !== 'opening-population-review' || $population['source_identity'] !== $snapshot->sourceHost() ||
            $population['snapshot_sha256'] !== $snapshot->checksum() || $population['activation_cutoff'] !== $data['activation_cutoff'] ||
            ($activity && $population['activity_cutoff'] !== $data[$cutoffField]) ||
            $sorted($population['selected_account_ids']) !== $sorted($sourceAccounts) ||
            $sorted($population['eligible_account_ids']) !== $sorted($eligibleAccounts) || $sorted($population['eligible_source_user_ids']) !== $sorted($eligibleUsers)) {
            throw new RuntimeException('Complete frozen source population requires reconciliation.');
        }
        $retained = $policy['retained_source_account_ids'] ?? [];
        if (array_diff($retained, $sourceAccounts)) {
            throw new RuntimeException('A retained source account is outside the frozen snapshot.');
        }
        $retained = array_fill_keys($retained, true);
        $expectedScope = [];
        $accounts = [];
        $counts = ['candidate' => 0, 'blocked' => 0, 'excluded' => 0];
        $holdFingerprint = self::holdFingerprint();
        $ownersByCurrency = [];
        foreach ($preview['entries'] as $row) {
            $ownersByCurrency[$row['currency']][] = $row['owner_user_id'];
        }
        $receiptExclusions = [];
        foreach ($ownersByCurrency as $currency => $owners) {
            $receiptExclusions[$currency] = NativeOpeningHistory::currentByOwner($owners, $currency);
        }
        foreach ($preview['entries'] as $row) {
            $users = $usersByAccount[$row['source_account_id']] ?? [];
            $expectedScope[] = ['source_account' => $row['source_account_id'], 'owner_id' => $row['owner_user_id'], 'members' => $row['member_user_ids'], 'currency' => $row['currency'],
                'opening' => $row['exact_amount'], 'limit' => $row['credit_limit'], 'reviewed_reasons' => $row['review_reasons']];
            $reasons = array_values(array_diff($row['review_reasons'], $policy['reviewed_reasons']));
            if (isset($retained[$row['source_account_id']])) {
                $reasons[] = 'owner_retained_on_source';
            }
            if (!$activity) {
                $ownerRecent = false;
                foreach ($users as $user) {
                    if ($context->mappedId('users', (string) $user['id']) === $row['owner_user_id'] && $user['last_login'] >= $data['activation_cutoff']) {
                        $ownerRecent = true;
                        break;
                    }
                }
                if (!$ownerRecent) {
                    $reasons[] = 'owner_outside_activation_window';
                }
            }
            if (!in_array($row['currency'], $policy['currencies'], true)) {
                $reasons[] = 'unsupported_currency';
            }
            // An executable replay validates original receipts; preparation never repairs a pre-existing wallet.
            if ($initial) {
                if (AccountWallet::where('user_id', $row['owner_user_id'])->where('currency_code', $row['currency'])->exists()) {
                    $reasons[] = 'preexisting_wallet';
                }
                $cash = Credit::where('user_id', $row['owner_user_id'])->where('currency_code', $row['currency'])->get();
                if ($cash->count() > 1 || ($cash->isNotEmpty() && AccountAmount::parse($cash->first()->getRawOriginal('amount'))->exact() !== '0.0000')) {
                    $reasons[] = 'unmatched_cash';
                }
            }
            $source = AccountAmount::parse($row['exact_amount']);
            $effective = $source->compare(AccountAmount::parse('0')) > 0 ? AccountAmount::parse($source->halfUpCents()) : $source;
            $limit = AccountAmount::nonnegative($row['credit_limit']);
            $disposition = $row['disposition'] === 'excluded' ? 'excluded' : ($reasons ? 'blocked' : 'candidate');
            $counts[$disposition]++;
            $archive = [];
            $memberMappings = [];
            foreach ([['accounts', $row['source_account_id']], ...array_map(fn ($user) => ['users', (string) $user['id']], $users)] as [$table, $id]) {
                $verified = $customerLineage[$table][$id] ?? throw new RuntimeException('Verified customer archive is missing.');
                $archive[] = $verified;
                if ($table === 'users') {
                    $memberMappings[] = ['source_id' => $id, 'native_id' => $verified['mapping']['target_id']];
                }
            }
            $accounts[] = [...end($expectedScope), 'source_system' => 'billmanager:' . $data['source_identity'], 'member_mappings' => $memberMappings, 'effective_opening' => $effective->exact(),
                'rounding_delta' => $effective->subtract($source)->exact(), 'limit_exact' => $limit->exact(), 'disposition' => $disposition, 'blocked_reasons' => $reasons,
                'archive_fingerprint' => hash('sha256', CanonicalPolicy::bytes($archive)), 'hold_fingerprint' => $holdFingerprint,
                'receipt_exclusions' => $receiptExclusions[$row['currency']][$row['owner_user_id']]];
        }
        if ($expectedScope !== $bundle->accounts()) {
            throw new RuntimeException('Opening scope or reason acknowledgements changed.');
        }
        if ($holdFingerprint !== self::holdFingerprint()) {
            throw new RuntimeException('Migration holds changed during opening preparation.');
        }

        return ['schema_version' => $activity ? 2 : 1, 'purpose' => 'inactive-opening-preparation', 'application_authorized' => false, 'source_identity' => $data['source_identity'],
            'snapshot_sha256' => $snapshot->checksum(), 'input_sha256' => $bundle->digest(), 'population_fingerprint' => hash_file('sha256', $bundle->reference('population_review')),
            'policy_sha256' => hash('sha256', CanonicalPolicy::bytes($policy)), $cutoffField => $data[$cutoffField], 'activation_cutoff' => $data['activation_cutoff'],
            'import_id' => $data['import_id'], 'counts' => $counts, 'accounts' => $accounts];
    }

    public static function holdFingerprint(bool $locked = false): string
    {
        $query = DB::table('billmanager_holds')->orderBy('id');
        if ($locked) {
            $query->lockForUpdate();
        }

        return hash('sha256', CanonicalPolicy::bytes(array_map(fn ($row) => (array) $row, $query->get()->all())));
    }
}
