<?php

namespace App\Console\Commands;

use App\Models\Merchant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SeedBulkUsage extends Command
{
    protected $signature = 'usage:seed-bulk {rows=5000000} {--customers=2000} {--days=60}';

    protected $description = 'Insert a large volume of usage events for a separate merchant, to measure queries at scale';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('Not available in production.');

            return self::FAILURE;
        }

        $merchant = Merchant::create(['name' => 'Bulk Load Test', 'api_key_hash' => Merchant::hashKey($apiKey = Str::random(40))]);
        $now = now()->toDateTimeString();

        foreach (array_chunk(range(1, (int) $this->option('customers')), 1000) as $chunk) {
            DB::table('customers')->insert(array_map(fn (int $i) => [
                'merchant_id' => $merchant->id, 'name' => "Load customer {$i}", 'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }

        $customerIds = $merchant->customers()->pluck('id')->all();
        $today = $merchant->context()->today();
        $days = (int) $this->option('days');
        $rows = (int) $this->argument('rows');
        $bar = $this->output->createProgressBar($rows);

        // Written in date order, as real traffic would arrive.
        for ($done = 0; $done < $rows; $done += $size) {
            $size = min(5000, $rows - $done);
            $date = $today->subDays($days - 1 - intdiv($done * $days, $rows))->toDateString();
            $batch = [];

            for ($i = 0; $i < $size; $i++) {
                $batch[] = [
                    'merchant_id' => $merchant->id,
                    'customer_id' => $customerIds[array_rand($customerIds)],
                    'idempotency_key' => bin2hex(random_bytes(16)),
                    'units' => random_int(1, 20),
                    'usage_date' => $date,
                    'occurred_at' => "{$date} 06:00:00",
                    'created_at' => $now,
                ];
            }

            DB::table('usage_events')->insert($batch);
            $bar->advance($size);
        }

        $bar->finish();
        $this->newLine();
        $this->info("Merchant {$merchant->id}, API key {$apiKey}");

        return self::SUCCESS;
    }
}
