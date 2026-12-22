<?php

namespace App\Livewire\Advice;

use App\Contracts\SubscriptionServiceInterface;
use App\Livewire\Concerns\InteractsWithCurrentUser;
use App\Models\AiAdvice;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.app')]
class AdviceList extends Component
{
    use InteractsWithCurrentUser;

    public function render(): View
    {
        $user = $this->currentUser();
        $subscriptionService = app(SubscriptionServiceInterface::class);

        $advices = AiAdvice::where('user_id', $user->id)
            ->orderByDesc('generated_at')
            ->get();

        return view('livewire.advice.advice-list', [
            'advices' => $advices,
            'premium' => $subscriptionService->isPremium($user),
            'openAdviceId' => $subscriptionService->openAdviceId($user),
        ]);
    }
}
