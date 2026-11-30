<?php

namespace App\Jobs\Server;

use App\Helpers\ExtensionHelper;
use App\Helpers\NotificationHelper;
use App\Models\Service;
use App\Services\BillmanagerMigration\MigrationHold;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class CreateJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 120;

    public $tries = 1;

    /**
     * Create a new job instance.
     */
    public function __construct(public Service $service, public $sendNotification = true)
    {
        if ($service->product?->server?->extension === 'Proxmox') {
            // Image import and Proxmox task polling can exceed the default job limit.
            $this->timeout = 480;
        }
    }

    public static function dispatchAfterCommit(Service $service): void
    {
        DB::afterCommit(static function () use ($service): void {
            try {
                Bus::dispatch(new self($service));
            } catch (Throwable $exception) {
                // Keep enough context to reconcile this service after the order commits.
                $connection = config('queue.default');
                $action = config("queue.connections.{$connection}.driver") === 'sync'
                    ? 'Synchronous provisioning' : 'Provisioning dispatch';
                report(new RuntimeException($action . ' failed for service ' . $service->getKey(), previous: $exception));
            }
        });
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        MigrationHold::assertAllowed($this->service, 'CreateJob');
        $data = [];
        // $data is the data that will be used to send the email, data is coming from the extension itself
        try {
            $data = ExtensionHelper::createServer($this->service);
        } catch (Exception $e) {
            if ($e->getMessage() !== 'No server assigned to this product') {
                throw $e;
            }
        }

        if ($this->sendNotification) {
            NotificationHelper::serverCreatedNotification($this->service->user, $this->service, is_array($data) ? $data : []);
        }
    }
}
