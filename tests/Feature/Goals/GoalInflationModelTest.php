<?php

use App\Contracts\GoalCalculationServiceInterface;
use App\Models\CpiValue;
use App\Models\Goal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-21 10:00:00');
    seedTotalCpiHistory(36, [100.2, 100.9, 100.5, 101.4, 100.1, 100.7, 100.3, 101.1, 99.9, 100.6, 100.4, 101.8, 100.2, 100.5]);
});

function inflationModelUser(bool $premium = true): User
{
    $factory = $premium ? User::factory()->premium() : User::factory();

    return $factory->onboarded()->create(['phone_verified_at' => now()]);
}

function inflationModelRubles(int $cents): string
{
    return number_format($cents / 100, 0, '.', ' ').' ₽';
}

describe('payment for 80% confidence', function () {
    it('shows the pessimistic scenario payment to a premium user', function () {
        $user = inflationModelUser();
        $goal = Goal::factory()->for($user)->create([
            'target_amount' => 50000000,
            'current_amount' => 5000000,
            'started_at' => '2026-12-01',
            'target_date' => '2029-12-21',
        ]);
        $scenarios = app(GoalCalculationServiceInterface::class)->buildScenarios($goal);

        $this->actingAs($user)
            ->get(route('goals.show', $goal))
            ->assertOk()
            ->assertSee(__('goals.forecast_confident', ['amount' => inflationModelRubles($scenarios['pessimistic']['monthly_payment'])]))
            ->assertSee(__('goals.forecast_confident_hint'));
    });

    it('is hidden from a free user', function () {
        $user = inflationModelUser(premium: false);
        $goal = Goal::factory()->for($user)->create(['target_date' => '2029-12-21']);

        $this->actingAs($user)
            ->get(route('goals.show', $goal))
            ->assertOk()
            ->assertDontSee(__('goals.forecast_confident_hint'));
    });

    it('is hidden without a deadline or with a deadline within a year', function (?string $targetDate) {
        $user = inflationModelUser();
        $goal = Goal::factory()->for($user)->create([
            'target_amount' => 50000000,
            'current_amount' => 0,
            'started_at' => '2026-12-01',
            'target_date' => $targetDate,
        ]);

        $this->actingAs($user)
            ->get(route('goals.show', $goal))
            ->assertOk()
            ->assertSee(__('goals.scenario_pessimistic'))
            ->assertDontSee(__('goals.forecast_confident_hint'));
    })->with(['no deadline' => null, 'six months' => '2027-06-21']);
});

describe('scenarios on the goal page', function () {
    it('are hidden without a year of inflation history', function () {
        CpiValue::query()->delete();
        $user = inflationModelUser();
        $goal = Goal::factory()->for($user)->create(['target_date' => '2029-12-21']);

        $this->actingAs($user)
            ->get(route('goals.show', $goal))
            ->assertOk()
            ->assertDontSee(__('goals.scenario_pessimistic'));
    });
});

describe('pace', function () {
    it('falls behind when the plan ignores inflation', function () {
        $user = inflationModelUser(premium: false);
        $goal = Goal::factory()->for($user)->create([
            'target_amount' => 24000000,
            'current_amount' => 14000000,
            'started_at' => '2025-10-21',
            'target_date' => '2027-10-21',
        ]);

        $this->actingAs($user)
            ->get(route('goals.show', $goal))
            ->assertOk()
            ->assertSee(__('goals.pace_behind'))
            ->assertDontSee(__('goals.pace_on_track'));
    });

    it('is on track when the plan follows inflation', function () {
        $user = inflationModelUser(premium: false);
        $payment = app(GoalCalculationServiceInterface::class)->requiredMonthlyPaymentWithInflation(24000000, 0, 24);
        $goal = Goal::factory()->for($user)->create([
            'target_amount' => 24000000,
            'current_amount' => 14 * $payment,
            'started_at' => '2025-10-21',
            'target_date' => '2027-10-21',
        ]);

        $this->actingAs($user)
            ->get(route('goals.show', $goal))
            ->assertOk()
            ->assertSee(__('goals.pace_on_track'));
    });
});

describe('what if', function () {
    it('names the new month at the current pace with an extra amount', function () {
        $user = inflationModelUser();
        $goal = Goal::factory()->for($user)->create([
            'target_amount' => 3000000,
            'current_amount' => 1500000,
            'started_at' => '2026-12-01',
            'target_date' => '2028-12-21',
        ]);
        $whatIf = app(GoalCalculationServiceInterface::class)->whatIf($goal, 500000);

        expect($whatIf['days_saved'])->toBeGreaterThan(0);

        $this->actingAs($user)
            ->get(route('goals.show', $goal))
            ->assertOk()
            ->assertSee(Carbon::parse($whatIf['new_completion'])->translatedFormat('M Y'));
    });
});
