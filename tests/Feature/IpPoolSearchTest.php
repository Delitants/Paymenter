<?php

namespace Tests\Feature;

use App\Admin\Resources\IpPoolResource\Pages\ListIpPools;
use App\Models\IpPool;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class IpPoolSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $role = Role::create(['name' => 'IP pool operator', 'permissions' => ['*']]);
        $this->actingAs(User::factory()->create(['role_id' => $role->id]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_search_url_finds_the_pool_of_a_free_ipv4_address(): void
    {
        $pool = IpPool::create(['name' => 'First pool', 'network_address' => '192.0.2.0/28']);
        $pool->ipAddresses()->create(['ip_address' => '192.0.2.3', 'is_assigned' => false]);
        $other = IpPool::create(['name' => 'Second pool', 'network_address' => '192.0.2.16/28']);
        $other->ipAddresses()->create(['ip_address' => '192.0.2.30', 'is_assigned' => true]);

        Livewire::withQueryParams(['search' => '192.0.2.3'])
            ->test(ListIpPools::class)
            ->assertSet('tableSearch', '192.0.2.3')
            ->assertCanSeeTableRecords([$pool])
            ->assertCanNotSeeTableRecords([$other])
            ->searchTable('192.0.2.16/28')
            ->assertCanSeeTableRecords([$other])
            ->assertCanNotSeeTableRecords([$pool]);
    }

    public function test_search_finds_the_pool_of_an_assigned_ipv6_address(): void
    {
        $pool = IpPool::create(['name' => 'IPv6 pool', 'network_address' => '2001:db8:1::/64', 'ip_version' => 'ipv6']);
        $pool->ipAddresses()->create(['ip_address' => '2001:db8:1::a', 'is_assigned' => true]);

        Livewire::test(ListIpPools::class)
            ->searchTable('2001:0DB8:0001:0000:0000:0000:0000:000A')
            ->assertCanSeeTableRecords([$pool]);
    }
}
