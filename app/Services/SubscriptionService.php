<?php

namespace App\Services;

use App\Contracts\SubscriptionServiceInterface;
use App\Enums\ConsentType;
use App\Enums\SubscriptionPlan;
use App\Enums\SubscriptionStatus;
use App\Models\AiAdvice;
use App\Models\Category;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Carbon;

class SubscriptionService implements SubscriptionServiceInterface
{
    public const FREE_MONTHLY_TRANSACTION_LIMIT = 50;

    private const FREE_GOAL_LIMIT = 1;

    public const FREE_OWN_CATEGORY_LIMIT = 3;

    public const PREMIUM_OWN_CATEGORY_LIMIT = 20;

    private const FREE_PERIOD_MONTHS = 1;

    public function isPremium(User $user): bool
    {
        return $user->isPremium();
    }

    public function canAddTransaction(User $user, ?Carbon $date = null): bool
    {
        if ($user->isPremium()) {
            return true;
        }

        return $this->transactionsRemaining($user, $date) > 0;
    }

    public function canCreateGoal(User $user): bool
    {
        if ($user->isPremium()) {
            return true;
        }

        return $this->goalsRemaining($user) > 0;
    }

    public function openAdviceId(User $user): ?int
    {
        if ($user->isPremium()) {
            return null;
        }

        $firstViewedThisWeek = AiAdvice::where('user_id', $user->id)
            ->where('is_read', true)
            ->where('updated_at', '>=', Carbon::now()->startOfWeek())
            ->orderBy('updated_at')
            ->first();

        return $firstViewedThisWeek?->id;
    }

    public function canViewAdvice(User $user, AiAdvice $advice): bool
    {
        $openAdviceId = $this->openAdviceId($user);

        return $openAdviceId === null || $openAdviceId === $advice->id;
    }

    public function canViewPeriod(User $user, Carbon $periodStart): bool
    {
        if ($user->isPremium()) {
            return true;
        }

        $allowedStart = Carbon::now()->subMonths(self::FREE_PERIOD_MONTHS)->startOfMonth();

        return $periodStart->gte($allowedStart);
    }

    public function transactionsRemaining(User $user, ?Carbon $date = null): ?int
    {
        if ($user->isPremium()) {
            return null;
        }

        $date ??= now();

        $count = $user->transactions()
            ->whereMonth('date', $date->month)
            ->whereYear('date', $date->year)
            ->count();

        return max(0, self::FREE_MONTHLY_TRANSACTION_LIMIT - $count);
    }

    public function ownCategoryLimit(User $user): int
    {
        return $user->isPremium()
            ? self::PREMIUM_OWN_CATEGORY_LIMIT
            : self::FREE_OWN_CATEGORY_LIMIT;
    }

    public function canCreateCategory(User $user): bool
    {
        return Category::ownedBy($user->id)->count() < $this->ownCategoryLimit($user);
    }

    public function goalsRemaining(User $user): ?int
    {
        if ($user->isPremium()) {
            return null;
        }

        $count = $user->goals()->active()->count();

        return max(0, self::FREE_GOAL_LIMIT - $count);
    }

    public function subscribe(User $user, SubscriptionPlan $plan, bool $autoRenew = false, ?int $price = null): Subscription
    {
        $this->cancelActiveSubscriptions($user);

        $subscription = Subscription::create([
            'user_id' => $user->id,
            'plan' => $plan,
            'price' => $price ?? $plan->price(),
            'status' => SubscriptionStatus::Active,
            'auto_renew' => $autoRenew,
            'starts_at' => Carbon::now(),
            'ends_at' => $plan->periodEnd(Carbon::now()),
        ]);

        $user->update(['subscription_plan' => $plan]);

        return $subscription;
    }

    public function renew(Subscription $subscription): Subscription
    {
        $periodStart = $subscription->ends_at !== null && $subscription->ends_at->isFuture()
            ? $subscription->ends_at
            : Carbon::now();

        $subscription->update([
            'status' => SubscriptionStatus::Active,
            'ends_at' => $subscription->plan->periodEnd($periodStart),
            'renewal_reminder_sent_at' => null,
        ]);

        $subscription->user->update(['subscription_plan' => $subscription->plan]);

        return $subscription;
    }

    public function disableAutoRenew(User $user): void
    {
        $user->subscriptions()
            ->where('status', SubscriptionStatus::Active)
            ->update(['auto_renew' => false]);

        $user->consents()
            ->where('type', ConsentType::RecurringPayments)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }

    public function expire(Subscription $subscription): void
    {
        $subscription->update(['status' => SubscriptionStatus::Expired]);

        $user = $subscription->user;

        if ($user->subscriptions()->where('status', SubscriptionStatus::Active)->exists()) {
            return;
        }

        $user->update(['subscription_plan' => SubscriptionPlan::Free]);
    }

    public function revoke(User $user): void
    {
        $this->cancelActiveSubscriptions($user);

        $user->update(['subscription_plan' => SubscriptionPlan::Free]);
    }

    private function cancelActiveSubscriptions(User $user): void
    {
        $user->subscriptions()
            ->where('status', SubscriptionStatus::Active)
            ->each(function (Subscription $subscription): void {
                $subscription->update(['status' => SubscriptionStatus::Cancelled]);
            });
    }
}
