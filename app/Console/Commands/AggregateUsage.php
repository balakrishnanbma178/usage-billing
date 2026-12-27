<?php

namespace App\Console\Commands;

use App\Jobs\AggregateDailyUsage;
use App\Models\Merchant;
use Illuminate\Console\Command;

class AggregateUsage extends Command
{
    protected $signature = 'usage:aggregate
        {--days= : How many days back to recompute, today included}
        {--sync : Run now instead of queueing}';

    protected $description = 'Roll raw usage events up into daily totals, one queued job per chunk of customers';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?? config('billing.aggregation.window_days'));
        $jobs = 0;

        Merchant::query()->eachById(function (Merchant $merchant) use ($days, &$jobs) {
            $today = $merchant->context()->today();
            $from = $today->subDays($days - 1)->toDateString();
            // One day past today, because events may be dated slightly in the future.
            $to = $today->addDays(2)->toDateString();

            $merchant->customers()->select('id')->chunkById(
                config('billing.aggregation.customers_per_job'),
                function ($customers) use ($merchant, $from, $to, &$jobs) {
                    $job = new AggregateDailyUsage($merchant->id, $customers->modelKeys(), $from, $to);
                    $this->option('sync') ? dispatch_sync($job) : dispatch($job);
                    $jobs++;
                },
            );
        });

        $this->info("Aggregation: {$jobs} job(s) ".($this->option('sync') ? 'completed.' : 'queued.'));

        return self::SUCCESS;
    }
}
