<?php

namespace App\Services;

use App\Contracts\GoalCalculationServiceInterface;
use App\Contracts\InflationPathServiceInterface;
use App\Contracts\InflationServiceInterface;
use App\Models\Goal;
use Illuminate\Support\Carbon;

class GoalCalculationService implements GoalCalculationServiceInterface
{
    private const MONTHS_HARD_LIMIT = 1200;

    private const SCENARIO_MIN_HORIZON_MONTHS = 12;

    private ?float $cachedCurrentCpi = null;

    public function __construct(
        private readonly InflationServiceInterface $inflationService,
        private readonly InflationPathServiceInterface $inflationPaths,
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
     * Required monthly payment when the whole target grows with prices and the savings do not.
     *
     * PMT = (target × F(n) − current) / n
     */
    public function requiredMonthlyPaymentWithInflation(
        int $targetAmount,
        int $currentAmount,
        int $monthsLeft,
        ?float $annualInflation = null,
    ): int {
        $annualInflation ??= $this->getCurrentAnnualInflation();

        if ($currentAmount >= $targetAmount || $monthsLeft <= 0) {
            return 0;
        }

        $shortfall = $targetAmount * $this->inflationFactor($monthsLeft, $annualInflation) - $currentAmount;

        return (int) ceil(max(0.0, $shortfall) / $monthsLeft);
    }

    public function inflationFactor(int $months, float $annualInflation): float
    {
        return pow(1 + $annualInflation, $months / 12);
    }

    /**
     * Completion month counted from the first day of the current month, as the forecast percentiles are.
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

        return Carbon::today()->startOfMonth()->addMonths($months);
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

        if ($currentAmount >= $targetAmount) {
            return 0;
        }

        if ($monthlyPayment <= 0) {
            return null;
        }

        for ($months = 1; $months <= self::MONTHS_HARD_LIMIT; $months++) {
            $need = $targetAmount * $this->inflationFactor($months, $annualInflation);

            if ($this->savedAfter($currentAmount, $monthlyPayment, $months) >= $need) {
                return $months;
            }
        }

        return null;
    }

    /**
     * Three scenarios: the 20% and 80% quantiles of simulated inflation around the current annual rate.
     *
     * The quantile rates are taken over at least a year, so a short deadline does not annualize
     * one or two seasonal months.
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
        $quantileMonths = max($monthsLeft, self::SCENARIO_MIN_HORIZON_MONTHS);
        $optimistic = $this->quantileAnnualRate(0.2, $quantileMonths);
        $pessimistic = $this->quantileAnnualRate(0.8, $quantileMonths);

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
        $annualInflation = $this->getCurrentAnnualInflation();
        $currentPayment = $this->estimateCurrentMonthlyPayment($goal);
        $newPayment = $currentPayment + $additionalMonthly;
        $currentCompletion = $this->predictCompletionDate($goal->target_amount, $goal->current_amount, $currentPayment, $annualInflation);
        $newCompletion = $this->predictCompletionDate($goal->target_amount, $goal->current_amount, $newPayment, $annualInflation);
        $daysSaved = $currentCompletion && $newCompletion
            ? max(0, (int) $newCompletion->diffInDays($currentCompletion))
            : 0;

        return [
            'current_monthly' => $currentPayment,
            'new_monthly' => $newPayment,
            'current_completion' => $currentCompletion?->toDateString(),
            'new_completion' => $newCompletion?->toDateString(),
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

    public function estimateCurrentMonthlyPayment(Goal $goal): int
    {
        $history = $this->monthlyContributionHistory($goal);

        if (count($history) < self::MIN_CONTRIBUTION_MONTHS) {
            return $this->requiredMonthlyPaymentWithInflation(
                $goal->target_amount,
                $goal->current_amount,
                $this->getMonthsLeft($goal),
            );
        }

        return (int) ceil(array_sum($history) / count($history));
    }

    public function expectedSavedNow(Goal $goal): ?int
    {
        if (! $goal->target_date) {
            return null;
        }

        $plannedMonths = max(1, (int) floor($goal->started_at->diffInMonths($goal->target_date)));
        $elapsedMonths = min($plannedMonths, max(0, (int) floor($goal->started_at->diffInMonths(Carbon::now()))));
        $initialAmount = (int) $goal->contributions()
            ->whereDate('date', $goal->started_at->toDateString())
            ->sum('amount');
        $plannedTotal = $goal->target_amount * $this->inflationFactor($plannedMonths, $this->getCurrentAnnualInflation());

        return (int) round($initialAmount + ($plannedTotal - $initialAmount) * $elapsedMonths / $plannedMonths);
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
     * Savings after the given months of equal payments. Deposits earn nothing for now:
     * an interest rate of the goal would change only this.
     */
    private function savedAfter(int $currentAmount, int $monthlyPayment, int $months): float
    {
        return $currentAmount + $monthlyPayment * $months;
    }

    private function quantileAnnualRate(float $percentile, int $months): float
    {
        $months = min($months, InflationPathServiceInterface::QUANTILE_MONTHS);

        return pow($this->inflationPaths->quantileFactor($percentile, $months), 12 / $months) - 1;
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
