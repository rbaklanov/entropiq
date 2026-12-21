<?php

namespace App\Contracts;

use App\Models\Goal;
use Illuminate\Support\Carbon;

interface GoalCalculationServiceInterface
{
    /**
     * Below this many full months of contributions the pace is the required payment with inflation.
     */
    public const MIN_CONTRIBUTION_MONTHS = 3;

    public function getCurrentAnnualInflation(): float;

    public function requiredMonthlyPayment(int $targetAmount, int $currentAmount, int $monthsLeft): int;

    public function requiredMonthlyPaymentWithInflation(
        int $targetAmount,
        int $currentAmount,
        int $monthsLeft,
        ?float $annualInflation = null,
    ): int;

    /**
     * How many times prices grow over the given months at the annual rate.
     */
    public function inflationFactor(int $months, float $annualInflation): float;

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

    /**
     * Average of the contribution history from MIN_CONTRIBUTION_MONTHS full months on,
     * otherwise the required payment with inflation.
     */
    public function estimateCurrentMonthlyPayment(Goal $goal): int;

    /**
     * Savings the goal should have by now on a straight line from the initial amount at the start
     * to the target grown with inflation at the deadline. Null without a deadline.
     */
    public function expectedSavedNow(Goal $goal): ?int;
}
