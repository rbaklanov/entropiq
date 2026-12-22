<?php

namespace App\Livewire\Goals;

use App\Contracts\GoalCalculationServiceInterface;
use App\Contracts\GoalForecastServiceInterface;
use App\Contracts\SubscriptionServiceInterface;
use App\Dto\GoalForecast;
use App\Enums\GoalStatus;
use App\Enums\TransactionType;
use App\Exceptions\GoalForecastUnavailable;
use App\Livewire\Concerns\InteractsWithCurrentUser;
use App\Models\Category;
use App\Models\Goal;
use App\Models\Transaction;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * @property-read int $monthlyPayment
 * @property-read int $monthlyPaymentInflation
 */
#[Layout('components.layouts.app')]
class GoalDetail extends Component
{
    use InteractsWithCurrentUser;

    private const CONFIDENT_PAYMENT_MIN_MONTHS = 12;

    private const PACE_TOLERANCE = 0.05;

    public Goal $goal;

    public int $whatIfAmount = 500000;

    public bool $showContributeForm = false;

    public int $contributeAmount = 0;

    public string $contributeAmountDisplay = '';

    public bool $createTransaction = true;

    public function mount(Goal $goal): void
    {
        abort_unless($goal->user_id === $this->currentUser()->id, 403);
        $this->goal = $goal;
    }

    public function getMonthlyPaymentProperty(): int
    {
        $calc = app(GoalCalculationServiceInterface::class);

        return $calc->requiredMonthlyPayment(
            $this->goal->target_amount,
            $this->goal->current_amount,
            $calc->getMonthsLeft($this->goal),
        );
    }

    public function getMonthlyPaymentInflationProperty(): int
    {
        $calc = app(GoalCalculationServiceInterface::class);

        return $calc->requiredMonthlyPaymentWithInflation(
            $this->goal->target_amount,
            $this->goal->current_amount,
            $calc->getMonthsLeft($this->goal),
        );
    }

    public function updatedContributeAmountDisplay(string $value): void
    {
        $normalized = str_replace(',', '.', $value);
        $normalized = (string) preg_replace('/[^\d.]/', '', $normalized);

        $parts = explode('.', $normalized, 2);
        $integer = ltrim($parts[0], '0') ?: '';
        $decimal = isset($parts[1]) ? substr($parts[1], 0, 2) : null;

        $kopecks = ((int) $integer) * 100;
        if ($decimal !== null) {
            $kopecks += (int) str_pad($decimal, 2, '0');
        }

        $this->contributeAmount = $kopecks;

        if ($integer === '' && $decimal === null) {
            $this->contributeAmountDisplay = '';

            return;
        }

        $formatted = $integer !== '' ? number_format((int) $integer, 0, '', ' ') : '0';
        $this->contributeAmountDisplay = $decimal !== null
            ? "{$formatted}.{$decimal}"
            : $formatted;
    }

    public function contribute(): void
    {
        $this->validate([
            'contributeAmount' => ['required', 'integer', 'min:1'],
        ], [
            'contributeAmount.required' => __('goals.validation.amount_required'),
            'contributeAmount.min' => __('goals.validation.amount_required'),
        ]);

        if ($this->goal->isAchieved()) {
            session()->flash('error', __('goals.already_achieved'));

            return;
        }

        $transactionId = null;

        if ($this->createTransaction) {
            $savingsCategory = Category::system()->savings()->first();

            $transaction = Transaction::create([
                'user_id' => $this->currentUser()->id,
                'category_id' => $savingsCategory?->id,
                'type' => TransactionType::Expense,
                'amount' => $this->contributeAmount,
                'currency_code' => $this->goal->currency_code ?? 'RUB',
                'date' => now()->toDateString(),
                'comment' => __('goals.contribution_comment', ['goal' => $this->goal->name]),
            ]);

            $transactionId = $transaction->id;
        }

        $this->goal->contributions()->create([
            'amount' => $this->contributeAmount,
            'date' => now()->toDateString(),
            'transaction_id' => $transactionId,
        ]);

        $this->goal->increment('current_amount', $this->contributeAmount);
        $this->goal->refresh();

        if ($this->goal->current_amount >= $this->goal->target_amount) {
            $this->goal->update(['status' => GoalStatus::Achieved]);
            $this->goal->refresh();
            session()->flash('success', __('goals.achieved'));
        } else {
            session()->flash('success', __('goals.contribution_added'));
        }

        $this->showContributeForm = false;
        $this->contributeAmount = 0;
        $this->contributeAmountDisplay = '';
    }

    public function deleteGoal(): void
    {
        $this->goal->contributions()->delete();
        $this->goal->delete();

        session()->flash('success', __('goals.deleted'));
        $this->redirectRoute('goals.index');
    }

    public function render(): View
    {
        $calc = app(GoalCalculationServiceInterface::class);
        $monthsLeft = $calc->getMonthsLeft($this->goal);
        $subscriptionService = app(SubscriptionServiceInterface::class);
        $premiumLocked = ! $subscriptionService->isPremium($this->currentUser());
        $scenarios = $premiumLocked ? [] : $this->scenarios($calc);
        $whatIf = $premiumLocked ? [] : $calc->whatIf($this->goal, $this->whatIfAmount);
        $forecast = $premiumLocked ? null : $this->forecast();
        $whatIfForecast = $forecast === null ? null : $this->forecast($this->whatIfAmount);
        $contributions = $this->goal->contributions()
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        $paceStatus = $this->calculatePaceStatus($calc);
        $confidentMonthlyPayment = $this->confidentMonthlyPayment($scenarios, $monthsLeft);

        return view('livewire.goals.goal-detail', [
            'progress' => $this->goal->progressPercent(),
            'remaining' => $this->goal->remainingAmount(),
            'monthsLeft' => $monthsLeft,
            'scenarios' => $scenarios,
            'whatIf' => $whatIf,
            'contributions' => $contributions,
            'paceStatus' => $paceStatus,
            'premiumLocked' => $premiumLocked,
            'forecast' => $forecast,
            'confidentMonthlyPayment' => $confidentMonthlyPayment,
            'whatIfForecast' => $whatIfForecast,
            'forecastHorizonEnd' => $forecast === null
                ? null
                : Carbon::today()->startOfMonth()->addMonths($forecast->horizonMonths),
        ]);
    }

    /**
     * @return array<string, array{inflation: float, monthly_payment: int, completion_date: ?string}>
     */
    private function scenarios(GoalCalculationServiceInterface $calc): array
    {
        try {
            return $calc->buildScenarios($this->goal);
        } catch (GoalForecastUnavailable) {
            return [];
        }
    }

    /**
     * The pessimistic scenario is planned on the 80% quantile of inflation, so the same payment
     * meets the deadline in 80% of the cases. Below a year the scenario rates span a year and
     * no longer match the deadline.
     *
     * @param  array<string, array{inflation: float, monthly_payment: int, completion_date: ?string}>  $scenarios
     */
    private function confidentMonthlyPayment(array $scenarios, int $monthsLeft): ?int
    {
        if (! isset($scenarios['pessimistic'])) {
            return null;
        }

        if (! $this->goal->target_date?->copy()->startOfDay()->gt(Carbon::today())) {
            return null;
        }

        if ($monthsLeft < self::CONFIDENT_PAYMENT_MIN_MONTHS) {
            return null;
        }

        $payment = $scenarios['pessimistic']['monthly_payment'];

        return $payment > 0 ? $payment : null;
    }

    private function forecast(int $additionalMonthly = 0): ?GoalForecast
    {
        try {
            return app(GoalForecastServiceInterface::class)->forecast($this->goal, $additionalMonthly);
        } catch (GoalForecastUnavailable) {
            return null;
        }
    }

    private function calculatePaceStatus(GoalCalculationServiceInterface $calc): string
    {
        if ($this->goal->isAchieved()) {
            return 'achieved';
        }

        $expected = $calc->expectedSavedNow($this->goal);

        if ($expected === null) {
            return 'on_track';
        }

        $tolerance = $this->goal->target_amount * self::PACE_TOLERANCE;

        if ($this->goal->current_amount >= $expected + $tolerance) {
            return 'ahead';
        }

        if ($this->goal->current_amount <= $expected - $tolerance) {
            return 'behind';
        }

        return 'on_track';
    }
}
