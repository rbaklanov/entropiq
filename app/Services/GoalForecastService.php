<?php

namespace App\Services;

use App\Contracts\GoalCalculationServiceInterface;
use App\Contracts\GoalForecastServiceInterface;
use App\Contracts\InflationServiceInterface;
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

    private const INFLATION_WINDOW_MONTHS = 60;

    private const MIN_INFLATION_MONTHS = 12;

    private const MIN_CONTRIBUTION_MONTHS = 3;

    private const INFLATION_BLOCK_MONTHS = 12;

    public function __construct(
        private readonly InflationServiceInterface $inflationService,
        private readonly GoalCalculationServiceInterface $calculationService,
    ) {}

    public function forecast(Goal $goal, int $additionalMonthly = 0): GoalForecast
    {
        if ($goal->status !== GoalStatus::Active) {
            throw new GoalForecastUnavailable(GoalForecastUnavailable::GOAL_NOT_ACTIVE);
        }

        $inflation = $this->inflationService->recentTotalMonthlyIndices(self::INFLATION_WINDOW_MONTHS);

        if (count($inflation['values']) < self::MIN_INFLATION_MONTHS || ! $inflation['from'] || ! $inflation['to']) {
            throw new GoalForecastUnavailable(GoalForecastUnavailable::INFLATION_HISTORY_MISSING);
        }

        $monthsLeft = $this->calculationService->getMonthsLeft($goal);
        $history = $this->calculationService->monthlyContributionHistory($goal);
        $fromHistory = count($history) >= self::MIN_CONTRIBUTION_MONTHS;
        $contributions = $fromHistory
            ? $history
            : [$this->calculationService->requiredMonthlyPaymentWithInflation($goal->target_amount, $goal->current_amount, $monthsLeft)];
        $horizon = min(self::MAX_HORIZON_MONTHS, max(self::MIN_HORIZON_MONTHS, 3 * $monthsLeft));

        $completionMonths = $this->simulate(
            remaining: $goal->remainingAmount(),
            inflationIndices: $this->centeredIndices($inflation['values'], $this->calculationService->getCurrentAnnualInflation()),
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
            averageMonthlyContribution: (int) ceil(array_sum($contributions) / count($contributions)),
            inflationFrom: $inflation['from'],
            inflationTo: $inflation['to'],
        );
    }

    /**
     * Month of reaching the goal in each simulation, sorted, null when not reached within the horizon.
     *
     * Every simulation has its own random stream, so a run with an extra monthly amount sees the same
     * inflation and contributions as the base run and can only reach the goal earlier.
     *
     * @param  list<float>  $inflationIndices
     * @param  list<int>  $contributions
     * @return list<?int>
     */
    private function simulate(
        int $remaining,
        array $inflationIndices,
        array $contributions,
        int $additionalMonthly,
        int $horizon,
        int $seed,
    ): array {
        if ($remaining <= 0) {
            return array_fill(0, self::SIMULATIONS, 0);
        }

        if (max($contributions) + $additionalMonthly <= 0) {
            return array_fill(0, self::SIMULATIONS, null);
        }

        $inflationCount = count($inflationIndices);
        $lastContribution = count($contributions) - 1;
        $reached = [];
        $notReached = 0;

        for ($simulation = 0; $simulation < self::SIMULATIONS; $simulation++) {
            $randomizer = new Randomizer(new Mt19937($seed + $simulation));
            $inflationPosition = 0;
            $need = (float) $remaining;
            $saved = 0;
            $month = null;

            for ($current = 1; $current <= $horizon; $current++) {
                if (($current - 1) % self::INFLATION_BLOCK_MONTHS === 0) {
                    $inflationPosition = $randomizer->getInt(0, $inflationCount - 1);
                }

                $need *= $inflationIndices[$inflationPosition];
                $inflationPosition = ($inflationPosition + 1) % $inflationCount;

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
     */
    private function hasUpcomingTargetDate(Goal $goal): bool
    {
        if (! $goal->target_date) {
            return false;
        }

        return $goal->target_date->copy()->startOfDay()->gt(Carbon::today());
    }

    /**
     * Rescales the history so its average annual rate equals the current one.
     *
     * The required contribution with inflation is planned on the current annual rate, so the
     * simulation keeps that level and takes only the spread from the history.
     *
     * @param  list<float>  $indices
     * @return list<float>
     */
    private function centeredIndices(array $indices, float $annualInflation): array
    {
        $historyMonthlyLog = array_sum(array_map(log(...), $indices)) / count($indices);
        $factor = exp(log(1 + $annualInflation) / 12 - $historyMonthlyLog);

        return array_map(fn (float $index): float => $index * $factor, $indices);
    }

    private function seed(Goal $goal): int
    {
        return crc32("{$goal->id}|".Carbon::today()->toDateString());
    }
}
