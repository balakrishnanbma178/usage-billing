<?php

namespace App\Services;

use App\Enums\BillingCycle;
use App\Exceptions\BusinessRuleException;
use App\Models\Customer;
use App\Models\Merchant;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Starts subscriptions and changes plans. The customer row is locked first, so two requests for
 * one customer run one after the other. Prices are read from the database, not the cache: a
 * stale cache entry must never decide what someone pays.
 */
class SubscriptionManager
{
    public function subscribe(Merchant $merchant, int $customerId, int $planId, ?CarbonImmutable $on = null): Subscription
    {
        $on ??= $merchant->context()->today();

        return DB::transaction(function () use ($merchant, $customerId, $planId, $on) {
            DB::afterCommit(fn () => MerchantDashboard::forget($merchant->id));
            $customer = $this->lockCustomer($merchant, $customerId);
            [$plan, $version] = $this->currentVersion($merchant, $planId);

            if ($this->active($customer)) {
                throw new BusinessRuleException('already_subscribed', 'This customer already has an active subscription.');
            }

            return $this->start($merchant, $customer, $plan->billing_cycle, $version, $on);
        });
    }

    /**
     * Move the active subscription to another plan (or to the latest price of the same plan).
     * The whole effective day counts on the new plan, because usage is metered per day.
     */
    public function changePlan(Merchant $merchant, int $customerId, int $planId, ?CarbonImmutable $on = null): Subscription
    {
        $on ??= $merchant->context()->today();

        return DB::transaction(function () use ($merchant, $customerId, $planId, $on) {
            DB::afterCommit(fn () => MerchantDashboard::forget($merchant->id));
            $customer = $this->lockCustomer($merchant, $customerId);
            [$plan, $version] = $this->currentVersion($merchant, $planId);

            // The row lock also serialises this against invoice generation.
            $subscription = $this->active($customer)
                ?? throw new BusinessRuleException('no_active_subscription', 'This customer has no active subscription.');

            $current = $subscription->segments()->whereNull('ends_on')->firstOrFail();

            if ($current->plan_version_id === $version->id) {
                return $subscription;
            }

            if ($on->lt($subscription->unbilled_from) || $on->lt($current->starts_on)) {
                throw new BusinessRuleException('period_already_billed', 'That date is already invoiced or superseded.');
            }

            if ($plan->billing_cycle !== $subscription->billing_cycle) {
                $this->end($subscription, $on, $merchant->timezone);

                return $this->start($merchant, $customer, $plan->billing_cycle, $version, $on);
            }

            $this->switchSegment($subscription, $version, $on);

            return $subscription;
        });
    }

    private function switchSegment(Subscription $subscription, PlanVersion $version, CarbonImmutable $on): void
    {
        $previous = $this->closeOpenSegment($subscription, $on);

        // Changing away and back on the same day must not leave two half-allowances behind.
        if ($previous && $previous->plan_version_id === $version->id) {
            $previous->update(['ends_on' => null]);

            return;
        }

        $subscription->segments()->create(['plan_version_id' => $version->id, 'starts_on' => $on]);
    }

    /** Close the open segment at $on, dropping it if it covers no days. Returns the segment that now ends at $on. */
    private function closeOpenSegment(Subscription $subscription, CarbonImmutable $on)
    {
        $open = $subscription->segments()->whereNull('ends_on')->firstOrFail();

        if ($open->starts_on->equalTo($on)) {
            $open->delete();

            return $subscription->segments()->where('ends_on', $on->toDateString())->first();
        }

        $open->update(['ends_on' => $on]);

        return $open;
    }

    private function end(Subscription $subscription, CarbonImmutable $on, string $timezone): void
    {
        $this->closeOpenSegment($subscription, $on);

        if ($subscription->started_on->equalTo($on)) {
            $subscription->delete(); // never lasted a day, so there is nothing to bill

            return;
        }

        $subscription->fill(['ended_on' => $on, 'active_customer_id' => null]);
        $subscription->scheduleNextBill($timezone);
        $subscription->save();
    }

    private function start(Merchant $merchant, Customer $customer, BillingCycle $cycle, PlanVersion $version, CarbonImmutable $on): Subscription
    {
        $subscription = new Subscription([
            'merchant_id' => $merchant->id,
            'customer_id' => $customer->id,
            'active_customer_id' => $customer->id,
            'billing_cycle' => $cycle,
            'started_on' => $on,
            'unbilled_from' => $on,
        ]);
        $subscription->scheduleNextBill($merchant->timezone);
        $subscription->save();
        $subscription->segments()->create(['plan_version_id' => $version->id, 'starts_on' => $on]);

        return $subscription;
    }

    private function lockCustomer(Merchant $merchant, int $customerId): Customer
    {
        return Customer::where('merchant_id', $merchant->id)->lockForUpdate()->find($customerId)
            ?? throw new BusinessRuleException('customer_not_found', 'No such customer for this merchant.', 404);
    }

    private function active(Customer $customer): ?Subscription
    {
        return Subscription::where('active_customer_id', $customer->id)->lockForUpdate()->first();
    }

    /** @return array{Plan, PlanVersion} */
    private function currentVersion(Merchant $merchant, int $planId): array
    {
        $plan = Plan::with('currentVersion')->where('merchant_id', $merchant->id)->find($planId)
            ?? throw new BusinessRuleException('plan_not_found', 'No such plan for this merchant.', 404);

        return [$plan, $plan->currentVersion];
    }
}
