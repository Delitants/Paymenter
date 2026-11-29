<?php

namespace App\Console\Commands;

use App\Services\BillmanagerMigration\BalancePreview;
use App\Services\BillmanagerMigration\ImportContext;
use App\Services\BillmanagerMigration\Snapshot;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PreviewBillmanagerBalances extends Command
{
    protected $signature = 'billmanager:balances:preview {snapshot} {--source=} {--login-cutoff=} {--activity-cutoff=} {--activation-cutoff=} {--credit-limit-policy=} {--report=}';

    protected $description = 'Preview held BILLmanager balances without creating spendable credits';

    public function handle(): int
    {
        try {
            $activityScope = $this->input->hasParameterOption('--activity-cutoff');
            $loginScope = $this->input->hasParameterOption('--login-cutoff');
            $scopeCutoff = $this->option($activityScope ? 'activity-cutoff' : 'login-cutoff');
            if (!$this->option('source') || !$scopeCutoff || $activityScope === $loginScope) {
                throw new RuntimeException('An expected source identity and exactly one cutoff are required');
            }
            if ($this->option('credit-limit-policy') === null && $this->input->hasParameterOption('--credit-limit-policy')) {
                throw new RuntimeException('An explicit credit limit policy requires a value');
            }
            $cutoff = $this->option('activation-cutoff') ?: $scopeCutoff;
            foreach ([$scopeCutoff, $cutoff] as $date) {
                $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date);
                if (!$parsed || $parsed->format('Y-m-d H:i:s') !== $date) {
                    throw new RuntimeException('Cutoffs must be valid source-local dates in Y-m-d H:i:s format');
                }
            }
            if ($cutoff < $scopeCutoff) {
                throw new RuntimeException('Activation cutoff cannot expand the snapshot cohort');
            }
            $snapshot = Snapshot::load($this->argument('snapshot'), $this->option('source'), $scopeCutoff, $activityScope);
            $plan = DB::transaction(function () use ($snapshot, $cutoff) {
                $row = DB::table('billmanager_imports')->where(['source_host' => $snapshot->sourceHost(), 'snapshot_sha256' => $snapshot->checksum()])->sole();

                return (new BalancePreview)->prepare($snapshot, new ImportContext($row->id, $snapshot->sourceHost()), $cutoff, $this->option('credit-limit-policy'));
            });
            if ($path = $this->option('report')) {
                if (str_contains($path, '://') || !stream_is_local($path) || !is_dir(dirname($path))) {
                    throw new RuntimeException('Report destination must be an ordinary local file');
                }
                $json = json_encode($plan, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
                $mask = umask(0077);
                try {
                    $file = @fopen($path, 'x');
                } finally {
                    umask($mask);
                }
                if ($file === false) {
                    throw new RuntimeException('Report must be a new file in an existing private directory');
                }
                try {
                    if (fwrite($file, $json) !== strlen($json) || !fflush($file)) {
                        throw new RuntimeException('Cannot write complete balance report');
                    }
                } finally {
                    fclose($file);
                }
            }
            $this->line(json_encode(['status' => $plan['status'], 'application_authorized' => false, 'counts' => $plan['counts']], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Balance preview failed. Verify the snapshot, held customer mappings and a new local report destination.');

            return self::FAILURE;
        }
    }
}
