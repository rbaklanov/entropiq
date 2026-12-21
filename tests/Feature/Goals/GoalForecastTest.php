<?php

use App\Contracts\GoalForecastServiceInterface;
use App\Enums\GoalStatus;
use App\Models\CpiValue;
use App\Models\Goal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-21 10:00:00');

    $pattern = [100.2, 100.9, 100.5, 101.4, 100.1, 100.7];
    $period = Carbon::create(2024, 12, 1);

    foreach (range(0, 23) as $i) {
        CpiValue::create([
            'period' => $period->copy()->addMonths($i),
            'category_code' => 'TOTAL',
            'value' => $pattern[$i % count($pattern)],
            'source' => 'test',
        ]);
    }
});

function forecastGoal(User $user, array $attributes = []): Goal
{
    $goal = Goal::factory()->for($user)->create([
        'name' => 'Отпуск',
        'target_amount' => 2400000,
        'current_amount' => 750000,
        'started_at' => '2026-05-01',
        'target_date' => '2027-12-01',
        ...$attributes,
    ]);

    foreach ([0, 300000, 0, 250000, 0, 200000] as $i => $amount) {
        if ($amount > 0) {
            $goal->contributions()->create([
                'amount' => $amount,
                'date' => Carbon::create(2026, 6, 10)->addMonths($i)->toDateString(),
            ]);
        }
    }

    return $goal;
}

function forecastWebUser(bool $premium): User
{
    $factory = $premium ? User::factory()->premium() : User::factory();

    return $factory->onboarded()->create(['phone_verified_at' => now()]);
}

function forecastApiHeaders(User $user): array
{
    return [
        'Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken,
        'Accept' => 'application/json',
    ];
}

describe('goal page', function () {
    it('shows the probability to a premium user', function () {
        $user = forecastWebUser(premium: true);
        $goal = forecastGoal($user);
        $forecast = app(GoalForecastServiceInterface::class)->forecast($goal);
        $percent = (int) round($forecast->probabilityByTargetDate * 100);

        $this->actingAs($user)
            ->get(route('goals.show', $goal))
            ->assertOk()
            ->assertSee('data-testid="goal-forecast"', false)
            ->assertSee(__('goals.forecast_title'))
            ->assertSee("{$percent}%")
            ->assertSee(__('goals.forecast_source_history', ['months' => 6]))
            ->assertSee('data-testid="what-if-probability"', false);
    });

    it('says the deadline has come instead of a probability', function () {
        $user = forecastWebUser(premium: true);
        $goal = forecastGoal($user, ['target_date' => '2026-12-21']);

        $this->actingAs($user)
            ->get(route('goals.show', $goal))
            ->assertOk()
            ->assertSee(__('goals.forecast_deadline_passed', ['date' => $goal->target_date->translatedFormat('d M Y')]))
            ->assertSee(__('goals.forecast_title'))
            ->assertDontSee('data-testid="what-if-probability"', false);
    });

    it('locks the probability for a free user', function () {
        $user = forecastWebUser(premium: false);
        $goal = forecastGoal($user);

        $this->mock(GoalForecastServiceInterface::class)->shouldNotReceive('forecast');

        $this->actingAs($user)
            ->get(route('goals.show', $goal))
            ->assertOk()
            ->assertSee(__('goals.forecast_title'))
            ->assertDontSee('data-testid="goal-forecast"', false);
    });

    it('hides the probability for an achieved goal', function () {
        $user = forecastWebUser(premium: true);
        $goal = forecastGoal($user, ['status' => GoalStatus::Achieved, 'current_amount' => 2400000]);

        $this->actingAs($user)
            ->get(route('goals.show', $goal))
            ->assertOk()
            ->assertDontSee(__('goals.forecast_title'));
    });

    it('hides the probability without inflation history', function () {
        CpiValue::query()->delete();
        $user = forecastWebUser(premium: true);
        $goal = forecastGoal($user);

        $this->actingAs($user)
            ->get(route('goals.show', $goal))
            ->assertOk()
            ->assertDontSee('data-testid="goal-forecast"', false);
    });
});

describe('GET /api/v1/goals/{id}/forecast', function () {
    it('returns the forecast to a premium user', function () {
        $user = forecastWebUser(premium: true);
        $goal = forecastGoal($user);

        $response = $this->withHeaders(forecastApiHeaders($user))
            ->getJson("/api/v1/goals/{$goal->id}/forecast")
            ->assertOk()
            ->assertJsonStructure(['data' => [
                'probability_by_target_date',
                'completion_p10',
                'completion_p50',
                'completion_p90',
                'reached_within_horizon',
                'additional_monthly',
                'simulations',
                'horizon_months',
                'contribution_source',
                'contribution_months',
                'inflation_from',
                'inflation_to',
            ]])
            ->assertJsonPath('data.contribution_source', 'history')
            ->assertJsonPath('data.contribution_months', 6)
            ->assertJsonPath('data.simulations', 2000)
            ->assertJsonPath('data.additional_monthly', 0)
            ->assertJsonPath('data.inflation_from', '2024-12-01')
            ->assertJsonPath('data.inflation_to', '2026-11-01')
            ->json('data');

        expect($response['probability_by_target_date'])->toBeFloat()->toBeBetween(0, 1)
            ->and($response['reached_within_horizon'])->toBeFloat()
            ->and($response['completion_p50'])->toMatch('/^\d{4}-\d{2}-01$/');
    });

    it('takes the extra monthly amount into account', function () {
        $user = forecastWebUser(premium: true);
        $goal = forecastGoal($user);
        $headers = forecastApiHeaders($user);

        $base = $this->withHeaders($headers)->getJson("/api/v1/goals/{$goal->id}/forecast")->json('data');
        $extra = $this->withHeaders($headers)
            ->getJson("/api/v1/goals/{$goal->id}/forecast?additional_monthly=200000")
            ->assertOk()
            ->assertJsonPath('data.additional_monthly', 200000)
            ->json('data');

        expect($extra['probability_by_target_date'])->toBeGreaterThanOrEqual($base['probability_by_target_date']);
    });

    it('keeps whole shares as floats', function () {
        $user = forecastWebUser(premium: true);
        $goal = forecastGoal($user, ['target_date' => '2027-01-21']);

        $body = $this->withHeaders(forecastApiHeaders($user))
            ->getJson("/api/v1/goals/{$goal->id}/forecast")
            ->assertOk()
            ->getContent();

        expect($body)->toContain('"probability_by_target_date":0.0')
            ->and($body)->toContain('"reached_within_horizon":1.0');
    });

    it('is premium only', function () {
        $user = forecastWebUser(premium: false);
        $goal = forecastGoal($user);

        $this->withHeaders(forecastApiHeaders($user))
            ->getJson("/api/v1/goals/{$goal->id}/forecast")
            ->assertForbidden()
            ->assertJsonStructure(['message', 'upgrade_url']);
    });

    it('forbids other users goal', function () {
        $user = forecastWebUser(premium: true);
        $goal = forecastGoal(User::factory()->create());

        $this->withHeaders(forecastApiHeaders($user))
            ->getJson("/api/v1/goals/{$goal->id}/forecast")
            ->assertForbidden();
    });

    it('validates the extra monthly amount', function (string $value) {
        $user = forecastWebUser(premium: true);
        $goal = forecastGoal($user);

        $this->withHeaders(forecastApiHeaders($user))
            ->getJson("/api/v1/goals/{$goal->id}/forecast?additional_monthly={$value}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('additional_monthly');
    })->with(['-1', 'abc', '100000001']);

    it('refuses a goal that is not active', function () {
        $user = forecastWebUser(premium: true);
        $goal = forecastGoal($user, ['status' => GoalStatus::Cancelled]);

        $this->withHeaders(forecastApiHeaders($user))
            ->getJson("/api/v1/goals/{$goal->id}/forecast")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'goal_not_active')
            ->assertJsonPath('message', __('goals.forecast_unavailable.goal_not_active'));
    });

    it('refuses without inflation history', function () {
        CpiValue::query()->delete();
        $user = forecastWebUser(premium: true);
        $goal = forecastGoal($user);

        $this->withHeaders(forecastApiHeaders($user))
            ->getJson("/api/v1/goals/{$goal->id}/forecast")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'inflation_history_missing');
    });
});
