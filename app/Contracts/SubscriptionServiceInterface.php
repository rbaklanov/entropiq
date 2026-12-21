<?php

namespace App\Contracts;

use App\Enums\SubscriptionPlan;
use App\Models\AiAdvice;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Carbon;

interface SubscriptionServiceInterface
{
    public function isPremium(User $user): bool;

    /**
     * Free users have a monthly limit of transactions, counted by the transaction date.
     * Without a date the current month is checked.
     */
    public function canAddTransaction(User $user, ?Carbon $date = null): bool;

    public function canCreateGoal(User $user): bool;

    /**
     * The only advice a Free user may read this week once the first one was opened,
     * null when nothing is restricted (Premium, or no advice opened yet this week).
     */
    public function openAdviceId(User $user): ?int;

    public function canViewAdvice(User $user, AiAdvice $advice): bool;

    public function canViewPeriod(User $user, Carbon $periodStart): bool;

    public function transactionsRemaining(User $user, ?Carbon $date = null): ?int;

    public function goalsRemaining(User $user): ?int;

    public function ownCategoryLimit(User $user): int;

    public function canCreateCategory(User $user): bool;

    /**
     * Starts a new subscription period. The price in cents is kept in the subscription and charged on every renewal,
     * so a later change of the plan price does not reach existing subscribers. Without a price the current plan price is used.
     */
    public function subscribe(User $user, SubscriptionPlan $plan, bool $autoRenew = false, ?int $price = null): Subscription;

    /**
     * Extends a paid subscription by one more period after a successful renewal charge.
     */
    public function renew(Subscription $subscription): Subscription;

    /**
     * Stops future charges. Premium stays until the end of the paid period.
     */
    public function disableAutoRenew(User $user): void;

    /**
     * Ends a subscription whose paid period is over.
     */
    public function expire(Subscription $subscription): void;

    /**
     * Ends Premium at once, for example after a refund.
     */
    public function revoke(User $user): void;
}
