<?php

namespace App\Services\Accounts;

use App\Models\AccountDowngradeReceipt;
use App\Models\AccountWallet;
use App\Models\InvoicePaidProcessing;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Immutable original receipts already present in the accepted opening. */
final class NativeOpeningHistory
{
    private const OWNER_BATCH_SIZE = 128;

    public static function forOpening(int $ownerId, string $currency): array
    {
        $query = AccountWallet::where('user_id', $ownerId)->where('currency_code', $currency);
        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }
        $wallet = $query->first();
        if ($wallet) {
            return self::stored($wallet);
        }

        return self::current($ownerId, $currency);
    }

    public static function current(int $ownerId, string $currency): array
    {
        [$deposits, $downgrades] = self::currentQueries($currency);

        return [
            'deposit' => $deposits->where('invoices.user_id', $ownerId)->pluck('receipts.invoice_id')->map(fn ($id) => (int) $id)->all(),
            'downgrade' => $downgrades->where('user_id', $ownerId)->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ];
    }

    /** @return array<int, array{deposit: list<int>, downgrade: list<int>}> */
    public static function currentByOwner(array $ownerIds, string $currency): array
    {
        $histories = array_fill_keys($ownerIds, ['deposit' => [], 'downgrade' => []]);
        foreach (array_chunk(array_keys($histories), self::OWNER_BATCH_SIZE) as $owners) {
            [$deposits, $downgrades] = self::currentQueries($currency);
            foreach ($deposits->whereIn('invoices.user_id', $owners)->get(['invoices.user_id', 'receipts.invoice_id']) as $receipt) {
                $histories[(int) $receipt->user_id]['deposit'][] = (int) $receipt->invoice_id;
            }
            foreach ($downgrades->whereIn('user_id', $owners)->toBase()->get(['user_id', 'id']) as $receipt) {
                $histories[(int) $receipt->user_id]['downgrade'][] = (int) $receipt->id;
            }
        }

        return $histories;
    }

    private static function currentQueries(string $currency): array
    {
        $table = (new InvoicePaidProcessing)->getTable();

        $deposits = DB::table($table . ' as receipts')->join('invoices', 'invoices.id', '=', 'receipts.invoice_id')
            ->where('invoices.currency_code', $currency)->where('receipts.origin', 'native')
            ->whereNotNull('receipts.processed_at')->orderBy('receipts.invoice_id');
        $downgrades = AccountDowngradeReceipt::where('currency_code', $currency)->orderBy('id');
        if (DB::transactionLevel() > 0) {
            $deposits->lockForUpdate();
            $downgrades->lockForUpdate();
        }

        return [$deposits, $downgrades];
    }

    private static function stored(AccountWallet $wallet): array
    {
        $history = $wallet->opening_evidence['native_income_exclusions'] ?? null;
        if (!is_array($history) || array_keys($history) !== ['deposit', 'downgrade']) {
            throw new RuntimeException('Original native opening history is missing.');
        }
        foreach ($history as $ids) {
            if (!is_array($ids) || !array_is_list($ids)) {
                throw new RuntimeException('Original native opening history is invalid.');
            }
            $last = 0;
            foreach ($ids as $id) {
                if (!is_int($id) || $id <= $last) {
                    throw new RuntimeException('Original native opening receipt identities are invalid.');
                }
                $last = $id;
            }
        }

        return $history;
    }

    public static function assertEligible(AccountWallet $wallet, string $kind, array $proof): void
    {
        $history = self::stored($wallet);
        $id = $kind === 'deposit' ? $proof['invoice_id'] : ($proof['receipt_id'] ?? null);
        if (!in_array($kind, ['deposit', 'downgrade'], true) || !is_int($id) || in_array($id, $history[$kind], true) ||
            $proof['processed_at'] < $wallet->created_at->format('Y-m-d H:i:s')) {
            throw new RuntimeException('Income predating the original opening cannot be credited again.');
        }
    }
}
