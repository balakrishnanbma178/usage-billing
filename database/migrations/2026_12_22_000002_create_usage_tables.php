<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only and high volume. No foreign keys: each would take a shared lock on a parent
        // row per insert, and MySQL does not allow them on partitioned tables. Ownership is checked
        // in the application before the insert.
        Schema::create('usage_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('customer_id');
            $key = $table->string('idempotency_key', 64);
            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                $key->charset('ascii')->collation('ascii_bin'); // case-sensitive, one byte per character
            }
            $table->unsignedInteger('units');
            $table->date('usage_date');       // day in the merchant's timezone
            $table->dateTime('occurred_at');  // UTC
            $table->dateTime('created_at');
            $table->unique(['merchant_id', 'idempotency_key']);
            $table->index(['customer_id', 'usage_date', 'units']); // covers the aggregation query
        });

        // Rollup of usage_events. Billing and the dashboard only read this table.
        Schema::create('daily_usages', function (Blueprint $table) {
            $table->unsignedBigInteger('customer_id');
            $table->date('usage_date');
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('units');
            $table->unsignedInteger('events_count');
            $table->dateTime('updated_at');
            $table->primary(['customer_id', 'usage_date']);
            $table->index(['merchant_id', 'usage_date', 'customer_id', 'units'], 'daily_usages_dashboard_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_usages');
        Schema::dropIfExists('usage_events');
    }
};
