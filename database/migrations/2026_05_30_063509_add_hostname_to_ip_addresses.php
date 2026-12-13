<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasColumn('ip_addresses', 'hostname')) {
            return;
        }

        Schema::table('ip_addresses', function (Blueprint $table) {
            $table->string('hostname')->nullable()->after('ip_address');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasColumn('ip_addresses', 'hostname')) {
            return;
        }

        Schema::table('ip_addresses', function (Blueprint $table) {
            $table->dropColumn('hostname');
        });
    }
};
