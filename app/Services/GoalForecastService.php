<?php

namespace App\Services;

use App\Contracts\GoalCalculationServiceInterface;
use App\Contracts\GoalForecastServiceInterface;
use App\Contracts\InflationPathServiceInterface;
use App\Dto\GoalForecast;
use App\Enums\GoalStatus;
use App\Exceptions\GoalForecastUnavailable;
use App\Models\Goal;
use Illuminate\Support\Carbon;
use Random\Engine\Mt19937;
use Random\Randomizer;

class GoalForecastService implements GoalForecastServiceInterface
{
    public const SIMULATIONS = 2000;

    private const MIN_HORIZON_MONTHS = 120;

    private const MAX_HORIZON_MONTHS = 600;

    public function __construct(
        private readonly InflationPathServiceInterface $inflationPaths,
        private readonly GoalCalculationServiceInterface $calculationService,
    ) {}

    public function forecast(Goal $goal, int $additionalMonthly = 0): GoalForecast
    {
        if ($goal->status !== GoalStatus::Active) {
            throw new GoalForecastUnavailable(GoalForecastUnavailable::GOAL_NOT_ACTIVE);
        }

        $inflation = $this->inflationPaths->history();
        $monthsLeft = $this->calculationService->getMonthsLeft($goal);
        $history = $this->calculationService->monthlyContributionHistory($goal);
        $averageContribution = $this->calculationService->estimateCurrentMonthlyPayment($goal);
        $fromHistory = count($history) >= GoalCalculationServiceInterface::MIN_CONTRIBUTION_MONTHS;
        $contributions = $fromHistory ? $history : [$averageContribution];
        $horizon = min(self::MAX_HORIZON_MONTHS, max(self::MIN_HORIZON_MONTHS, 3 * $monthsLeft));

        $completionMonths = $this->simulate(
            targetAmount: $goal->target_amount,
            currentAmount: $goal->current_amount,
            inflationIndices: $inflation['values'],
            contributions: $contributions,
            additionalMonthly: $additionalMonthly,
            horizon: $horizon,
            seed: $this->seed($goal),
        );

        $targetMonth = $this->hasUpcomingTargetDate($goal)
            ? $this->calculationService->monthsUntil($goal->target_date)
            : null;

        return new GoalForecast(
            probabilityByTargetDate: $targetMonth === null ? null : $this->shareReachedBy($completionMonths, $targetMonth),
            completionP10: $this->percentileDate($completionMonths, 0.10),
            completionP50: $this->percentileDate($completionMonths, 0.50),
            completionP90: $this->percentileDate($completionMonths, 0.90),
            reachedWithinHorizon: $this->shareReachedBy($completionMonths, $horizon),
            additionalMonthly: $additionalMonthly,
            simulations: self::SIMULATIONS,
            horizonMonths: $horizon,
            contributionSource: $fromHistory ? GoalForecast::SOURCE_HISTORY : GoalForecast::SOURCE_PLAN,
            contributionMonths: count($history),
            averageMonthlyContribution: $averageContribution,
            inflationFrom: $inflation['from'],
            inflationTo: $inflation['to'],
        );
    }

    /**
     * Month of reaching the goal in each simulation, sorted, null when not reached within the horizon.
     *
     * The whole target grows with prices and the savings, the initial amount included, do not.
     * Every simulation has its own random stream, so a run with an extra monthly amount sees the same
     * inflation and contributions as the base run and can only reach the goal earlier.
     *
     * @param  list<float>  $inflationIndices
     * @param  non-empty-list<int>  $contributions
     * @return list<?int>
     */
    private function simulate(
        int $targetAmount,
        int $currentAmount,
        array $inflationIndices,
        array $contributions,
        int $additionalMonthly,
        int $horizon,
        int $seed,
    ): array {
        if ($currentAmount >= $targetAmount) {
            return array_fill(0, self::SIMULATIONS, 0);
        }

        if (max($contributions) + $additionalMonthly <= 0) {
            return array_fill(0, self::SIMULATIONS, null);
        }

        $blocks = $this->inflationPaths->blocks($inflationIndices);
        $lastBlock = count($blocks) - 1;
        $lastContribution = count($contributions) - 1;
        $reached = [];
        $notReached = 0;

        for ($simulation = 0; $simulation < self::SIMULATIONS; $simulation++) {
            $randomizer = new Randomizer(new Mt19937($seed + $simulation));
            $block = [];
            $need = (float) $targetAmount;
            $saved = $currentAmount;
            $month = null;

            for ($current = 1; $current <= $horizon; $current++) {
                $blockOffset = ($current - 1) % InflationPathServiceInterface::BLOCK_MONTHS;

                if ($blockOffset === 0) {
                    $block = $blocks[$randomizer->getInt(0, $lastBlock)];
                }

                $need *= $block[$blockOffset];

                $contribution = $lastContribution === 0
                    ? $contributions[0]
                    : $contributions[$randomizer->getInt(0, $lastContribution)];
                $saved += $contribution + $additionalMonthly;

                if ($saved >= $need) {
                    $month = $current;

                    break;
                }
            }

            if ($month === null) {
                $notReached++;

                continue;
            }

            $reached[] = $month;
        }

        sort($reached);

        return [...$reached, ...array_fill(0, $notReached, null)];
    }

    /**
     * @param  list<?int>  $completionMonths
     */
    private function shareReachedBy(array $completionMonths, int $month): float
    {
        $reached = count(array_filter($completionMonths, fn (?int $value) => $value !== null && $value <= $month));

        return round($reached / count($completionMonths), 2);
    }

    /**
     * @param  list<?int>  $completionMonths
     */
    private function percentileDate(array $completionMonths, float $percentile): ?Carbon
    {
        $index = max(0, (int) ceil($percentile * count($completionMonths)) - 1);
        $month = $completionMonths[$index];

        if ($month === null) {
            return null;
        }

        return Carbon::today()->startOfMonth()->addMonths($month);
    }

    /**
     * A deadline of today or earlier cannot be met by a future monthly contribution,
     * and monthsUntil() would still count it as one month away.
     *
     * @phpstan-assert-if-true !null $goal->target_date
     */
    private function hasUpcomingTargetDate(Goal $goal): bool
    {
        if (! $goal->target_date) {
            return false;
        }

        return $goal->target_date->copy()->startOfDay()->gt(Carbon::today());
    }

    private function seed(Goal $goal): int
    {
        return crc32("{$goal->id}|".Carbon::today()->toDateString());
    }
}
