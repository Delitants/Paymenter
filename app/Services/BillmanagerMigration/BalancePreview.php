<?php

namespace App\Services\BillmanagerMigration;

use App\Models\BillmanagerRecord;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class BalancePreview
{
    private const CUSTOMER_READ_BATCH_SIZE = 128;

    public function __construct(private readonly FinancialReconciler $financial = new FinancialReconciler) {}

    public function prepare(Snapshot $snapshot, ImportContext $context, string $activationCutoff, ?string $creditLimitPolicy = null): array
    {
        return $this->prepareWithCustomerLineage($snapshot, $context, $activationCutoff, $creditLimitPolicy)['plan'];
    }

    /** Include the original raw archive rows used to verify the preview. */
    public function prepareWithCustomerLineage(Snapshot $snapshot, ImportContext $context, string $activationCutoff, ?string $creditLimitPolicy = null): array
    {
        if ($creditLimitPolicy !== null && $creditLimitPolicy !== 'preserve') {
            throw new RuntimeException('Unsupported credit limit policy');
        }
        $activityCutoff = $snapshot->activityCutoff();
        if ($activityCutoff !== null && $activationCutoff !== $activityCutoff) {
            throw new RuntimeException('Activity balance preview requires the verified account cutoff');
        }
        $import = DB::table('billmanager_imports')->where([
            'id' => $context->importId, 'source_host' => $snapshot->sourceHost(), 'snapshot_sha256' => $snapshot->checksum(),
        ]);
        if ($snapshot->sourceHost() !== $context->sourceHost || !$import->exists()) {
            throw new RuntimeException('Balance preview snapshot lineage requires reconciliation');
        }
        $this->financial->compare($snapshot, $context);
        $accounts = $snapshot->rows('accounts');
        $users = $snapshot->rows('users');
        $accountLineage = $this->customerLineage($accounts, 'accounts', 'billmanager_accounts', $context);
        $userLineage = $this->customerLineage($users, 'users', 'users', $context);
        $usersByAccount = [];
        foreach ($users as $user) {
            $usersByAccount[(string) $user['account']][] = $user;
        }
        $owners = [];
        $members = [];
        $eligible = [];
        $disabledOwners = [];
        $verified = ['accounts' => [], 'users' => []];
        foreach ($accounts as $source) {
            [$mapping, $archives, $account, $nativeMembers] = $accountLineage[$source['id']];
            $account ??= DB::table('billmanager_accounts')->where('id', $mapping->target_id)->sole();
            if ((string) $account->source_account_id !== (string) $source['id']) {
                throw new RuntimeException('Account mapping conflicts with source identity');
            }
            $verified['accounts'][$source['id']] = $this->verifyCustomerArchive($mapping, $source, 'accounts', $context, $archives);
            $expected = [];
            foreach ($usersByAccount[(string) $source['id']] ?? [] as $user) {
                [$userMapping, $userArchives, $native] = $userLineage[$user['id']];
                $id = $userMapping->target_id;
                $native ??= User::findOrFail($id);
                if (mb_strtolower(trim($native->email)) !== mb_strtolower(trim($user['email']))) {
                    throw new RuntimeException('Mapped customer identity requires reconciliation');
                }
                $verified['users'][$user['id']] = $this->verifyCustomerArchive($userMapping, $user, 'users', $context, $userArchives);
                if (!MigrationHold::isHeld($native)) {
                    throw new RuntimeException('Balance preview requires held source members');
                }
                $expected[(int) $user['id']] = (int) $id;
                if ($activityCutoff === null && $user['last_login'] >= $activationCutoff) {
                    $eligible[$source['id']] = true;
                }
                if ($activityCutoff !== null && $user['enabled'] === 'off' && (int) $account->owner_user_id === (int) $id) {
                    $disabledOwners[$source['id']] = true;
                }
            }
            $actual = $nativeMembers?->pluck('user_id', 'source_user_id')->map(fn ($id) => (int) $id)->all() ?? [];
            ksort($expected);
            ksort($actual);
            if (!$expected || $expected !== $actual || !in_array((int) $account->owner_user_id, $expected, true)) {
                throw new RuntimeException('Account owner or membership requires reconciliation');
            }
            if (in_array((int) $account->owner_user_id, $owners, true)) {
                throw new RuntimeException('Multiple source accounts resolve to one wallet owner');
            }
            $owners[$source['id']] = (int) $account->owner_user_id;
            $members[$source['id']] = array_values($expected);
        }
        if (!$import->exists()) {
            throw new RuntimeException('Balance preview snapshot lineage requires reconciliation');
        }

        $currencies = array_column($snapshot->rows('currencies'), 'iso', 'id');
        $promisedBySubaccount = [];
        foreach ($snapshot->rows('payments') as $payment) {
            if ((int) $payment['status'] === 3) {
                $promisedBySubaccount[(string) $payment['subaccount']][] = $payment;
            }
        }
        $entries = [];
        $identities = [];
        $counts = ['entries' => 0, 'eligible' => 0, 'positive' => 0, 'zero' => 0, 'debt' => 0, 'excluded' => 0, 'review_required' => 0];
        foreach ($snapshot->rows('subaccounts') as $row) {
            $account = $row['account'];
            if (!isset($owners[$account])) {
                throw new RuntimeException('Balance account has no verified owner');
            }
            $currency = $currencies[$row['currency']] ?? throw new RuntimeException('Unknown balance currency');
            $identity = $account . ':' . $currency;
            if (isset($identities[$identity])) {
                throw new RuntimeException('Multiple balances for one source account and currency');
            }
            $identities[$identity] = true;
            $exact = BigDecimal::of(FinancialRows::decimal($row['balance']));
            $rounded = $exact->toScale(2, RoundingMode::HALF_UP);
            $creditLimit = FinancialRows::decimal($row['creditlimit']);
            $isEligible = $activityCutoff !== null || isset($eligible[$account]);
            $reasons = [];
            if (!DB::table('currencies')->where('code', $currency)->exists()) {
                $reasons[] = 'native_currency_unavailable';
            }
            if ($rounded->abs()->isGreaterThan('999999999999999.99')) {
                $reasons[] = 'native_amount_out_of_range';
            }
            if (!$exact->isNegative() && $exact->isPositive() && $rounded->isZero()) {
                $reasons[] = 'below_native_precision';
            }
            if ($exact->isNegative()) {
                $reasons[] = 'debt';
            }
            if (!BigDecimal::of($creditLimit)->isZero()) {
                $reasons[] = $creditLimitPolicy === 'preserve' ? 'credit_limit_activation' : 'credit_limit_policy';
            }
            if (($row['allowpostpaid'] ?? null) !== 'off') {
                $reasons[] = 'postpaid_policy';
            }
            if (($row['active'] ?? null) !== 'on') {
                $reasons[] = 'inactive_or_unknown_subaccount';
            }
            if (count($members[$account]) > 1) {
                $reasons[] = 'shared_account';
            }
            if (isset($disabledOwners[$account])) {
                $reasons[] = 'source_owner_disabled';
            }
            $provisional = [];
            foreach ($promisedBySubaccount[(string) $row['id']] ?? [] as $payment) {
                if (!isset($payment['usedamount']) || BigDecimal::of(FinancialRows::decimal($payment['subaccountamount']))
                    ->minus(FinancialRows::decimal($payment['usedamount']))->isPositive()) {
                    $provisional[] = (string) $payment['id'];
                }
            }
            if ($provisional) {
                $reasons[] = 'provisional_funds';
            }
            sort($reasons);
            sort($provisional, SORT_NATURAL);
            $disposition = !$isEligible ? 'excluded' : ($exact->isNegative() ? 'debt_review' : ($exact->isZero() ? 'zero' : 'credit_proposal'));
            $entries[] = ['source_account_id' => (string) $account, 'source_subaccount_id' => (string) $row['id'],
                'currency' => $currency, 'owner_user_id' => $owners[$account], 'member_user_ids' => $members[$account],
                'exact_amount' => (string) $exact, 'rounded_amount' => (string) $rounded,
                'rounding_delta' => (string) $rounded->minus($exact), 'credit_limit' => $creditLimit,
                'disposition' => $disposition, 'proposed_credit' => $isEligible && $exact->isPositive() ? (string) $rounded : '0.00',
                'review_reasons' => $reasons, 'provisional_payment_ids' => $provisional];
            if ($creditLimitPolicy === 'preserve') {
                $limit = BigDecimal::of($creditLimit);
                if ($limit->isNegative()) {
                    throw new RuntimeException('Negative source credit limit requires reconciliation');
                }
                $zero = BigDecimal::of('0.0000');
                $debt = $exact->isNegative() ? $exact->abs() : $zero;
                $remaining = $limit->minus($debt);
                $excess = $remaining->isNegative() ? $remaining->abs() : $zero;
                $remaining = $remaining->isNegative() ? $zero : $remaining;
                $entries[array_key_last($entries)]['credit_facility'] = [
                    'source_limit' => $creditLimit, 'opening_debt' => (string) $debt,
                    'remaining_limit' => (string) $remaining, 'cent_headroom' => (string) $remaining->toScale(2, RoundingMode::FLOOR),
                    'excess_debt' => (string) $excess, 'activation_authorized' => false,
                ];
            }
            $counts['entries']++;
            $counts[$isEligible ? 'eligible' : 'excluded']++;
            if ($isEligible) {
                $counts[$exact->isNegative() ? 'debt' : ($exact->isZero() ? 'zero' : 'positive')]++;
            }
            if ($reasons) {
                $counts['review_required']++;
            }
        }
        usort($entries, fn ($a, $b) => [(int) $a['source_account_id'], $a['currency']] <=> [(int) $b['source_account_id'], $b['currency']]);

        $plan = ['schema_version' => 1, 'status' => 'balance_preview', 'application_authorized' => false,
            'source_host' => $snapshot->sourceHost(), 'snapshot_sha256' => $snapshot->checksum(),
            'captured_at_utc' => $snapshot->capturedAt(), 'source_timezone' => $snapshot->sourceTimezone(),
            'activation_cutoff' => $activationCutoff, 'counts' => $counts, 'entries' => $entries];
        if ($activityCutoff !== null) {
            $plan['activity_cutoff'] = $activityCutoff;
        }
        if ($creditLimitPolicy !== null) {
            $plan['credit_limit_policy'] = $creditLimitPolicy;
        }

        return ['plan' => $plan, 'customer_lineage' => $verified];
    }

    private function customerLineage(array $source, string $table, string $targetTable, ImportContext $context): array
    {
        $result = [];
        foreach (array_chunk(array_map('strval', array_column($source, 'id')), self::CUSTOMER_READ_BATCH_SIZE) as $ids) {
            $mappings = DB::table('billmanager_mappings')->where([
                'source_host' => $context->sourceHost, 'source_table' => $table, 'target_table' => $targetTable,
            ])->whereIn('source_id', $ids)->get();
            $bySource = $mappings->groupBy('source_id');
            $targetIds = $mappings->pluck('target_id')->unique()->all();
            $nativeRows = $targetTable === 'users'
                ? User::query()->whereKey($targetIds)->get()->keyBy('id')
                : DB::table($targetTable)->whereIn('id', $targetIds)->get()->keyBy('id');
            $membersByAccount = $targetTable === 'billmanager_accounts'
                ? DB::table('billmanager_members')->whereIn('account_id', $targetIds)
                    ->get(['account_id', 'source_user_id', 'user_id'])->groupBy('account_id')
                : new Collection;
            $historicalImports = $mappings->groupBy('import_id')->except([$context->importId]);
            $archives = BillmanagerRecord::query()
                ->join('billmanager_imports', 'billmanager_imports.id', '=', 'billmanager_records.import_id')
                ->where(['billmanager_records.source_table' => $table, 'billmanager_imports.source_host' => $context->sourceHost])
                ->where(function ($query) use ($ids, $context, $historicalImports) {
                    $query->where(fn ($current) => $current->where('billmanager_records.import_id', $context->importId)
                        ->whereIn('billmanager_records.source_id', $ids));
                    foreach ($historicalImports as $import => $originalMappings) {
                        $query->orWhere(fn ($original) => $original->where('billmanager_records.import_id', $import)
                            ->whereIn('billmanager_records.source_id', $originalMappings->pluck('source_id')->all()));
                    }
                })->get(['billmanager_records.*'])->groupBy(['source_id', 'import_id']);
            foreach ($ids as $id) {
                $matches = $bySource->get($id);
                if ($matches?->count() !== 1) {
                    throw new RuntimeException('Customer mapping requires reconciliation');
                }
                $mapping = $matches->first();
                $result[$id] = [$mapping, $archives->get($id), $nativeRows->get($mapping->target_id),
                    $membersByAccount->get($mapping->target_id)];
            }
        }

        return $result;
    }

    private function verifyCustomerArchive(object $mapping, array $source, string $table, ImportContext $context, ?Collection $archives): array
    {
        $historical = $archives?->get($mapping->import_id);
        if ($historical?->count() !== 1) {
            throw new RuntimeException('Customer mapping source lineage requires reconciliation');
        }
        $record = $historical->first();
        $payload = $record->payload;
        $account = $table === 'accounts' ? $source['id'] : $source['account'];
        if ((string) $record->source_account_id !== (string) $account
            || (string) ($payload['id'] ?? '') !== (string) $source['id']
            || !hash_equals($record->payload_sha256, hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)))
            || ($table === 'users' && (string) ($payload['account'] ?? '') !== (string) $account)) {
            throw new RuntimeException('Archived customer identity requires reconciliation');
        }
        // Mapping lineage is historical. Current details must come from the exact
        // immutable refresh being previewed, after native identity reconciliation.
        $current = $archives->get($context->importId)?->first();
        $currentPayload = $current === $record ? $payload : $current?->payload;
        if (!$current || (string) $current->source_account_id !== (string) $account || $currentPayload !== $source
            || ($current !== $record && !hash_equals($current->payload_sha256, hash('sha256', json_encode($currentPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))))) {
            throw new RuntimeException('Current customer archive requires reconciliation');
        }

        return ['mapping' => (array) $mapping, 'record' => $record->getRawOriginal()];
    }
}
