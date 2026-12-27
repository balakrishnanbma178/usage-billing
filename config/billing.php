<?php

return [

    // POST /usage limit, counted per merchant API key.
    'usage_rate_limit_per_minute' => (int) env('USAGE_RATE_LIMIT', 120),

    // How long after a (merchant-local) day ends its usage events are still accepted.
    // Invoices are issued one hour after this window closes for the last billed day,
    // so an accepted event can never arrive behind its own invoice.
    'late_window_hours' => (int) env('USAGE_LATE_WINDOW_HOURS', 24),

    // Tolerated clock drift for events dated in the future.
    'future_skew_minutes' => 5,

    // TTL for plan, pricing and tenant lookups.
    'cache_ttl_seconds' => (int) env('PLAN_CACHE_TTL', 600),

    // How old a dashboard response may be. The totals behind it change every five minutes.
    'dashboard_cache_seconds' => (int) env('DASHBOARD_CACHE_TTL', 30),

    'aggregation' => [
        // Customers per queued job.
        'customers_per_job' => (int) env('AGGREGATION_CUSTOMERS_PER_JOB', 500),
        // Days recomputed by the frequent run. Must cover the late window.
        'window_days' => 3,
        // Days recomputed by the nightly self-healing run.
        'reconcile_days' => 35,
    ],

];
