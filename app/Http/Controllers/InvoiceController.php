<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InvoiceController extends Controller
{
    public function index(Request $request, int $customerId): JsonResponse
    {
        $invoices = Invoice::with('lines')
            ->where('merchant_id', $this->merchant($request)->id)
            ->where('customer_id', $customerId)
            ->orderByDesc('period_start')
            ->orderByDesc('id')
            ->limit(24)
            ->get();

        return response()->json(['data' => $invoices->map($this->present(...))]);
    }

    private function present(Invoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'period' => $this->period($invoice),
            'currency' => $invoice->currency,
            'base' => Money::formatMinor($invoice->base_minor),
            'overage' => Money::formatMinor($invoice->overage_minor),
            'total' => Money::formatMinor($invoice->total_minor),
            'issued_at' => $invoice->issued_at->toIso8601ZuluString(),
            'lines' => $invoice->lines->map(fn (InvoiceLine $line) => [
                'plan' => $line->plan_name,
                'period' => $this->period($line),
                'prorated_days' => "{$line->days}/{$line->cycle_days}",
                'base' => Money::formatMinor($line->base_minor),
                'units_used' => $line->units_used,
                'units_allowed' => $line->units_allowed,
                'overage_units' => $line->overage_units,
                'overage_rate' => Money::formatMicros($line->overage_rate_micros),
                'overage' => Money::formatMinor($line->overage_minor),
            ]),
        ];
    }

    /** Dates are shown inclusively, the way people read an invoice. */
    private function period(Invoice|InvoiceLine $row): array
    {
        return ['from' => $row->period_start->toDateString(), 'to' => $row->period_end->subDay()->toDateString()];
    }
}
