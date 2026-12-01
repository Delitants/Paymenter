<?php

namespace Tests\Feature\BillmanagerMigration;

use App\Models\Service;
use App\Models\User;
use App\Services\BillmanagerMigration\Opening\CanonicalPolicy;
use App\Services\BillmanagerMigration\Opening\OpeningBackupVerifier;
use App\Services\BillmanagerMigration\Opening\OpeningBundle;
use App\Services\BillmanagerMigration\Opening\OpeningPreparation;
use App\Services\BillmanagerMigration\Opening\OpeningTargetState;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\Concerns\UsesCommittedDatabase;
use Tests\Fixtures\Opening\MigrationFixture;
use Tests\Fixtures\Opening\ProofFactory;
use Tests\TestCase;

#[Group('opening-native')]
class OpeningPreparationTest extends TestCase
{
    use UsesCommittedDatabase { tearDown as private committedTearDown; }

    protected function tearDown(): void
    {
        ProofFactory::cleanup();
        $this->committedTearDown();
    }

    private function denied(callable $call): void
    {
        try {
            $call();
        } catch (RuntimeException $e) {
            self::assertNotSame('', $e->getMessage());

            return;
        }
        self::fail('Changed preparation was accepted.');
    }

    public function test_preparation_is_read_only_and_requires_complete_scope(): void
    {
        self::assertTrue(class_exists(OpeningPreparation::class), 'Read-only opening preparation is missing.');
        $p = MigrationFixture::input();
        $before = (new OpeningTargetState)->capture();
        $report = (new OpeningPreparation)->prepare(OpeningBundle::load($p['path']));
        self::assertFalse($report['application_authorized']);
        self::assertSame(1, $report['counts']['candidate']);
        self::assertSame('12.3500', $report['accounts'][0]['effective_opening']);
        self::assertSame($before, (new OpeningTargetState)->capture());
        $changed = $p['input'];
        $changed['scope'] = [];
        MigrationFixture::writeInput($p['path'], $changed);
        $this->denied(fn () => (new OpeningPreparation)->prepare(OpeningBundle::load($p['path'])));
        self::assertSame($before, (new OpeningTargetState)->capture());
    }

    public function test_original_archive_cutoff_is_distinct_from_activation_cutoff(): void
    {
        self::assertTrue(class_exists(OpeningBundle::class), 'Opening input validation is missing.');
        $p = MigrationFixture::input([], '2026-06-01T00:00:00Z', '2024-06-01 00:00:00');
        $report = (new OpeningPreparation)->prepare(OpeningBundle::load($p['path']));
        self::assertSame('2024-01-01 00:00:00', $report['login_cutoff']);
        self::assertSame('2024-06-01 00:00:00', $report['activation_cutoff']);
        $input = $p['input'];
        $input['activation_cutoff'] = '2023-01-01 00:00:00';
        MigrationFixture::writeInput($p['path'], $input);
        $this->denied(fn () => (new OpeningPreparation)->prepare(OpeningBundle::load($p['path'])));
    }

    public function test_activity_preparation_includes_an_older_active_service_without_a_recent_login(): void
    {
        $cutoff = '2022-01-01 00:00:00';
        $p = MigrationFixture::input(MigrationFixture::olderService(), activityCutoff: $cutoff);
        $before = (new OpeningTargetState)->capture();
        $report = (new OpeningPreparation)->prepare(OpeningBundle::load($p['path']));
        self::assertSame($cutoff, $report['activity_cutoff']);
        self::assertSame($cutoff, $report['activation_cutoff']);
        self::assertSame(['candidate' => 1, 'blocked' => 0, 'excluded' => 0], $report['counts']);
        self::assertSame('12.3500', $report['accounts'][0]['effective_opening']);
        self::assertFalse($report['application_authorized']);
        self::assertSame($before, (new OpeningTargetState)->capture());
    }

    public function test_explicitly_retained_account_stays_blocked_during_activity_opening(): void
    {
        $tables = MigrationFixture::olderService();
        $tables['accounts'] = [['id' => '10'], ['id' => '30']];
        $tables['users'][] = ['id' => '31', 'account' => '30', 'enabled' => 'on', 'level' => '16',
            'email' => 'candidate@example.invalid', 'realname' => 'Synthetic Candidate', 'last_login' => '2025-01-01 00:00:00'];
        $tables['items'][] = ['id' => '40', 'account' => '30', 'status' => '2', 'createdate' => '2019-01-01 00:00:00'];
        $tables['subaccounts'] = [
            ['id' => '51', 'account' => '10', 'currency' => '1', 'balance' => '12.3450', 'creditlimit' => '15.0000', 'allowpostpaid' => 'off', 'active' => 'on'],
            ['id' => '52', 'account' => '30', 'currency' => '1', 'balance' => '5.0000', 'creditlimit' => '0.0000', 'allowpostpaid' => 'off', 'active' => 'on'],
        ];
        $fixture = MigrationFixture::input($tables, activityCutoff: '2022-01-01 00:00:00');
        $before = (new OpeningTargetState)->capture();
        $original = (new OpeningPreparation)->prepare(OpeningBundle::load($fixture['path']));
        self::assertSame(2, $original['counts']['candidate']);

        $this->retainInPolicy($fixture, ['10']);
        $report = (new OpeningPreparation)->prepare(OpeningBundle::load($fixture['path']));
        $accounts = array_column($report['accounts'], null, 'source_account');
        self::assertSame(['candidate' => 1, 'blocked' => 1, 'excluded' => 0], $report['counts']);
        self::assertSame('candidate', $accounts['30']['disposition']);
        self::assertSame('blocked', $accounts['10']['disposition']);
        self::assertSame(['owner_retained_on_source'], $accounts['10']['blocked_reasons']);
        self::assertSame('12.3450', $accounts['10']['opening']);
        self::assertSame('15.0000', $accounts['10']['limit_exact']);
        self::assertNotSame($original['policy_sha256'], $report['policy_sha256']);
        self::assertSame($before, (new OpeningTargetState)->capture());
    }

    public function test_retention_requires_unique_activity_account_ids_from_the_frozen_snapshot(): void
    {
        $fixture = MigrationFixture::input(MigrationFixture::olderService(), activityCutoff: '2022-01-01 00:00:00');
        foreach ([['999'], ['10', '10'], [10], ['010'], (object) ['0' => '10']] as $invalid) {
            $this->retainInPolicy($fixture, $invalid);
            $this->denied(fn () => (new OpeningPreparation)->prepare(OpeningBundle::load($fixture['path'])));
        }
        $legacy = MigrationFixture::input();
        $this->retainInPolicy($legacy, ['10']);
        $this->denied(fn () => OpeningBundle::load($legacy['path']));
    }

    private function retainInPolicy(array $fixture, mixed $ids): void
    {
        $input = $fixture['input'];
        $path = $input['references']['policy']['path'];
        $policy = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $policy['retained_source_account_ids'] = $ids;
        ProofFactory::write($path, json_encode($policy, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $input['references']['policy']['sha256'] = hash_file('sha256', $path);
        MigrationFixture::writeInput($fixture['path'], $input);
    }

    public function test_preparation_reuses_verified_original_customer_archive_rows(): void
    {
        $cutoff = '2022-01-01 00:00:00';
        $tables = MigrationFixture::olderService();
        $original = MigrationFixture::input($tables, activityCutoff: $cutoff);
        $refreshed = MigrationFixture::input($tables, '2026-01-02T00:00:00Z', activityCutoff: $cutoff);
        $archive = [];
        foreach (['accounts' => '10', 'users' => '11'] as $table => $id) {
            $mapping = DB::table('billmanager_mappings')->where([
                'source_host' => $original['context']->sourceHost, 'source_table' => $table, 'source_id' => $id,
            ])->sole();
            self::assertSame($original['context']->importId, $mapping->import_id);
            self::assertNotSame($refreshed['context']->importId, $mapping->import_id);
            $record = DB::table('billmanager_records')->where([
                'import_id' => $mapping->import_id, 'source_table' => $table, 'source_id' => $id,
            ])->sole();
            $archive[] = ['mapping' => (array) $mapping, 'record' => (array) $record];
        }

        DB::enableQueryLog();
        try {
            $report = (new OpeningPreparation)->prepare(OpeningBundle::load($refreshed['path']));
            $repeatedArchiveReads = array_filter(DB::getQueryLog(), static function (array $entry): bool {
                $sql = str_replace(['`', '"'], '', $entry['query']);

                return str_starts_with($sql, 'select * from billmanager_records where')
                    && (in_array('accounts', $entry['bindings'], true) || in_array('users', $entry['bindings'], true));
            });
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        self::assertSame(hash('sha256', CanonicalPolicy::bytes($archive)), $report['accounts'][0]['archive_fingerprint']);
        self::assertSame([], array_values($repeatedArchiveReads), 'Preparation reread the customer archives already verified in the preview.');
    }

    public function test_preparation_batches_locked_receipt_exclusions_by_owner(): void
    {
        $tables = ['accounts' => [], 'users' => [], 'subaccounts' => []];
        foreach (range(1, 3) as $number) {
            $account = (string) (10 + $number);
            $tables['accounts'][] = ['id' => $account];
            $tables['users'][] = [
                'id' => (string) (20 + $number), 'account' => $account, 'enabled' => 'on', 'level' => '16',
                'email' => "opening-$number@example.invalid", 'last_login' => '2025-01-01 00:00:00',
            ];
            $tables['subaccounts'][] = [
                'id' => (string) (30 + $number), 'account' => $account, 'currency' => '1', 'balance' => '12.3450',
                'creditlimit' => '0.0000', 'allowpostpaid' => 'off', 'active' => 'on',
            ];
        }
        $fixture = MigrationFixture::input($tables);
        [$first, $second, $empty] = array_column($fixture['input']['scope'], 'owner_id');
        $deposit = static function (int $owner, string $currency = 'USD', string $origin = 'native', bool $processed = true): int {
            $invoice = DB::table('invoices')->insertGetId(['user_id' => $owner, 'currency_code' => $currency, 'status' => 'paid']);
            DB::table('invoice_paid_processings')->insert([
                'invoice_id' => $invoice, 'origin' => $origin, 'processed_at' => $processed ? now() : null,
            ]);

            return $invoice;
        };
        $product = $this->createProduct(['server_id' => null, 'stock' => null]);
        $downgrade = static function (int $owner) use ($product): int {
            $plan = ['product_id' => $product->product->id, 'plan_id' => $product->plan->id];
            $service = Service::factory()->createQuietly([...$plan, 'user_id' => $owner, 'status' => 'active']);
            $upgrade = DB::table('service_upgrades')->insertGetId([...$plan, 'service_id' => $service->id, 'status' => 'completed']);

            return DB::table('account_downgrade_receipts')->insertGetId([
                'service_upgrade_id' => $upgrade, 'user_id' => $owner, 'currency_code' => 'USD',
                'principal' => '1.0000', 'proof' => '{}', 'provider_state' => 'unneeded',
            ]);
        };
        $firstDeposit = $deposit($first);
        $secondDeposit = $deposit($second);
        $deposit($first, 'EUR');
        $deposit($first, origin: 'legacy');
        $deposit($second, processed: false);
        $laterDeposit = $deposit($first);
        $secondDowngrade = $downgrade($second);
        $firstDowngrade = $downgrade($first);
        $laterDowngrade = $downgrade($second);
        $bundle = OpeningBundle::load($fixture['path']);
        DB::enableQueryLog();
        try {
            $report = DB::transaction(fn () => (new OpeningPreparation)->prepare($bundle));
            $receiptQueries = array_filter(array_column(DB::getQueryLog(), 'query'), static fn ($sql) => preg_match(
                '/^select .* from [`"](?:invoice_paid_processings|account_downgrade_receipts)[`"]/i', $sql
            ));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        self::assertSame([
            $first => ['deposit' => [$firstDeposit, $laterDeposit], 'downgrade' => [$firstDowngrade]],
            $second => ['deposit' => [$secondDeposit], 'downgrade' => [$secondDowngrade, $laterDowngrade]],
            $empty => ['deposit' => [], 'downgrade' => []],
        ], array_column($report['accounts'], 'receipt_exclusions', 'owner_id'));
        self::assertCount(2, $receiptQueries, 'One query per receipt type covers all owners in the currency.');
        foreach ($receiptQueries as $query) {
            self::assertStringEndsWith('for update', strtolower($query));
        }
    }

    public function test_activity_eligibility_keeps_a_disabled_source_owner_held(): void
    {
        $p = MigrationFixture::input(MigrationFixture::olderService('off'), activityCutoff: '2022-01-01 00:00:00');
        $before = (new OpeningTargetState)->capture();
        $report = (new OpeningPreparation)->prepare(OpeningBundle::load($p['path']));
        self::assertSame(['candidate' => 0, 'blocked' => 1, 'excluded' => 0], $report['counts']);
        self::assertSame(['source_owner_disabled'], $report['accounts'][0]['blocked_reasons']);
        self::assertSame($before, (new OpeningTargetState)->capture());
    }

    public function test_activity_preparation_rejects_cutoff_and_population_drift(): void
    {
        $p = MigrationFixture::input(MigrationFixture::olderService(), activityCutoff: '2022-01-01 00:00:00');
        $before = (new OpeningTargetState)->capture();
        $input = [...$p['input'], 'activation_cutoff' => '2023-01-01 00:00:00'];
        MigrationFixture::writeInput($p['path'], $input);
        $this->denied(fn () => OpeningBundle::load($p['path']));

        $input = $p['input'];
        $path = $input['references']['population_review']['path'];
        $population = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        foreach ([[], ['11', '11'], (object) ['11']] as $invalidMembers) {
            $population['eligible_source_user_ids'] = $invalidMembers;
            ProofFactory::write($path, json_encode($population, JSON_THROW_ON_ERROR));
            $input['references']['population_review']['sha256'] = hash_file('sha256', $path);
            MigrationFixture::writeInput($p['path'], $input);
            $this->denied(fn () => (new OpeningPreparation)->prepare(OpeningBundle::load($p['path'])));
        }
        self::assertSame($before, (new OpeningTargetState)->capture());
    }

    public function test_preparation_refuses_changed_holds_before_returning_a_report(): void
    {
        $p = MigrationFixture::input();
        $hold = DB::table('billmanager_holds')->orderBy('id')->first();
        $connection = DB::connection();
        $original = $connection->getEventDispatcher();
        $connection->setEventDispatcher(new Dispatcher);
        $changed = false;
        $connection->listen(static function (QueryExecuted $query) use (&$changed, $hold): void {
            if (!$changed && preg_match('/^select \* from [`"]billmanager_holds[`"] order by [`"]id[`"] asc$/i', $query->sql)) {
                $changed = true;
                DB::table('billmanager_holds')->where('id', $hold->id)->update(['reason' => 'Synthetic hold change']);
            }
        });
        try {
            (new OpeningPreparation)->prepare(OpeningBundle::load($p['path']));
            self::fail('A preparation report used a hold set that changed during the read.');
        } catch (RuntimeException $error) {
            self::assertSame('Migration holds changed during opening preparation.', $error->getMessage());
            self::assertTrue($changed);
        } finally {
            $connection->setEventDispatcher($original);
        }
    }

    public function test_only_locked_financial_archive_payloads_are_reused(): void
    {
        $fixture = MigrationFixture::input(MigrationFixture::olderService(), activityCutoff: '2022-01-01 00:00:00');
        $bundle = OpeningBundle::load($fixture['path']);
        $expected = (new OpeningPreparation)->prepare($bundle);
        $differentOwner = User::factory()->create();
        $state = new OpeningTargetState;
        $state->lockArchives();
        $preparation = $state->preparation();
        $connection = DB::connection();
        $archiveReads = static function () use ($connection): int {
            return count(array_filter($connection->getQueryLog(), static fn ($query) => preg_match(
                '/^select [`"]source_id[`"], [`"]source_account_id[`"], [`"]payload[`"] from [`"]billmanager_records[`"]/i',
                $query['query']
            )));
        };
        $financialReads = static function () use ($connection): int {
            return count(array_filter($connection->getQueryLog(), static fn ($query) => preg_match(
                '/^select .* from [`"]billmanager_financial_records[`"]/i',
                $query['query']
            )));
        };
        $connection->enableQueryLog();
        try {
            self::assertSame($expected, $preparation->prepare($bundle));
            self::assertGreaterThan(0, $archiveReads());
            self::assertGreaterThan(0, $financialReads());
            $connection->flushQueryLog();
            self::assertSame($expected, $preparation->prepare($bundle));
            self::assertSame(0, $archiveReads(), 'Verified encrypted financial archives were read again under the same lock.');
            self::assertSame(0, $financialReads(), 'Verified financial records were read again under the same lock.');

            $accountId = $fixture['context']->mappedId('accounts', '10');
            self::assertNotNull($accountId);
            $other = DB::build([...$connection->getConfig(), 'name' => 'financial-owner-fixture']);
            try {
                self::assertNotSame($connection->getPdo(), $other->getPdo());
                self::assertSame($connection, DB::connection());
                $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $connection->beginTransaction();
                try {
                    $account = $connection->table('billmanager_accounts')->where('id', $accountId);
                    self::assertSame($fixture['owner_id'], (int) $account->value('owner_user_id'));
                    $external = $other->table('billmanager_accounts')->where('id', $accountId);
                    self::assertSame(1, $external->update(['owner_user_id' => $differentOwner->id]));
                    self::assertSame($fixture['owner_id'], (int) $account->value('owner_user_id'));
                    try {
                        $preparation->prepare($bundle);
                        self::fail('A reused archive check hid a changed financial owner in a transaction with an older snapshot.');
                    } catch (RuntimeException $error) {
                        self::assertSame('Financial record mismatch: owner', $error->getMessage());
                    }
                } finally {
                    $connection->rollBack();
                    $other->table('billmanager_accounts')->where('id', $accountId)->update(['owner_user_id' => $fixture['owner_id']]);
                }
            } finally {
                DB::purge('financial-owner-fixture');
            }
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
            $state->releaseArchives();
        }
        try {
            $preparation->prepare($bundle);
            self::fail('A released archive lock authorized reuse.');
        } catch (RuntimeException $error) {
            self::assertSame('Opening archive lock session changed.', $error->getMessage());
        }
        self::assertSame($expected, $state->preparation()->prepare($bundle));
    }

    public function test_all_target_rows_and_only_receipted_deltas_are_verified(): void
    {
        self::assertTrue(class_exists(OpeningTargetState::class), 'Exact target state comparison is missing.');
        $p = MigrationFixture::input();
        $state = new OpeningTargetState;
        $before = $state->capture();
        $state->assertExpected($before, []);
        DB::table('users')->where('id', $p['owner_id'])->update(['email' => 'changed@example.invalid']);
        $changed = $state->capture();
        $this->denied(fn () => $state->assertExpected($before, []));
        self::assertSame($changed, $state->capture());
        self::assertArrayHasKey('user_sessions', $before['tables']);
        self::assertArrayHasKey('billmanager_holds', $before['tables']);
    }

    public function test_identity_hold_archive_import_and_population_drift_deny_without_repairs(): void
    {
        self::assertTrue(class_exists(OpeningPreparation::class), 'Read-only opening preparation is missing.');
        $p = MigrationFixture::input();
        $populationBytes = file_get_contents($p['dir'] . '/population.json');
        $population = json_decode($populationBytes, true);
        $population['eligible_account_ids'][] = '99';
        ProofFactory::write($p['dir'] . '/population.json', json_encode($population));
        $input = $p['input'];
        $input['references']['population_review']['sha256'] = hash_file('sha256', $p['dir'] . '/population.json');
        MigrationFixture::writeInput($p['path'], $input);
        $before = (new OpeningTargetState)->capture();
        $this->denied(fn () => (new OpeningPreparation)->prepare(OpeningBundle::load($p['path'])));
        self::assertSame($before, (new OpeningTargetState)->capture());
        ProofFactory::write($p['dir'] . '/population.json', $populationBytes);
        MigrationFixture::writeInput($p['path'], $p['input']);
        foreach ([['users', 'email', 'other@example.invalid'], ['billmanager_holds', 'released_at', '2026-01-01 00:00:00'], ['billmanager_records', 'payload_sha256', str_repeat('f', 64)]] as [$table, $field, $value]) {
            $row = (array) DB::table($table)->first();
            DB::table($table)->where('id', $row['id'])->update([$field => $value]);
            $bad = (new OpeningTargetState)->capture();
            $this->denied(fn () => (new OpeningPreparation)->prepare(OpeningBundle::load($p['path'])));
            self::assertSame($bad, (new OpeningTargetState)->capture());
            DB::table($table)->where('id', $row['id'])->update([$field => $row[$field]]);
        }
    }

    public function test_backup_cannot_accept_planning_input_or_unverified_restore(): void
    {
        self::assertTrue(class_exists(OpeningBackupVerifier::class), 'Backup acceptance verifier is missing.');
        $p = MigrationFixture::input();
        $before = (new OpeningTargetState)->capture();
        $this->denied(fn () => (new OpeningBackupVerifier)->assertReady(OpeningBundle::load($p['path'])));
        self::assertSame($before, (new OpeningTargetState)->capture());
    }

    public function test_prepare_command_requires_isolated_console_and_never_overwrites_report(): void
    {
        self::assertArrayHasKey('billmanager:openings:prepare', Artisan::all());
        $p = MigrationFixture::input();
        ProofFactory::write($p['dir'] . '/report.json', 'preserved evidence');
        $before = (new OpeningTargetState)->capture();
        $this->artisan('billmanager:openings:prepare', ['bundle' => $p['path'], '--report' => $p['dir'] . '/report.json'])->assertFailed();
        self::assertSame('preserved evidence', file_get_contents($p['dir'] . '/report.json'));
        self::assertSame($before, (new OpeningTargetState)->capture());
    }

    public function test_genuine_isolated_console_writes_only_a_private_preparation_report(): void
    {
        $p = MigrationFixture::input();
        $before = (new OpeningTargetState)->capture();
        $pipes = [];
        $child = proc_open([PHP_BINARY, 'artisan', 'billmanager:openings:prepare', $p['path'], '--report=' . $p['dir'] . '/new-report.json'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($child), $stderr . $stdout);
        $public = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['status' => 'prepared', 'application_authorized' => false, 'counts' => ['candidate' => 1, 'blocked' => 0, 'excluded' => 0]], $public);
        self::assertSame('', $stderr);
        self::assertSame(0600, fileperms($p['dir'] . '/new-report.json') & 0777);
        self::assertSame($before, (new OpeningTargetState)->capture());
    }

    public function test_provisional_postpaid_inactive_and_old_owner_are_blocked_without_financial_writes(): void
    {
        foreach ([['allowpostpaid' => 'on'], ['active' => 'off']] as $flags) {
            $p = MigrationFixture::input(['subaccounts' => [['id' => '31', 'account' => '10', 'currency' => '1', 'balance' => '12.3450', 'creditlimit' => '0.0000', 'allowpostpaid' => 'off', 'active' => 'on', ...$flags]]]);
            $before = (new OpeningTargetState)->capture();
            $report = (new OpeningPreparation)->prepare(OpeningBundle::load($p['path']));
            self::assertSame(0, $report['counts']['candidate']);
            self::assertSame(1, $report['counts']['blocked']);
            self::assertSame($before, (new OpeningTargetState)->capture());
            $this->truncateDatabaseTables();
        }
        $p = MigrationFixture::input(['payments' => [['id' => '41', 'subaccount' => '31', 'status' => '3', 'subaccountamount' => '5.0000', 'usedamount' => '1.0000']]]);
        $before = (new OpeningTargetState)->capture();
        $report = (new OpeningPreparation)->prepare(OpeningBundle::load($p['path']));
        self::assertSame(0, $report['counts']['candidate']);
        self::assertContains('provisional_funds', $report['accounts'][0]['blocked_reasons']);
        self::assertSame($before, (new OpeningTargetState)->capture());
        $this->truncateDatabaseTables();
        $p = MigrationFixture::input(['users' => [['id' => '11', 'account' => '10', 'enabled' => 'on', 'level' => '16', 'email' => 'old@example.invalid', 'realname' => 'Old Owner', 'last_login' => '2024-02-01 00:00:00'],
            ['id' => '12', 'account' => '10', 'enabled' => 'on', 'level' => '16', 'email' => 'reader@example.invalid', 'realname' => 'Recent Reader', 'last_login' => '2025-01-01 00:00:00']]], '2026-06-01T00:00:00Z', '2024-06-01 00:00:00');
        $before = (new OpeningTargetState)->capture();
        $report = (new OpeningPreparation)->prepare(OpeningBundle::load($p['path']));
        self::assertSame(0, $report['counts']['candidate']);
        self::assertContains('owner_outside_activation_window', $report['accounts'][0]['blocked_reasons']);
        self::assertSame($before, (new OpeningTargetState)->capture());
    }

    public function test_changed_bundle_bytes_invalidate_an_already_loaded_manifest(): void
    {
        self::assertTrue(method_exists(OpeningBundle::class, 'assertCurrent'), 'Loaded opening bundle identity checks are missing.');
        $p = MigrationFixture::input();
        $bundle = OpeningBundle::load($p['path']);
        ProofFactory::write($p['path'], file_get_contents($p['path']) . ' ');
        $before = (new OpeningTargetState)->capture();
        $this->denied(fn () => $bundle->assertCurrent());
        self::assertSame($before, (new OpeningTargetState)->capture());
    }

    public function test_report_directory_must_be_owned_by_operator(): void
    {
        $p = MigrationFixture::input();
        $foreign = $p['dir'] . '/foreign';
        mkdir($foreign, 0700);
        chown($foreign, 65534);
        try {
            $pipes = [];
            $child = proc_open([PHP_BINARY, 'artisan', 'billmanager:openings:prepare', $p['path'], '--report=' . $foreign . '/report.json'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(1, proc_close($child), 'Preparation exported private evidence to a foreign-owned directory.');
            self::assertFileDoesNotExist($foreign . '/report.json');
        } finally {
            chown($foreign, 0);
        }
    }
}
