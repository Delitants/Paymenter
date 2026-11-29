<?php

namespace Tests\Feature\BillmanagerMigration;

use App\Admin\Resources\ServiceResource;
use App\Helpers\ExtensionHelper;
use App\Jobs\Server\PaidInvoiceJob;
use App\Jobs\Server\SuspendJob;
use App\Jobs\Server\TerminateJob;
use App\Models\ExtensionOperation;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Role;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceCancellation;
use App\Models\User;
use App\Services\Billing\InvoicePricing;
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
}
