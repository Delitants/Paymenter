<?php

namespace Tests\Feature\BillmanagerMigration;

use App\Admin\Resources\ServiceResource;
use App\Helpers\ExtensionHelper;
use App\Jobs\Server\PaidInvoiceJob;
use App\Jobs\Server\SuspendJob;
use App\Jobs\Server\TerminateJob;
use App\Models\BillmanagerRecord;
use App\Models\ExtensionOperation;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Role;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceCancellation;
use App\Models\User;
use App\Services\Billing\InvoicePricing;
use App\Services\BillmanagerMigration\ImportContext;
use App\Services\BillmanagerMigration\MigrationHeldException;
use App\Services\Service\ManualServiceWork;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ManualServiceWorkTest extends TestCase
{
    use RefreshDatabase;

    private function service(string $status, mixed $expiry = null, string $price = '10.00'): Service
    {
        $server = Server::create(['name' => 'Manual services', 'extension' => 'Manual', 'type' => 'server', 'enabled' => true]);
        $fixture = $this->createProduct(['server_id' => $server->id, 'stock' => 1]);
        Http::preventStrayRequests();

        return Service::factory()->create([
            'product_id' => $fixture->product->id, 'plan_id' => $fixture->plan->id,
            'user_id' => User::factory()->create()->id, 'status' => $status,
            'expires_at' => $expiry, 'quantity' => 1, 'price' => $price, 'currency_code' => 'USD',
        ]);
    }

    private function item(Service $service): InvoiceItem
    {
        $invoice = Invoice::factory()->create(['user_id' => $service->user_id, 'currency_code' => 'USD', 'status' => Invoice::STATUS_PENDING]);

        return InvoiceItem::factory()->create([
            'invoice_id' => $invoice->id, 'reference_type' => Service::class, 'reference_id' => $service->id,
            'quantity' => 1, 'price' => '10.00',
        ]);
    }

    private function operator(): User
    {
        $role = Role::create(['name' => 'Service operator', 'permissions' => ['admin.services.viewAny', 'admin.services.view', 'admin.services.update']]);

        return User::factory()->create(['role_id' => $role->id]);
    }

    public function test_paid_order_remains_pending_until_the_authorized_operator_confirms_provisioning(): void
    {
        $this->travelTo(now()->startOfDay());
        $service = $this->service(Service::STATUS_PENDING);
        $item = $this->item($service);
        $invoice = $item->invoice;
        ExtensionHelper::addPayment($invoice, null, (new InvoicePricing)->summary($invoice)->payable, transactionId: 'manual-order-fixture');
        $job = new PaidInvoiceJob($item->id);
        $job->handle();
        $job->handle();

        $work = ExtensionOperation::where('invoice_item_id', $item->id)->sole();
        $this->assertSame('pending', $work->status);
        $this->assertSame(Service::STATUS_PENDING, $service->fresh()->status);
        $this->assertNull($service->fresh()->expires_at);
        $this->assertSame(Invoice::STATUS_PAID, $invoice->fresh()->status);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $operator = $this->operator();
        $this->withoutVite();
        $this->actingAs($operator)->withSession($this->loginUser($operator));
        $url = ServiceResource::getUrl('edit', ['record' => $service]);
        $view = $this->get($url)->assertOk()->assertSee('Complete manual task');
        preg_match_all('/wire:snapshot="([^"]+)"/', $view->getContent(), $matches);
        $snapshots = collect($matches[1])->map(fn ($entry) => html_entity_decode($entry, ENT_QUOTES | ENT_HTML5));
        $names = $snapshots->map(fn ($entry) => json_decode($entry, true, flags: JSON_THROW_ON_ERROR)['memo']['name']);
        $key = $names->search(fn ($name) => str_ends_with(strtolower(str_replace(['-', '_'], '', $name)), 'editservice'));
        $this->assertNotFalse($key, 'Rendered Livewire components: '.$names->implode(', '));
        $snapshot = $snapshots[$key];
        $endpoint = route('paymenter.livewire.update');
        $headers = ['X-Livewire' => 'true', 'Referer' => $url];
        $mounted = $this->postJson($endpoint, ['components' => [[
            'snapshot' => $snapshot, 'updates' => (object) [],
            'calls' => [['path' => '', 'method' => 'mountAction', 'params' => ['completeManualWork']]],
        ]]], $headers)->assertOk()->json('components.0.snapshot');
        $this->assertNotNull($mounted);
        $this->postJson($endpoint, ['components' => [[
            'snapshot' => $mounted, 'updates' => ['mountedActions.0.data.task_id' => $work->id],
            'calls' => [['path' => '', 'method' => 'callMountedAction', 'params' => []]],
        ]]], $headers)->assertOk();
        $this->assertSame('complete', $work->fresh()->status);
        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
        $this->assertEquals(now()->addMonth(), $service->fresh()->expires_at);
        $job->handle();
        $this->assertFalse(ManualServiceWork::complete($service->fresh(), $work->id));
        $this->assertEquals(now()->addMonth(), $service->fresh()->expires_at);
        Http::assertNothingSent();
    }

    public function test_operator_confirms_reactivation_and_regular_paid_renewal_using_the_existing_term_rules(): void
    {
        $this->travelTo(now()->startOfDay());
        $this->actingAs($this->operator());
        foreach ([Service::STATUS_ACTIVE, Service::STATUS_SUSPENDED] as $status) {
            $service = $this->service($status, now()->addDays(2));
            $item = $this->item($service);
            DB::table('invoices')->where('id', $item->invoice_id)->update(['status' => Invoice::STATUS_PAID]);
            (new PaidInvoiceJob($item->id))->handle();
            $work = ExtensionOperation::where('invoice_item_id', $item->id)->sole();
            $this->assertSame($status, $service->fresh()->status);
            $this->assertEquals(now()->addDays(2), $service->fresh()->expires_at);

            $this->assertTrue(ManualServiceWork::complete($service, $work->id));
            $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
            $anchor = $status === Service::STATUS_ACTIVE ? now()->addDays(2) : now();
            $this->assertEquals($anchor->addMonth(), $service->fresh()->expires_at);
        }
    }

    public function test_expiry_schedules_one_suspension_and_one_later_termination_without_automated_provider_jobs(): void
    {
        $this->freezeTime();
        config(['settings.cronjob_order_suspend' => 2, 'settings.cronjob_order_terminate' => 14]);
        Queue::fake([SuspendJob::class, TerminateJob::class]);
        Http::fake();
        $this->actingAs($this->operator());
        $service = $this->service(Service::STATUS_ACTIVE, now()->subDays(5));
        $this->artisan('app:cron-job')->assertSuccessful();
        $this->artisan('app:cron-job')->assertSuccessful();
        $work = ExtensionOperation::where('service_id', $service->id)->sole();
        $this->assertSame('suspend', $work->payload['action']);
        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
        $this->assertTrue(ManualServiceWork::complete($service, $work->id));
        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);

        $this->travel(15)->days();
        $this->artisan('app:cron-job')->assertSuccessful();
        $task = ExtensionOperation::where('service_id', $service->id)->where('status', 'pending')->sole();
        $this->assertSame('terminate', $task->payload['action']);
        $this->assertSame(Service::STATUS_SUSPENDED, $service->fresh()->status);
        $this->assertTrue(ManualServiceWork::complete($service, $task->id));
        $this->assertSame(Service::STATUS_CANCELLED, $service->fresh()->status);
        $this->assertSame(2, $service->product->fresh()->stock);
        $this->assertSame(0, $service->invoices()->where('status', Invoice::STATUS_PENDING)->count());
        Queue::assertNotPushed(SuspendJob::class);
        Queue::assertNotPushed(TerminateJob::class);
    }

    public function test_a_paid_renewal_displaces_an_expiry_task_and_a_new_hold_blocks_completion(): void
    {
        $this->freezeTime();
        Http::fake();
        $this->actingAs($this->operator());
        $service = $this->service(Service::STATUS_ACTIVE, now()->subDays(5));
        $this->artisan('app:cron-job')->assertSuccessful();
        $expiry = ExtensionOperation::where('service_id', $service->id)->sole();
        $item = $service->invoices()->where('status', Invoice::STATUS_PENDING)->sole()->items()->sole();
        DB::table('invoices')->where('id', $item->invoice_id)->update(['status' => Invoice::STATUS_PAID]);
        (new PaidInvoiceJob($item->id))->handle();
        $work = ExtensionOperation::where('invoice_item_id', $item->id)->sole();

        try {
            ManualServiceWork::complete($service, $expiry->id);
            $this->fail('Expiry completed over a paid renewal');
        } catch (\RuntimeException) {
            $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
        }
        DB::table('billmanager_holds')->insert(['model_type' => Service::class, 'model_id' => $service->id, 'reason' => 'Synthetic hold']);
        $this->expectException(MigrationHeldException::class);
        ManualServiceWork::complete($service, $work->id);
    }

    public function test_a_customer_cannot_confirm_their_own_paid_service(): void
    {
        $service = $this->service(Service::STATUS_PENDING);
        $item = $this->item($service);
        DB::table('invoices')->where('id', $item->invoice_id)->update(['status' => Invoice::STATUS_PAID]);
        (new PaidInvoiceJob($item->id))->handle();
        $work = ExtensionOperation::where('invoice_item_id', $item->id)->sole();

        $this->actingAs($service->user);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        ManualServiceWork::complete($service, $work->id);
    }

    public function test_immediate_cancellation_and_free_renewal_also_create_manual_work(): void
    {
        $this->travelTo(now()->startOfDay());
        Http::fake();
        Queue::fake([SuspendJob::class, TerminateJob::class]);
        $this->actingAs($this->operator());
        $service = $this->service(Service::STATUS_ACTIVE, now()->addDays(2), '0.00');
        $this->artisan('app:cron-job')->assertSuccessful();
        $renewal = ExtensionOperation::where('service_id', $service->id)->sole();
        $this->assertSame('renew', $renewal->payload['action']);
        $this->assertTrue(ManualServiceWork::complete($service, $renewal->id));
        $this->assertEquals(now()->addDays(2)->addMonth(), $service->fresh()->expires_at);

        ServiceCancellation::create(['service_id' => $service->id, 'reason' => 'Synthetic cancellation', 'type' => 'immediate']);
        $closure = ExtensionOperation::where('service_id', $service->id)->where('status', 'pending')->sole();
        $this->assertSame('terminate', $closure->payload['action']);
        $this->assertSame(Service::STATUS_ACTIVE, $service->fresh()->status);
        $this->assertTrue(ManualServiceWork::complete($service, $closure->id));
        $this->assertSame(Service::STATUS_CANCELLED, $service->fresh()->status);
        Queue::assertNotPushed(TerminateJob::class);
    }

    private function importedTask(Service $service, string $operation): ExtensionOperation
    {
        $source = '192.0.2.1';
        $importId = DB::table('billmanager_imports')->insertGetId([
            'source_host' => $source, 'snapshot_sha256' => hash('sha256', 'manual-fixture-' . $service->id),
            'status' => 'prepared_partial',
        ]);
        $context = new ImportContext($importId, $source);
        $serviceId = 1000 + $service->id;
        $ownerId = 2000 + $service->id;
        $taskId = 3000 + $service->id;
        DB::table('billmanager_accounts')->insert(['source_account_id' => $ownerId, 'owner_user_id' => $service->user_id]);
        $context->recordMapping('items', (string) $serviceId, 'services', $service->id);
        $context->archive('service_tasks', (string) $taskId, [
            'task' => $taskId, 'service' => $serviceId, 'owner' => $ownerId, 'kind' => $operation,
            'operation' => 4000 + $service->id, 'source_status' => 5, 'target_route' => 'Manual',
            'closed' => false, 'manual' => true,
        ], $ownerId);
        $archive = BillmanagerRecord::where('import_id', $importId)->where('source_table', 'service_tasks')->sole();
        return ExtensionOperation::create([
            'identity' => hash('sha256', 'billmanager-task:' . $source . ':' . $taskId),
            'kind' => 'billmanager-task', 'status' => 'pending', 'extension_id' => $service->product->server_id,
            'service_id' => $service->id, 'user_id' => $service->user_id, 'payload' => [
                'action' => $operation, 'status' => $service->status, 'expires_at' => $service->getRawOriginal('expires_at'),
                'user_id' => $service->user_id, 'product_id' => $service->product_id, 'plan_id' => $service->plan_id,
                'cancellation_id' => null, 'archive_id' => $archive->id,
            ],
        ]);
    }

    public function test_imported_manual_close_suspend_and_resume_keep_the_source_term_and_do_not_post_payments(): void
    {
        $this->travelTo(now()->startOfDay());
        Queue::fake();
        $this->actingAs($this->operator());
        foreach (['close' => Service::STATUS_CANCELLED, 'suspend' => Service::STATUS_SUSPENDED, 'resume' => Service::STATUS_ACTIVE] as $kind => $status) {
            $expiry = $kind === 'resume' ? now()->addDays(20) : now()->subDays(5);
            $service = $this->service(Service::STATUS_PENDING, $expiry);
            $task = $this->importedTask($service, $kind);
            $this->assertArrayHasKey($task->id, ManualServiceWork::options($service));
            $this->assertTrue(ManualServiceWork::complete($service, $task->id));
            $after = $service->fresh();
            $this->assertSame($status, $after->status);
            $this->assertEquals($expiry, $after->expires_at);
            $this->assertSame(1, $after->product->stock);
            $this->assertSame('complete', $task->fresh()->status);
            $this->assertFalse(ManualServiceWork::complete($after, $task->id));
        }
        $this->assertSame(0, Invoice::count());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_imported_resume_refuses_an_expired_term_and_rechecks_ownership(): void
    {
        $this->travelTo(now()->startOfDay());
        $this->actingAs($this->operator());
        $service = $this->service(Service::STATUS_PENDING, now()->subDay());
        $task = $this->importedTask($service, 'resume');
        try {
            ManualServiceWork::complete($service, $task->id);
            $this->fail('An expired imported term was activated');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('paid-through date', $error->getMessage());
        }
        $this->assertSame(Service::STATUS_PENDING, $service->fresh()->status);
        $this->assertSame('pending', $task->fresh()->status);
        DB::table('billmanager_accounts')->where('owner_user_id', $service->user_id)
            ->update(['owner_user_id' => User::factory()->create()->id]);
        $this->assertSame([], ManualServiceWork::options($service));
    }
}
