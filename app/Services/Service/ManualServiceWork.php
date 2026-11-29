<?php

namespace App\Services\Service;

use App\Helpers\ExtensionHelper;
use App\Helpers\NotificationHelper;
use App\Models\ExtensionOperation;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Service;
use App\Services\BillmanagerMigration\MigrationHold;
use App\Services\Gateways\InvoicePaymentDependencies;
use App\Services\Gateways\PaymentWriteGuard;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ManualServiceWork
{
    public const SCHEDULED = 'manual-service';

    public static function applies(Service $service): bool
    {
        return $service->product?->server?->extension === 'Manual';
    }

    /** Called by the scheduler with the service and its pending invoices locked. */
    public static function request(Service $service, string $action): bool
    {
        if (!self::ready($service) || !self::eligible($service, $action) || PaidServiceLifecycle::pending($service)) {
            return false;
        }

        $payload = self::terms($service, $action);
        $work = ExtensionOperation::firstOrCreate([
            'identity' => hash('sha256', self::SCHEDULED . ':' . $service->id . ':' . json_encode($payload, JSON_THROW_ON_ERROR)),
        ], [
            'kind' => self::SCHEDULED, 'status' => 'pending', 'service_id' => $service->id,
            'extension_id' => $service->product->server_id, 'user_id' => $service->user_id, 'payload' => $payload,
        ]);

        return $work->wasRecentlyCreated;
    }

    public static function requestCancellation(Service $service): void
    {
        DB::transaction(function () use ($service): void {
            $current = Service::whereKey($service->id)->lockForUpdate()->firstOrFail();
            self::request($current, 'terminate');
        });
    }

    public static function options(Service $service): array
    {
        if (!self::canOperate() || !self::ready($service)) {
            return [];
        }

        $work = ExtensionOperation::where('service_id', $service->id)
            ->where('extension_id', $service->product->server_id)->where('user_id', $service->user_id)
            ->where('status', 'pending')->whereIn('kind', [PaidServiceLifecycle::KIND, self::SCHEDULED])
            ->orderBy('id')->get();
        if ($work->contains('kind', PaidServiceLifecycle::KIND)) {
            $work = $work->where('kind', PaidServiceLifecycle::KIND);
        }

        return $work->mapWithKeys(function (ExtensionOperation $entry) use ($service): array {
            if ($entry->kind === PaidServiceLifecycle::KIND) {
                $label = match ($service->status) {
                    Service::STATUS_PENDING => 'Activate paid order',
                    Service::STATUS_SUSPENDED => 'Reactivate paid service',
                    default => 'Renew paid service',
                };

                return [$entry->id => $label];
            }

            $action = $entry->payload['action'] ?? '';
            if (!self::eligible($service, $action) || $entry->payload !== self::terms($service, $action)) {
                return [];
            }

            return [$entry->id => match ($action) {
                'renew' => 'Renew free service',
                'suspend' => 'Suspend expired service',
                'terminate' => 'Close service',
            }];
        })->all();
    }

    public static function complete(Service $service, int $taskId): bool
    {
        abort_unless(self::canOperate(), 403);

        return DB::transaction(function () use ($service, $taskId): bool {
            $work = ExtensionOperation::whereKey($taskId)->where('service_id', $service->id)->firstOrFail();
            if ($work->kind === PaidServiceLifecycle::KIND) {
                // The paid claim locks invoice, service and item in the same order as settlement.
                $item = InvoiceItem::findOrFail($work->invoice_item_id);
                if (!PaidServiceLifecycle::complete($service, $item, $taskId)) {
                    return false;
                }
                ExtensionHelper::validateRenewalInvoice($item->invoice);
            } else {
                self::lockInvoices($service);
            }

            $service = Service::whereKey($service->id)->lockForUpdate()->firstOrFail();
            MigrationHold::assertAllowed($service, 'complete manual service task');
            $work = ExtensionOperation::whereKey($taskId)->lockForUpdate()->firstOrFail();
            if (!self::ready($service) || (int) $work->service_id !== $service->id
                || (int) $work->extension_id !== (int) $service->product->server_id || (int) $work->user_id !== $service->user_id) {
                throw new RuntimeException('The manual task no longer matches the service');
            }

            if ($work->kind === PaidServiceLifecycle::KIND) {
                if (!in_array($service->status, [Service::STATUS_PENDING, Service::STATUS_ACTIVE, Service::STATUS_SUSPENDED], true)) {
                    throw new RuntimeException('This service cannot be activated or renewed');
                }
                $newService = $service->status === Service::STATUS_PENDING;
                self::renew($service);
                ExtensionOperation::where('service_id', $service->id)->where('kind', self::SCHEDULED)
                    ->where('status', 'pending')->update(['status' => 'superseded']);
                if ($service->cancellation?->type === 'immediate') {
                    self::request($service, 'terminate');
                }
                if ($newService) {
                    DB::afterCommit(fn () => NotificationHelper::serverCreatedNotification($service->user, $service));
                }

                return true;
            }

            if ($work->status === 'complete') {
                return false;
            }
            $action = $work->payload['action'] ?? '';
            if ($work->kind !== self::SCHEDULED || $work->status !== 'pending' || !self::eligible($service, $action)
                || $work->payload !== self::terms($service, $action) || PaidServiceLifecycle::pending($service)) {
                throw new RuntimeException('Review the current service and its payment before completing this task');
            }

            match ($action) {
                'renew' => self::renew($service),
                'suspend' => $service->update(['status' => Service::STATUS_SUSPENDED]),
                'terminate' => self::close($service),
            };
            $work->update(['status' => 'complete']);
            if ($action === 'suspend') {
                DB::afterCommit(fn () => NotificationHelper::serverSuspendedNotification($service->user, $service));
            } elseif ($action === 'terminate') {
                DB::afterCommit(fn () => NotificationHelper::serverTerminatedNotification($service->user, $service));
            }

            return true;
        });
    }

    private static function ready(Service $service): bool
    {
        return self::applies($service) && $service->product->server->enabled && !MigrationHold::isHeld($service, DB::transactionLevel() > 0);
    }

    private static function canOperate(): bool
    {
        return auth()->user()?->fresh()?->hasPermission('admin.services.update') === true;
    }

    private static function eligible(Service $service, string $action): bool
    {
        $expiry = $service->expires_at;
        $cancellation = $service->cancellation;
        $active = $service->status === Service::STATUS_ACTIVE;
        $suspended = $service->status === Service::STATUS_SUSPENDED;

        return match ($action) {
            'renew' => $active && $service->price <= 0 && !$cancellation && $expiry
                && $expiry < now()->addDays((int) config('settings.cronjob_invoice', 7)),
            'suspend' => $active && $service->price > 0 && $expiry
                && $expiry < now()->subDays((int) config('settings.cronjob_order_suspend', 2))
                && $cancellation?->type !== 'immediate',
            'terminate' => (($active || $suspended) && $cancellation?->type === 'immediate')
                || ($suspended && $expiry && $expiry < now()->subDays((int) config('settings.cronjob_order_terminate', 14))),
            default => false,
        };
    }

    private static function terms(Service $service, string $action): array
    {
        return ['action' => $action, 'status' => $service->status, 'expires_at' => $service->getRawOriginal('expires_at'),
            'user_id' => $service->user_id, 'product_id' => $service->product_id, 'plan_id' => $service->plan_id,
            'cancellation_id' => $service->cancellation?->id];
    }

    private static function lockInvoices(Service $service): void
    {
        foreach ((new InvoicePaymentDependencies)->lockService($service->id) as $invoice) {
            if ($invoice->status === Invoice::STATUS_PENDING && (new PaymentWriteGuard)->isFrozen($invoice)) {
                throw new RuntimeException('A related payment requires reconciliation');
            }
        }
    }

    private static function renew(Service $service): void
    {
        $service->update(['expires_at' => $service->calculateNextDueDate(), 'status' => Service::STATUS_ACTIVE]);
    }

    private static function close(Service $service): void
    {
        $service->update(['status' => Service::STATUS_CANCELLED]);
        $service->invoices()->where('status', Invoice::STATUS_PENDING)->get()
            ->each->update(['status' => Invoice::STATUS_CANCELLED]);
        if ($service->product->stock !== null) {
            $service->product->increment('stock', $service->quantity);
        }
        ExtensionOperation::where('service_id', $service->id)->where('kind', self::SCHEDULED)
            ->where('status', 'pending')->update(['status' => 'superseded']);
    }
}
