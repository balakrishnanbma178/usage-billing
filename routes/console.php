<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('usage:aggregate')->everyFiveMinutes()->withoutOverlapping();

// Repairs any gap left by an outage longer than the frequent run's window.
Schedule::command('usage:aggregate', ['--days' => config('billing.aggregation.reconcile_days')])->dailyAt('20:30');

// Hourly rather than monthly, because merchants reach midnight at different times.
Schedule::command('billing:close-cycles')->hourlyAt(10)->withoutOverlapping();
