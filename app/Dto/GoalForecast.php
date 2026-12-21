<?php

namespace App\Dto;

use Illuminate\Support\Carbon;

final readonly class GoalForecast
{
    public const SOURCE_HISTORY = 'history';

    public const SOURCE_PLAN = 'plan';

    public function __construct(
        public ?float $probabilityByTargetDate,
        public ?Carbon $completionP10,
        public ?Carbon $completionP50,
        public ?Carbon $completionP90,
        public float $reachedWithinHorizon,
        public int $additionalMonthly,
        public int $simulations,
        public int $horizonMonths,
        public string $contributionSource,
        public int $contributionMonths,
        public int $averageMonthlyContribution,
        public Carbon $inflationFrom,
        public Carbon $inflationTo,
    ) {}

    /**
     * @return array{
     *     probability_by_target_date: ?float,
     *     completion_p10: ?string,
     *     completion_p50: ?string,
     *     completion_p90: ?string,
     *     reached_within_horizon: float,
     *     additional_monthly: int,
     *     simulations: int,
     *     horizon_months: int,
     *     contribution_source: string,
     *     contribution_months: int,
     *     average_monthly_contribution: int,
     *     inflation_from: string,
     *     inflation_to: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'probability_by_target_date' => $this->probabilityByTargetDate,
            'completion_p10' => $this->completionP10?->toDateString(),
            'completion_p50' => $this->completionP50?->toDateString(),
            'completion_p90' => $this->completionP90?->toDateString(),
            'reached_within_horizon' => $this->reachedWithinHorizon,
            'additional_monthly' => $this->additionalMonthly,
            'simulations' => $this->simulations,
            'horizon_months' => $this->horizonMonths,
            'contribution_source' => $this->contributionSource,
            'contribution_months' => $this->contributionMonths,
            'average_monthly_contribution' => $this->averageMonthlyContribution,
            'inflation_from' => $this->inflationFrom->toDateString(),
            'inflation_to' => $this->inflationTo->toDateString(),
        ];
    }
}
