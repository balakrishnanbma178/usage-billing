<?php

namespace App\Jobs;

use App\Models\Subscription;
use App\Services\InvoiceGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Bills one subscription, so a failure is retried alone and holds nobody else up. */
class GenerateInvoice implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public array $backoff = [10, 60, 300];

    public function __construct(
        public int $subscriptionId,
        public string $periodStart,
        public ?string $asOf = null, // UTC; only set by the demo option of billing:close-cycles
    ) {}

    public function handle(InvoiceGenerator $generator): void
    {
        $now = $this->asOf ? CarbonImmutable::parse($this->asOf, 'UTC') : CarbonImmutable::now('UTC');
        $periodStart = CarbonImmutable::parse($this->periodStart, 'UTC');

        // Catch up when more than one period is due, for example after an outage.
        while ($generator->generate($this->subscriptionId, $periodStart, $now)) {
            $periodStart = Subscription::findOrFail($this->subscriptionId)->unbilled_from;
        }
    }
}
