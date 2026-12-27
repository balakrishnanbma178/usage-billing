<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Subscription;
use App\Services\SubscriptionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(
            Customer::where('merchant_id', $this->merchant($request)->id)->orderBy('id')->select('id', 'name')->cursorPaginate(50),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $customer = Customer::create($data + ['merchant_id' => $this->merchant($request)->id]);

        return response()->json($customer->only('id', 'name'), 201);
    }

    public function subscribe(Request $request, int $customerId, SubscriptionManager $manager): JsonResponse
    {
        $data = $request->validate(['plan_id' => ['required', 'integer']]);

        return response()->json($this->present($manager->subscribe($this->merchantModel($request), $customerId, (int) $data['plan_id'])), 201);
    }

    public function changePlan(Request $request, int $customerId, SubscriptionManager $manager): JsonResponse
    {
        $data = $request->validate(['plan_id' => ['required', 'integer']]);

        return response()->json($this->present($manager->changePlan($this->merchantModel($request), $customerId, (int) $data['plan_id'])));
    }

    private function present(Subscription $subscription): array
    {
        return [
            'id' => $subscription->id,
            'customer_id' => $subscription->customer_id,
            'billing_cycle' => $subscription->billing_cycle->value,
            'started_on' => $subscription->started_on->toDateString(),
            'next_invoice_at' => $subscription->bill_at?->toIso8601ZuluString(),
            'plan_history' => $subscription->segments()->with('planVersion.plan')->get()->map(fn ($s) => [
                'plan_id' => $s->planVersion->plan_id,
                'plan' => $s->planVersion->plan->name,
                'from' => $s->starts_on->toDateString(),
                'to' => $s->ends_on?->subDay()->toDateString(),
            ]),
        ];
    }
}
