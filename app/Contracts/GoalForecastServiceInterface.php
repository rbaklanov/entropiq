<?php

namespace App\Contracts;

use App\Dto\GoalForecast;
use App\Exceptions\GoalForecastUnavailable;
use App\Models\Goal;

interface GoalForecastServiceInterface
{
    /**
     * @throws GoalForecastUnavailable
     */
    public function forecast(Goal $goal, int $additionalMonthly = 0): GoalForecast;
}
