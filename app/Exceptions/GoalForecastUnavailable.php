<?php

namespace App\Exceptions;

use RuntimeException;

class GoalForecastUnavailable extends RuntimeException
{
    public const GOAL_NOT_ACTIVE = 'goal_not_active';

    public const INFLATION_HISTORY_MISSING = 'inflation_history_missing';

    public function __construct(public readonly string $reason)
    {
        parent::__construct("Goal forecast is unavailable: {$reason}");
    }
}
