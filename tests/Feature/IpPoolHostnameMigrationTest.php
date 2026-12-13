<?php

namespace Tests\Feature;

use App\Models\IpPool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IpPoolHostnameMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_replaying_the_hostname_migrations_and_reversing_the_duplicate_preserve_data(): void
    {
        $pool = IpPool::create(['name' => 'Test pool']);
        $address = $pool->ipAddresses()->create(['ip_address' => '192.0.2.11', 'hostname' => 'fixture.example']);
        $canonical = require database_path('migrations/2026_05_30_063509_add_hostname_to_ip_addresses.php');
        $duplicate = require database_path('migrations/2026_06_01_205621_add_hostname_to_ip_addresses_table.php');

        $canonical->up();
        $duplicate->up();
        $duplicate->down();

        $this->assertDatabaseHas('ip_addresses', ['id' => $address->id, 'hostname' => 'fixture.example']);
    }
}
