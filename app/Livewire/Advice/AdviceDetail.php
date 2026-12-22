<?php

namespace App\Livewire\Advice;

use App\Contracts\AiAdviceServiceInterface;
use App\Contracts\SubscriptionServiceInterface;
use App\Livewire\Concerns\InteractsWithCurrentUser;
use App\Models\AiAdvice;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.app')]
class AdviceDetail extends Component
{
    use InteractsWithCurrentUser;

    public AiAdvice $advice;

    public bool $locked = false;

    public function mount(AiAdvice $advice): void
    {
        abort_unless($advice->user_id === $this->currentUser()->id, 403);

        $this->advice = $advice;

        $subscriptionService = app(SubscriptionServiceInterface::class);

        if (! $subscriptionService->canViewAdvice($this->currentUser(), $advice)) {
            $this->locked = true;

            return;
        }

        if (! $advice->is_read) {
            $advice->markAsRead();
        }
    }

    public function rate(int $rating): void
    {
        if ($this->locked) {
            return;
        }

        if (! in_array($rating, [AiAdvice::RATING_HELPFUL, AiAdvice::RATING_UNHELPFUL], true)) {
            return;
        }

        $this->advice->update(['rating' => $rating]);
    }

    public function render(AiAdviceServiceInterface $adviceService): View
    {
        return view('livewire.advice.advice-detail', [
            'mutesRule' => ! $this->locked && $adviceService->isMutedBy($this->advice),
        ]);
    }
}
