<?php

namespace App\Services;

use App\Contracts\GoalCalculationServiceInterface;
use App\Contracts\InflationServiceInterface;
use App\Models\Goal;
use Illuminate\Support\Carbon;

class GoalCalculationService implements GoalCalculationServiceInterface
{
    private const SCENARIO_OPTIMISTIC_SPREAD = -0.04;

    private const SCENARIO_PESSIMISTIC_SPREAD = 0.05;

    private const MONTHS_HARD_LIMIT = 1200;

    private ?float $cachedCurrentCpi = null;

    public function __construct(
        private readonly InflationServiceInterface $inflationService,
    ) {}

    public function getCurrentAnnualInflation(): float
    {
        if ($this->cachedCurrentCpi === null) {
            $this->cachedCurrentCpi = $this->inflationService->getCurrentCpi();
        }

        return $this->cachedCurrentCpi;
    }

    /**
     * Required monthly payment without inflation.
     *
     * PMT = remaining / n
     */
    public function requiredMonthlyPayment(int $targetAmount, int $currentAmount, int $monthsLeft): int
    {
        $remaining = $targetAmount - $currentAmount;

        if ($remaining <= 0 || $monthsLeft <= 0) {
            return 0;
        }

        return (int) ceil($remaining / $monthsLeft);
    }

    /**
     * Required monthly payment with inflation adjustment.
     *
     * GOAL_nominal = remaining × (1 + i)^(n/12)
     * PMT = GOAL_nominal / n
     */
    public function requiredMonthlyPaymentWithInflation(
        int $targetAmount,
        int $currentAmount,
        int $monthsLeft,
        ?float $annualInflation = null,
    ): int {
        $annualInflation ??= $this->getCurrentAnnualInflation();
        $remaining = $targetAmount - $currentAmount;

        if ($remaining <= 0 || $monthsLeft <= 0) {
            return 0;
        }

        $years = $monthsLeft / 12;
        $goalNominal = $remaining * pow(1 + $annualInflation, $years);

        return (int) ceil($goalNominal / $monthsLeft);
    }

    /**
     * Predict completion date given a fixed monthly payment.
     *
     * n = remaining / PMT (adjusted for inflation growth each month)
     */
    public function predictCompletionDate(
        int $targetAmount,
        int $currentAmount,
        int $monthlyPayment,
        ?float $annualInflation = null,
    ): ?Carbon {
        $annualInflation ??= $this->getCurrentAnnualInflation();
        $months = $this->predictCompletionMonths($targetAmount, $currentAmount, $monthlyPayment, $annualInflation);

        if ($months === null) {
            return null;
        }

        return Carbon::now()->addMonths($months);
    }

    /**
     * Predict how many months until the goal is reached.
     */
    public function predictCompletionMonths(
        int $targetAmount,
        int $currentAmount,
        int $monthlyPayment,
        ?float $annualInflation = null,
    ): ?int {
        $annualInflation ??= $this->getCurrentAnnualInflation();
        if ($monthlyPayment <= 0) {
            return null;
        }

        $remaining = $targetAmount - $currentAmount;

        if ($remaining <= 0) {
            return 0;
        }

        $monthlyInflation = $annualInflation / 12;
        $accumulated = 0;
        $months = 0;
        $inflatedTarget = (float) $remaining;

        while ($accumulated < $inflatedTarget && $months < self::MONTHS_HARD_LIMIT) {
            $months++;
            $accumulated += $monthlyPayment;
            $inflatedTarget = $remaining * pow(1 + $monthlyInflation, $months);
        }

        if ($months >= self::MONTHS_HARD_LIMIT) {
            return null;
        }

        return $months;
    }

    /**
     * Build three scenarios: optimistic (5%), baseline (current), pessimistic (15%).
     *
     * @return array{
     *     optimistic: array{inflation: float, monthly_payment: int, completion_date: ?string},
     *     baseline: array{inflation: float, monthly_payment: int, completion_date: ?string},
     *     pessimistic: array{inflation: float, monthly_payment: int, completion_date: ?string},
     * }
     */
    public function buildScenarios(Goal $goal): array
    {
        $monthsLeft = $this->getMonthsLeft($goal);
        $currentPayment = $this->estimateCurrentMonthlyPayment($goal);
        $baseline = $this->getCurrentAnnualInflation();
        $optimistic = max(0.01, $baseline + self::SCENARIO_OPTIMISTIC_SPREAD);
        $pessimistic = $baseline + self::SCENARIO_PESSIMISTIC_SPREAD;

        return [
            'optimistic' => $this->buildScenario($goal, $optimistic, $monthsLeft, $currentPayment),
            'baseline' => $this->buildScenario($goal, $baseline, $monthsLeft, $currentPayment),
            'pessimistic' => $this->buildScenario($goal, $pessimistic, $monthsLeft, $currentPayment),
        ];
    }

    /**
     * "What if" recalculation: how adding extra monthly payment changes the outcome.
     *
     * @return array{
     *     current_monthly: int,
     *     new_monthly: int,
     *     current_completion: ?string,
     *     new_completion: ?string,
     *     days_saved: int,
     * }
     */
    public function whatIf(Goal $goal, int $additionalMonthly): array
    {
        $monthsLeft = $this->getMonthsLeft($goal);
        $currentPayment = $this->requiredMonthlyPayment(
            $goal->target_amount,
            $goal->current_amount,
            $monthsLeft,
        );
        $newPayment = $currentPayment + $additionalMonthly;
        $remaining = $goal->target_amount - $goal->current_amount;
        $currentCompletion = $goal->target_date?->toDateString();

        if ($remaining <= 0 || $newPayment <= 0) {
            return [
                'current_monthly' => $currentPayment,
                'new_monthly' => $newPayment,
                'current_completion' => $currentCompletion,
                'new_completion' => $currentCompletion,
                'days_saved' => 0,
            ];
        }

        $exactNewMonths = $remaining / $newPayment;
        $daysSaved = max(0, (int) round(($monthsLeft - $exactNewMonths) * 30.44));

        $newCompletion = $goal->target_date
            ? $goal->target_date->copy()->subDays($daysSaved)->toDateString()
            : Carbon::now()->addDays((int) round($exactNewMonths * 30.44))->toDateString();

        return [
            'current_monthly' => $currentPayment,
            'new_monthly' => $newPayment,
            'current_completion' => $currentCompletion,
            'new_completion' => $newCompletion,
            'days_saved' => $daysSaved,
        ];
    }

    public function getMonthsLeft(Goal $goal): int
    {
        if (! $goal->target_date) {
            return 12;
        }

        return $this->monthsUntil($goal->target_date);
    }

    /**
     * Number of monthly payments that fit before the date; a started month counts as a whole one.
     */
    public function monthsUntil(Carbon $targetDate): int
    {
        $months = Carbon::today()->diffInMonths($targetDate->copy()->startOfDay(), false);

        return max(1, (int) ceil($months));
    }

    /**
     * Average monthly contribution over the contribution history.
     * Falls back to equal division of remaining amount over months left.
     */
    public function estimateCurrentMonthlyPayment(Goal $goal): int
    {
        $history = $this->monthlyContributionHistory($goal);

        if ($history === []) {
            return $this->requiredMonthlyPayment(
                $goal->target_amount,
                $goal->current_amount,
                $this->getMonthsLeft($goal),
            );
        }

        return (int) ceil(array_sum($history) / count($history));
    }

    public function monthlyContributionHistory(Goal $goal, int $maxMonths = 12): array
    {
        $firstMonth = $goal->started_at->copy()->startOfMonth()->addMonth();
        $lastMonth = Carbon::today()->startOfMonth()->subMonth();

        if ($firstMonth->gt($lastMonth) || $maxMonths <= 0) {
            return [];
        }

        $windowStart = $lastMonth->copy()->subMonths($maxMonths - 1);

        if ($windowStart->gt($firstMonth)) {
            $firstMonth = $windowStart;
        }

        $totals = [];

        for ($month = $firstMonth->copy(); $month->lte($lastMonth); $month->addMonth()) {
            $totals[$month->format('Y-m')] = 0;
        }

        $contributions = $goal->contributions()
            ->whereBetween('date', [$firstMonth->toDateString(), $lastMonth->copy()->endOfMonth()->toDateString()])
            ->get(['amount', 'date']);

        foreach ($contributions as $contribution) {
            $totals[$contribution->date->format('Y-m')] += $contribution->amount;
        }

        return array_values($totals);
    }

    /**
     * @return array{inflation: float, monthly_payment: int, completion_date: ?string}
     */
    private function buildScenario(
        Goal $goal,
        float $inflation,
        int $monthsLeft,
        int $currentPayment,
    ): array {
        $requiredPayment = $this->requiredMonthlyPaymentWithInflation(
            $goal->target_amount,
            $goal->current_amount,
            $monthsLeft,
            $inflation,
        );

        $completionDate = $this->predictCompletionDate(
            $goal->target_amount,
            $goal->current_amount,
            $currentPayment,
            $inflation,
        );

        return [
            'inflation' => $inflation,
            'monthly_payment' => $requiredPayment,
            'completion_date' => $completionDate?->toDateString(),
        ];
    }
}
