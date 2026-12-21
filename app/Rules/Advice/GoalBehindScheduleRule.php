<?php

namespace App\Rules\Advice;

use App\Contracts\AdviceRuleInterface;
use App\Contracts\GoalCalculationServiceInterface;
use App\Dto\AdvicePayload;
use App\Enums\GoalStatus;
use App\Models\Goal;
use App\Models\User;

class GoalBehindScheduleRule implements AdviceRuleInterface
{
    private const LAG_THRESHOLD = 0.10;

    public function __construct(
        private readonly GoalCalculationServiceInterface $calculationService,
    ) {}

    public function evaluate(User $user): ?AdvicePayload
    {
        $goals = Goal::where('user_id', $user->id)
            ->where('status', GoalStatus::Active)
            ->whereNotNull('target_date')
            ->where('target_amount', '>', 0)
            ->get();

        $worstGoal = null;
        $worstExpected = 0;
        $worstLag = 0.0;

        foreach ($goals as $goal) {
            $expected = $this->calculationService->expectedSavedNow($goal);

            if ($expected === null) {
                continue;
            }

            $lag = ($expected - $goal->current_amount) / $goal->target_amount;

            if ($lag > $worstLag) {
                $worstLag = $lag;
                $worstExpected = $expected;
                $worstGoal = $goal;
            }
        }

        if (! $worstGoal || $worstLag < self::LAG_THRESHOLD) {
            return null;
        }

        $expectedPercent = (int) round($worstExpected / $worstGoal->target_amount * 100);
        $actualPercent = (int) round($worstGoal->progressPercent());
        $lagPercent = (int) round($worstLag * 100);

        return new AdvicePayload(
            ruleKey: 'goal_behind_schedule',
            title: "Цель «{$worstGoal->name}» отстаёт от плана",
            body: "Ожидаемый прогресс: {$expectedPercent}%, фактический: {$actualPercent}% (отставание {$lagPercent}%). Рассмотрите увеличение ежемесячных взносов.",
            basisData: [
                'rule' => 'goal_behind_schedule',
                'goal_id' => $worstGoal->id,
                'goal_name' => $worstGoal->name,
                'expected_percent' => $expectedPercent,
                'actual_percent' => $actualPercent,
                'lag_percent' => $lagPercent,
            ],
        );
    }
}
