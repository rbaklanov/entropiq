<?php

namespace App\Livewire\Settings;

use App\Actions\StartCheckout;
use App\Contracts\SubscriptionServiceInterface;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionPlan;
use App\Enums\SubscriptionStatus;
use App\Livewire\Concerns\InteractsWithCurrentUser;
use App\Models\Payment;
use App\Models\Subscription;
use App\Services\SubscriptionRenewalService;
use App\Support\Money;
use App\Support\RecurringPayments;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.app')]
class SubscriptionPage extends Component
{
    use InteractsWithCurrentUser;

    public string $selectedPlan = 'monthly';

    public bool $autoRenew = false;

    public function selectPlan(string $plan): void
    {
        $this->selectedPlan = $plan;
    }

    public function subscribe(StartCheckout $startCheckout): void
    {
        $user = $this->currentUser();

        if ($user->isDemo()) {
            session()->flash('error', __('settings.demo_locked'));
            $this->redirectRoute('settings.subscription');

            return;
        }

        $url = $startCheckout->execute(
            $user,
            $this->plan(),
            $this->autoRenew,
            request()->ip(),
            request()->userAgent(),
        );

        $this->redirect($url);
    }

    public function disableAutoRenew(SubscriptionServiceInterface $subscriptionService): void
    {
        $subscriptionService->disableAutoRenew($this->currentUser());

        session()->flash('success', __('payments.auto_renew_disabled'));
        $this->redirectRoute('settings.subscription');
    }

    public function render(SubscriptionServiceInterface $subscriptionService): View
    {
        $user = $this->currentUser();

        $activeSubscription = Subscription::where('user_id', $user->id)
            ->where('status', SubscriptionStatus::Active)
            ->latest()
            ->first();

        $autoRenewOn = RecurringPayments::enabled() && $activeSubscription?->auto_renew === true;

        $renewsSoon = $autoRenewOn
            && $activeSubscription->ends_at !== null
            && $activeSubscription->ends_at->lte(now()->addDays(SubscriptionRenewalService::REMINDER_DAYS));

        $renewalCharging = $activeSubscription !== null
            && $activeSubscription->ends_at?->isPast()
            && Payment::query()
                ->where('subscription_id', $activeSubscription->id)
                ->whereNotNull('parent_payment_id')
                ->where('status', PaymentStatus::Pending)
                ->exists();

        return view('livewire.settings.subscription-page', [
            'renewalCharging' => $renewalCharging,
            'isPremium' => $subscriptionService->isPremium($user),
            'currentPlan' => $user->subscription_plan,
            'activeSubscription' => $activeSubscription,
            'renewsSoon' => $renewsSoon,
            'autoRenewOn' => $autoRenewOn,
            'recurringEnabled' => RecurringPayments::enabled(),
            'autoRenewTerms' => [
                'amount' => Money::amount($this->plan()->price()),
                'period' => __("payments.auto_renew_period_{$this->plan()->value}"),
            ],
            'renewalAmount' => $activeSubscription === null ? null : Money::amount($activeSubscription->price),
        ]);
    }

    private function plan(): SubscriptionPlan
    {
        return $this->selectedPlan === 'yearly'
            ? SubscriptionPlan::Yearly
            : SubscriptionPlan::Monthly;
    }
}
