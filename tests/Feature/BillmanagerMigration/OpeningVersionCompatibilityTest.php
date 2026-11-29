<?php

namespace Tests\Feature\BillmanagerMigration;

use App\Models\AccountOpeningBatch;
use App\Services\Accounts\OpeningEvidence;
use App\Services\BillmanagerMigration\Opening\InactiveOpeningAuthority;
use App\Services\BillmanagerMigration\Opening\OpeningAttemptJournal;
use App\Services\BillmanagerMigration\Opening\OpeningBatchOperator;
use App\Services\BillmanagerMigration\Opening\OpeningBundle;
use App\Services\BillmanagerMigration\Opening\OpeningPreparation;
use App\Services\BillmanagerMigration\Opening\OpeningReceiptVerifier;
use App\Services\BillmanagerMigration\Opening\OpeningTargetState;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Concerns\UsesCommittedDatabase;
use Tests\Fixtures\Opening\AcceptedFixture;
use Tests\Fixtures\Opening\CaptureProofFixture;
use Tests\Fixtures\Opening\MigrationFixture;
use Tests\Fixtures\Opening\ProofFactory;
use Tests\TestCase;

#[Group('opening-native')]
class OpeningVersionCompatibilityTest extends TestCase
{
    use UsesCommittedDatabase { tearDown as private committedTearDown; }

    private array $argv;

    protected function setUp(): void
    {
        parent::setUp();
        $this->argv = $_SERVER['argv'];
        $_SERVER['argv'] = [base_path('artisan'), 'billmanager:openings:apply'];
    }

    protected function tearDown(): void
    {
        $_SERVER['argv'] = $this->argv;
        ProofFactory::cleanup();
        $this->committedTearDown();
    }

    private function denied(callable $call): void
    {
        $before = (new OpeningTargetState)->capture();
        try {
            $call();
        } catch (RuntimeException $e) {
            self::assertNotSame('', $e->getMessage());
            self::assertSame($before, (new OpeningTargetState)->capture());

            return;
        }
        self::fail('Invalid opening proof was accepted.');
    }

    public function test_schema1_input_and_historical_receipts_keep_original_contracts(): void
    {
        $p = AcceptedFixture::make(realBackup: true);
        config(['account-opening.journal_directory' => $p['dir']]);
        $inputBytes = file_get_contents($p['dir'] . '/input.json');
        $report = (new OpeningPreparation)->prepare(OpeningBundle::load($p['dir'] . '/input.json'));
        self::assertSame($inputBytes, file_get_contents($p['dir'] . '/input.json'));
        self::assertFalse(OpeningBundle::load($p['dir'] . '/input.json')->executable());
        self::assertSame(1, $p['data']['schema_version']);
        self::assertSame($p['bundle']->snapshot()->checksum(), $report['snapshot_sha256']);
        (new OpeningBatchOperator)->apply($p['bundle'], $p['dir'] . '/approval.json', $p['dir'] . '/approval-signature.json');
        $original = (array) DB::table('account_opening_receipts')->sole();
        $proof = json_decode($original['delta'], true, flags: JSON_THROW_ON_ERROR)['fence_proof'];
        self::assertSame(['payload_b64', 'signature'], array_keys($proof));
        $rows = OpeningReceiptVerifier::committedRows($p['bundle'], AccountOpeningBatch::sole());
        self::assertArrayNotHasKey('fence_history', $rows[1]);
        self::assertSame('sealed', (new OpeningReceiptVerifier)->verify($p['bundle'], AccountOpeningBatch::sole())['status']);
        self::assertSame($original, (array) DB::table('account_opening_receipts')->sole());
    }

    public function test_v2_cannot_borrow_any_v1_authority_component(): void
    {
        $p = CaptureProofFixture::ready();
        $v2Bytes = file_get_contents($p['bundle_path']);
        $data = $p['data'];
        $data['schema_version'] = 1;
        $path = $p['dir'] . '/v1-with-v2-fields.json';
        ProofFactory::write($path, json_encode($data));
        $this->denied(fn () => OpeningBundle::load($path));
        $input = json_decode(file_get_contents($p['dir'] . '/input.json'), true, flags: JSON_THROW_ON_ERROR);
        $input['schema_version'] = 2;
        $path = $p['dir'] . '/v2-input.json';
        ProofFactory::write($path, json_encode($input));
        $this->denied(fn () => OpeningBundle::load($path));
        $authority = fn () => new InactiveOpeningAuthority($p['bundle'], $p['approval_path'], $p['signature_path'], $p['process']);
        $pointer = $p['pointer_record'];
        unset($pointer['history']);
        $pointer['schema_version'] = 1;
        ProofFactory::write($p['pointer_path'], json_encode($pointer));
        $this->denied(fn () => $authority()->assertFenceCurrent());
        ProofFactory::write($p['pointer_path'], json_encode($p['pointer_record']));
        $this->denied(fn () => (new InactiveOpeningAuthority($p['bundle'], $p['dir'] . '/approval.json', $p['dir'] . '/approval-signature.json', $p['process']))->assertApproved($p['evidence']));
        self::assertSame($v2Bytes, file_get_contents($p['bundle_path']));
        self::assertSame(0, DB::table('account_opening_receipts')->count());
    }

    public function test_activity_scoped_batch_and_receipt_bind_the_cutoff_and_keep_the_wallet_inactive(): void
    {
        $cutoff = '2022-01-01 00:00:00';
        $p = CaptureProofFixture::ready(['activity_cutoff' => $cutoff, 'tables' => MigrationFixture::olderService(), 'inventory_version' => 2]);
        self::assertSame(3, $p['data']['schema_version']);
        self::assertSame($cutoff, $p['approval']['activity_cutoff']);
        self::assertSame($cutoff, $p['bundle']->snapshot()->activityCutoff());

        $changed = [...$p['approval'], 'activity_cutoff' => '2022-01-02 00:00:00', 'activation_cutoff' => '2022-01-02 00:00:00'];
        $pair = ($p['sign'])('other-activity-cutoff', $changed);
        $original = $p['evidence'];
        $evidence = new OpeningEvidence($original->sourceSystem, $original->sourceAccount, $original->ownerId, $original->currency, $original->opening,
            $original->limit, $original->snapshotHash, $original->policyHash, $pair['payload']['sha256'], false);
        $authority = new InactiveOpeningAuthority($p['bundle'], $pair['payload']['path'], $pair['signature']['path'], $p['process']);
        $this->denied(fn () => $authority->assertApproved($evidence));

        $connection = DB::connection();
        $archiveReads = static fn () => count(array_filter($connection->getQueryLog(), static fn ($query) =>
            str_contains(str_replace(['`', '"'], '', $query['query']), 'select source_id, source_account_id, payload from billmanager_records')));
        $readsSourceMembership = static function (string $sql): bool {
            $sql = str_replace(['`', '"'], '', $sql);

            return str_starts_with($sql, 'select user_id, source_user_id from billmanager_members where account_id = ')
                || str_starts_with($sql, 'select account_id, source_user_id, user_id from billmanager_members where account_id in (');
        };
        $replaysOutsideTransaction = 0;
        $connection->getEventDispatcher()->listen(QueryExecuted::class, static function (QueryExecuted $event) use ($connection, $readsSourceMembership, &$replaysOutsideTransaction) {
            if ($event->connection === $connection && $connection->transactionLevel() === 0 && $readsSourceMembership($event->sql)) {
                $replaysOutsideTransaction++;
            }
        });
        $sourceReplaysAfterReceipt = null;
        $connection->getEventDispatcher()->listen(TransactionCommitted::class, static function (TransactionCommitted $event) use ($connection, $readsSourceMembership, &$sourceReplaysAfterReceipt) {
            if ($event->connection !== $connection || $connection->transactionLevel() !== 0 || $sourceReplaysAfterReceipt !== null) {
                return;
            }
            foreach ($connection->getQueryLog() as $query) {
                $sql = str_replace(['`', '"'], '', $query['query']);
                if (str_starts_with($sql, 'insert into account_opening_receipts ')) {
                    $sourceReplaysAfterReceipt = 0;
                } elseif ($sourceReplaysAfterReceipt !== null && $readsSourceMembership($sql)) {
                    $sourceReplaysAfterReceipt++;
                }
            }
        });
        $connection->enableQueryLog();
        try {
            (new OpeningBatchOperator)->apply($p['bundle'], $p['approval_path'], $p['signature_path']);
            self::assertSame(0, $sourceReplaysAfterReceipt, 'Use the current inventory to verify the prepared source facts after receipt insertion.');
            self::assertSame(5, $replaysOutsideTransaction, 'Use the verified receipts for the pre-opening inventory comparison.');
            self::assertSame(4, $archiveReads(), 'The two source archive tables are read before and once under the batch lock.');
            $connection->flushQueryLog();
            self::assertSame('sealed', (new OpeningReceiptVerifier)->verify($p['bundle'], AccountOpeningBatch::sole())['status']);
            self::assertSame(2, $archiveReads(), 'An independent receipt verifier must reread the financial archive.');
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }
        $rows = OpeningReceiptVerifier::committedRows($p['bundle'], AccountOpeningBatch::sole());
        self::assertCount(2, $rows);
        self::assertSame($p['history']['history_ref'], $rows[1]['fence_history']);
        self::assertSame('12.3400', DB::table('account_wallets')->sole()->balance);
        self::assertFalse((bool) DB::table('account_wallets')->sole()->active);
    }

    public function test_shared_snapshot_parse_still_checks_both_original_files(): void
    {
        $fixture = MigrationFixture::input();
        $bundle = OpeningBundle::load($fixture['path']);
        [$snapshot, $context] = $bundle->snapshotAndContext();
        self::assertSame($snapshot, OpeningBundle::load($fixture['path'])->snapshot());
        self::assertSame($bundle->data()['import_id'], $context->importId);
        self::assertSame($snapshot->sourceHost(), $context->sourceHost);

        foreach (['snapshot', 'snapshot_checksum'] as $name) {
            $path = $bundle->reference($name);
            $original = file_get_contents($path);
            try {
                ProofFactory::write($path, $original . ' ');
                $this->denied(fn () => $bundle->snapshot());
                $this->denied(fn () => $bundle->snapshotAndContext());
            } finally {
                ProofFactory::write($path, $original);
            }
        }
        self::assertSame($bundle->snapshot(), OpeningBundle::load($fixture['path'])->snapshot());
    }

    public function test_activity_checks_current_inventory_before_the_next_account(): void
    {
        $tables = MigrationFixture::olderService();
        $tables['accounts'] = [['id' => '10'], ['id' => '20']];
        $tables['users'][] = [...$tables['users'][0], 'id' => '21', 'account' => '20', 'email' => 'second-opening@example.invalid', 'last_login' => '2025-01-01 00:00:00'];
        $tables['subaccounts'] = [
            ['id' => '31', 'account' => '10', 'currency' => '1', 'balance' => '12.3400', 'creditlimit' => '0.0000', 'allowpostpaid' => 'off', 'active' => 'on'],
            ['id' => '41', 'account' => '20', 'currency' => '1', 'balance' => '2.0000', 'creditlimit' => '0.0000', 'allowpostpaid' => 'off', 'active' => 'on'],
        ];
        $p = CaptureProofFixture::ready(['activity_cutoff' => '2022-01-01 00:00:00', 'tables' => $tables, 'inventory_version' => 2]);
        self::assertCount(2, $p['bundle']->accounts());
        $changed = false;
        $connection = DB::connection();
        $connection->getEventDispatcher()->listen(TransactionCommitted::class, static function (TransactionCommitted $event) use ($connection, &$changed) {
            if (!$changed && $event->connection === $connection && $connection->transactionLevel() === 0 && $connection->table('account_opening_receipts')->count() === 1) {
                $changed = true;
                $connection->table('billmanager_holds')->update(['reason' => 'changed-between-accounts']);
            }
        });
        try {
            (new OpeningBatchOperator)->apply($p['bundle'], $p['approval_path'], $p['signature_path']);
            self::fail('A second account opened after the target state changed.');
        } catch (RuntimeException $error) {
            self::assertSame('Unreceipted target state changed.', $error->getMessage());
        }
        self::assertTrue($changed);
        self::assertSame('10', DB::table('account_opening_receipts')->sole()->source_account);
        self::assertSame(1, DB::table('account_wallets')->count());
        self::assertCount(1, (new OpeningAttemptJournal($p['evidence']->grantHash))->attempts($p['bundle']));
    }

    public static function changedSourceProofs(): array
    {
        return [
            'preparation' => ['preparation', 'Opening evidence bytes changed.'],
            'snapshot' => ['snapshot', 'Opening evidence bytes changed.'],
            'checksum' => ['snapshot_checksum', 'Opening snapshot checksum changed.'],
            'baseline SQL' => ['target_sql', 'Opening evidence bytes changed.'],
        ];
    }

    #[DataProvider('changedSourceProofs')]
    public function test_activity_rejects_changed_source_proof_after_receipt_insert(string $reference, string $message): void
    {
        $p = CaptureProofFixture::ready(['activity_cutoff' => '2022-01-01 00:00:00', 'tables' => MigrationFixture::olderService(), 'inventory_version' => 2]);
        $path = $p['bundle']->reference($reference);
        $original = file_get_contents($path);
        $changed = false;
        DB::listen(static function (QueryExecuted $event) use ($path, $original, &$changed) {
            if (!$changed && str_starts_with(str_replace(['`', '"'], '', $event->sql), 'insert into account_opening_receipts ')) {
                ProofFactory::write($path, $original . "\n");
                $changed = true;
            }
        });
        try {
            (new OpeningBatchOperator)->apply($p['bundle'], $p['approval_path'], $p['signature_path']);
            self::fail('The batch committed after its source proof changed.');
        } catch (RuntimeException $error) {
            self::assertSame($message, $error->getMessage());
        } finally {
            ProofFactory::write($path, $original);
        }
        self::assertTrue($changed);
        self::assertSame(0, DB::table('account_opening_receipts')->count());
        self::assertSame(0, DB::table('account_wallets')->count());
        self::assertSame(0, DB::table('credits')->count());
        self::assertSame('opening', AccountOpeningBatch::sole()->state);
    }

    public function test_activity_rejects_an_inventory_change_during_final_release_readback(): void
    {
        $p = CaptureProofFixture::ready(['activity_cutoff' => '2022-01-01 00:00:00', 'tables' => MigrationFixture::olderService(), 'inventory_version' => 2]);
        $owner = DB::table('users')->where('id', $p['owner_id']);
        $original = $owner->value('email');
        $releaseReads = null;
        DB::listen(static function (QueryExecuted $event) use ($owner, &$releaseReads) {
            $sql = str_replace(['`', '"'], '', $event->sql);
            if (str_starts_with($sql, 'insert into account_opening_receipts ')) {
                $releaseReads = 0;
            } elseif ($releaseReads !== null && $sql === 'select * from settings order by id asc' && ++$releaseReads === 2) {
                $owner->update(['email' => 'changed-during-final-check@example.invalid']);
            }
        });
        try {
            (new OpeningBatchOperator)->apply($p['bundle'], $p['approval_path'], $p['signature_path']);
            self::fail('An opening committed after its target inventory changed.');
        } catch (RuntimeException $error) {
            self::assertSame('Unreceipted target state changed.', $error->getMessage());
        }
        self::assertSame(2, $releaseReads);
        self::assertSame($original, $owner->value('email'));
        self::assertSame(0, DB::table('account_opening_receipts')->count());
        self::assertSame(0, DB::table('account_wallets')->count());
        self::assertSame(0, DB::table('credits')->count());
    }
}
