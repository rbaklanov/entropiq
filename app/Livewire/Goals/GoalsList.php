<?php

namespace App\Livewire\Goals;

use App\Contracts\GoalCalculationServiceInterface;
use App\Contracts\SubscriptionServiceInterface;
use App\Enums\GoalStatus;
use App\Livewire\Concerns\InteractsWithCurrentUser;
use App\Models\Goal;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('components.layouts.app')]
class GoalsList extends Component
{
    use InteractsWithCurrentUser;

    #[Url]
    public string $filter = 'active';

    public function setFilter(string $filter): void
    {
        $this->filter = $filter;
    }

    public function deleteGoal(int $id): void
    {
        $goal = Goal::find($id);

        if (! $goal || $goal->user_id !== $this->currentUser()->id) {
            return;
        }

        $goal->delete();
    }

    public function render(): View
    {
        $calc = app(GoalCalculationServiceInterface::class);

        $query = Goal::where('user_id', $this->currentUser()->id)
            ->orderByDesc('created_at');

        if ($this->filter === 'active') {
            $query->where('status', GoalStatus::Active);
        } elseif ($this->filter === 'achieved') {
            $query->where('status', GoalStatus::Achieved);
        }

        $goals = $query->get();

        $goalData = $goals->map(function (Goal $goal) use ($calc) {
            $monthsLeft = $calc->getMonthsLeft($goal);

            return [
                'goal' => $goal,
                'monthly_payment' => $calc->requiredMonthlyPayment(
                    $goal->target_amount,
                    $goal->current_amount,
                    $monthsLeft,
                ),
                'completion_date' => $goal->target_date?->toDateString(),
            ];
        });

        $allGoals = Goal::where('user_id', $this->currentUser()->id)->get();
        $totalTarget = $allGoals->sum('target_amount');
        $totalCurrent = $allGoals->sum('current_amount');
        $overallProgress = $totalTarget > 0
            ? round($totalCurrent / $totalTarget * 100, 1)
            : 0;

        $subscriptionService = app(SubscriptionServiceInterface::class);
        $canCreateGoal = $subscriptionService->canCreateGoal($this->currentUser());

        return view('livewire.goals.goals-list', [
            'goalData' => $goalData,
            'totalTarget' => $totalTarget,
            'totalCurrent' => $totalCurrent,
            'overallProgress' => $overallProgress,
            'hasGoals' => $allGoals->isNotEmpty(),
            'canCreateGoal' => $canCreateGoal,
        ]);
    }
}
