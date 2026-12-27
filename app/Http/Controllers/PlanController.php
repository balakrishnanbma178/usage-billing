<?php

namespace App\Http\Controllers;

use App\Enums\BillingCycle;
use App\Services\PlanCatalog;
use App\Support\Money;
use App\Support\PlanTerms;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlanController extends Controller
{
    private const PRICING = [
        'base_price' => ['required', 'decimal:0,2', 'min:0', 'max:1000000000'],
        'included_units' => ['required', 'integer', 'min:0', 'max:1000000000000'],
        'overage_rate' => ['required', 'decimal:0,6', 'min:0', 'max:1000000'],
    ];

    public function __construct(private PlanCatalog $plans) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => array_map($this->present(...), $this->plans->currentForMerchant($this->merchant($request)->id))]);
    }

    public function store(Request $request): JsonResponse
    {
        $merchantId = $this->merchant($request)->id;

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('plans')->where('merchant_id', $merchantId)],
            'billing_cycle' => ['required', Rule::enum(BillingCycle::class)],
        ] + self::PRICING);

        $terms = $this->plans->create($merchantId, $data['name'], BillingCycle::from($data['billing_cycle']), ...$this->pricing($data));

        return response()->json($this->present($terms), 201);
    }

    public function reprice(Request $request, int $planId): JsonResponse
    {
        $terms = $this->plans->reprice($this->merchant($request)->id, $planId, ...$this->pricing($request->validate(self::PRICING)));

        return response()->json($this->present($terms));
    }

    /** @return array{int, int, int} */
    private function pricing(array $data): array
    {
        return [Money::toMinor((string) $data['base_price']), (int) $data['included_units'], Money::toMicros((string) $data['overage_rate'])];
    }

    private function present(PlanTerms $terms): array
    {
        return [
            'id' => $terms->planId,
            'name' => $terms->planName,
            'billing_cycle' => $terms->billingCycle,
            'base_price' => Money::formatMinor($terms->basePriceMinor),
            'included_units' => $terms->includedUnits,
            'overage_rate' => Money::formatMicros($terms->overageRateMicros),
        ];
    }
}
