<?php

namespace App\Livewire\Transactions;

use App\Contracts\RecurringServiceInterface;
use App\Livewire\Concerns\InteractsWithCurrentUser;
use App\Models\RecurringRule;
use App\Services\SubscriptionService;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.app')]
class RecurringRulesList extends Component
{
    use InteractsWithCurrentUser;

    public ?string $status = null;

    public function pause(int $id, RecurringServiceInterface $recurring): void
    {
        $rule = $this->findRule($id);

        if (! $rule) {
            return;
        }

        $recurring->deactivate($rule);

        $this->status = __('recurring.deactivated');
    }

    public function resume(int $id, RecurringServiceInterface $recurring): void
    {
        $rule = $this->findRule($id);

        if (! $rule) {
            return;
        }

        $recurring->activate($rule);

        $this->status = __('recurring.activated');
    }

    private function findRule(int $id): ?RecurringRule
    {
        return RecurringRule::where('user_id', $this->currentUser()->id)->find($id);
    }

    public function render(): View
    {
        $rules = RecurringRule::where('user_id', $this->currentUser()->id)
            ->with('category')
            ->orderByDesc('is_active')
            ->orderBy('next_run_at')
            ->get();

        return view('livewire.transactions.recurring-rules-list', [
            'rules' => $rules,
            'isPremium' => $this->currentUser()->isPremium(),
            'freeLimit' => SubscriptionService::FREE_MONTHLY_TRANSACTION_LIMIT,
        ]);
    }
}
