<?php

namespace App\Console\Commands;

use App\Jobs\GenerateInvoice;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class CloseBillingCycles extends Command
{
    protected $signature = 'billing:close-cycles
        {--as-of= : Demo only: pretend it is this UTC time, e.g. "2027-01-03"}
        {--sync : Run now instead of queueing}';

    protected $description = 'Queue an invoice job for every subscription whose billing period is due';

    public function handle(): int
    {
        $asOf = $this->option('as-of');

        if ($asOf && app()->isProduction()) {
            $this->error('--as-of would bill unfinished cycles and is disabled in production.');

            return self::FAILURE;
        }

        $now = $asOf ? CarbonImmutable::parse($asOf, 'UTC') : CarbonImmutable::now('UTC');
        $jobs = 0;

        Subscription::query()
            ->where('bill_at', '<=', $now)
            ->select('id', 'unbilled_from')
            ->chunkById(500, function ($subscriptions) use ($asOf, $now, &$jobs) {
                foreach ($subscriptions as $s) {
                    $job = new GenerateInvoice($s->id, $s->unbilled_from->toDateString(), $asOf ? $now->toDateTimeString() : null);
                    $this->option('sync') ? dispatch_sync($job) : dispatch($job);
                    $jobs++;
                }
            });

        $this->info("Billing: {$jobs} subscription(s) due, ".($this->option('sync') ? 'processed.' : 'queued.'));

        return self::SUCCESS;
    }
}
