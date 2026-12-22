<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class OnboardingController extends Controller
{
    private const TOTAL_STEPS = 3;

    private const ALLOWED_REDIRECTS = [
        'goals.create',
        'transactions.create',
    ];

    public function step(Request $request, int $step): View|RedirectResponse
    {
        if ($this->currentUser($request)->hasCompletedOnboarding()) {
            return redirect()->route('dashboard');
        }

        $step = max(1, min($step, self::TOTAL_STEPS));

        return view("pages.app.onboarding.step{$step}", [
            'step' => $step,
            'totalSteps' => self::TOTAL_STEPS,
        ]);
    }

    public function complete(Request $request): RedirectResponse
    {
        $this->markCompleted($this->currentUser($request));

        $redirect = $request->input('redirect');

        if ($redirect && in_array($redirect, self::ALLOWED_REDIRECTS, true)) {
            return redirect()->route($redirect);
        }

        return redirect()->route('dashboard');
    }

    public function skip(Request $request): RedirectResponse
    {
        $this->markCompleted($this->currentUser($request));

        return redirect()->route('dashboard');
    }

    private function markCompleted(User $user): void
    {
        if (! $user->hasCompletedOnboarding()) {
            $user->update(['onboarding_completed_at' => now()]);
        }
    }
}
