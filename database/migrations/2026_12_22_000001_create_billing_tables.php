<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->char('currency', 3)->default('INR');
            $table->string('timezone', 64)->default('Asia/Kolkata');
            $table->char('api_key_hash', 64)->unique();
            $table->timestamp('usage_aggregated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained();
            $table->string('name');
            $table->string('billing_cycle', 16);
            $table->timestamps();
            $table->unique(['merchant_id', 'name']);
        });

        // Rows are never updated: a price change adds a version, so old invoices stay explainable.
        Schema::create('plan_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained();
            $table->unsignedInteger('version');
            $table->unsignedBigInteger('base_price_minor');
            $table->unsignedBigInteger('included_units');
            $table->unsignedBigInteger('overage_rate_micros');
            $table->timestamp('created_at')->nullable();
            $table->unique(['plan_id', 'version']);
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained();
            $table->foreignId('customer_id')->constrained();
            // Equals customer_id while active and NULL once ended. The unique index is what
            // guarantees one active subscription per customer.
            $table->unsignedBigInteger('active_customer_id')->nullable()->unique();
            $table->string('billing_cycle', 16);
            $table->date('started_on');
            $table->date('ended_on')->nullable(); // exclusive
            $table->date('unbilled_from');        // first day not yet on an invoice
            $table->timestamp('bill_at')->nullable()->index(); // UTC; NULL when nothing is left to bill
            $table->timestamps();
            $table->index(['merchant_id', 'active_customer_id']);
        });

        // One row per stretch of days on one plan version. A plan change closes a row and opens another.
        Schema::create('subscription_segments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_version_id')->constrained();
            $table->date('starts_on');
            $table->date('ends_on')->nullable(); // exclusive; NULL while current
            $table->timestamps();
            $table->unique(['subscription_id', 'starts_on']);
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained();
            $table->foreignId('customer_id')->constrained();
            $table->foreignId('subscription_id')->constrained();
            $table->date('period_start');
            $table->date('period_end'); // exclusive
            $table->char('currency', 3);
            $table->unsignedBigInteger('base_minor');
            $table->unsignedBigInteger('overage_minor');
            $table->unsignedBigInteger('total_minor');
            $table->timestamp('issued_at');
            $table->timestamps();
            $table->unique(['subscription_id', 'period_start']);
        });

        // Values are copied from the plan version so an invoice can be read on its own.
        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_version_id')->constrained();
            $table->string('plan_name');
            $table->date('period_start');
            $table->date('period_end'); // exclusive
            $table->unsignedSmallInteger('days');
            $table->unsignedSmallInteger('cycle_days');
            $table->unsignedBigInteger('base_minor');
            $table->unsignedBigInteger('units_used');
            $table->unsignedBigInteger('units_allowed');
            $table->unsignedBigInteger('overage_units');
            $table->unsignedBigInteger('overage_rate_micros');
            $table->unsignedBigInteger('overage_minor');
        });
    }

    public function down(): void
    {
        foreach (['invoice_lines', 'invoices', 'subscription_segments', 'subscriptions', 'customers', 'plan_versions', 'plans', 'merchants'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
