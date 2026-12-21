<?php

namespace App\Contracts;

use App\Models\Goal;
use Illuminate\Support\Carbon;

interface GoalCalculationServiceInterface
{
    public function getCurrentAnnualInflation(): float;

    public function requiredMonthlyPayment(int $targetAmount, int $currentAmount, int $monthsLeft): int;

    public function requiredMonthlyPaymentWithInflation(
        int $targetAmount,
        int $currentAmount,
        int $monthsLeft,
        ?float $annualInflation = null,
    ): int;

    /**
     * @return array{
     *     optimistic: array{inflation: float, monthly_payment: int, completion_date: ?string},
     *     baseline: array{inflation: float, monthly_payment: int, completion_date: ?string},
     *     pessimistic: array{inflation: float, monthly_payment: int, completion_date: ?string},
     * }
     */
    public function buildScenarios(Goal $goal): array;

    /**
     * @return array{
     *     current_monthly: int,
     *     new_monthly: int,
     *     current_completion: ?string,
     *     new_completion: ?string,
     *     days_saved: int,
     * }
     */
    public function whatIf(Goal $goal, int $additionalMonthly): array;

    public function getMonthsLeft(Goal $goal): int;

    public function monthsUntil(Carbon $targetDate): int;

    /**
     * Contribution totals of the full calendar months after the goal's start month,
     * up to the previous month, oldest first. A month without contributions is 0.
     * The start month is left out: the initial amount is stored as a contribution dated started_at.
     *
     * @return list<int>
     */
    public function monthlyContributionHistory(Goal $goal, int $maxMonths = 12): array;

    public function estimateCurrentMonthlyPayment(Goal $goal): int;
}
