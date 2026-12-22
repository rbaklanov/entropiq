<?php

use App\Contracts\GoalForecastServiceInterface;
use App\Dto\GoalForecast;
use App\Enums\GoalStatus;
use App\Exceptions\GoalForecastUnavailable;
use App\Models\CpiValue;
use App\Models\Goal;
use App\Models\User;
use App\Services\GoalCalculationService;
use App\Services\GoalForecastService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

mutates(GoalForecastService::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-21 10:00:00');
    $this->service = app(GoalForecastServiceInterface::class);
    $this->user = User::factory()->create();
});

/**
 * @param  list<float>  $values
 */
function seedForecastCpi(array $values): void
{
    $period = Carbon::create(2026, 11, 1)->subMonths(count($values) - 1);

    foreach ($values as $value) {
        CpiValue::create([
            'period' => $period->copy(),
            'category_code' => 'TOTAL',
            'value' => $value,
            'source' => 'test',
        ]);

        $period->addMonth();
    }
}

function seedVaryingForecastCpi(int $months = 36): void
{
    $pattern = [100.2, 100.9, 100.5, 101.4, 100.1, 100.7];

    seedForecastCpi(array_map(fn (int $i) => $pattern[$i % count($pattern)], range(0, $months - 1)));
}

/**
 * @param  list<int>  $monthlyAmounts
 */
function addMonthlyContributions(Goal $goal, array $monthlyAmounts): void
{
    $month = Carbon::create(2026, 11, 10)->subMonths(count($monthlyAmounts) - 1);

    foreach ($monthlyAmounts as $amount) {
        if ($amount > 0) {
            $goal->contributions()->create(['amount' => $amount, 'date' => $month->toDateString()]);
        }

        $month->addMonth();
    }
}

describe('forecast', function () {
    it('matches the deterministic forecast for constant inflation and plan payment', function () {
        seedForecastCpi(array_fill(0, 24, 100.75));
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 2400000,
            'current_amount' => 0,
            'started_at' => '2026-12-01',
            'target_date' => '2028-12-21',
        ]);
        $calculator = app(GoalCalculationService::class);
        $payment = $calculator->requiredMonthlyPaymentWithInflation(2400000, 0, $calculator->getMonthsLeft($goal));
        $expectedMonths = $calculator->predictCompletionMonths(2400000, 0, $payment, pow(1.0075, 12) - 1);

        $forecast = $this->service->forecast($goal);

        expect($forecast->contributionSource)->toBe(GoalForecast::SOURCE_PLAN)
            ->and($forecast->averageMonthlyContribution)->toBe($payment)
            ->and($forecast->probabilityByTargetDate)->toBe(1.0)
            ->and($forecast->completionP10)->toEqual($forecast->completionP90)
            ->and(Carbon::today()->startOfMonth()->diffInMonths($forecast->completionP50))
            ->toEqualWithDelta($expectedMonths, 1);
    });

    it('is reproducible within a day and changes the next day', function () {
        seedVaryingForecastCpi();
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 2400000,
            'current_amount' => 0,
            'started_at' => '2026-05-01',
            'target_date' => '2027-12-01',
        ]);
        addMonthlyContributions($goal, [0, 300000, 0, 250000, 0, 200000]);

        $first = $this->service->forecast($goal)->toArray();
        $second = $this->service->forecast($goal)->toArray();

        expect($second)->toBe($first);

        Carbon::setTestNow('2026-12-22 10:00:00');

        expect($this->service->forecast($goal)->toArray())->not->toBe($first);
    });

    it('is certain with a payment enough for the target date', function () {
        seedVaryingForecastCpi();
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 1200000,
            'current_amount' => 0,
            'started_at' => '2026-08-01',
            'target_date' => '2027-12-01',
        ]);
        addMonthlyContributions($goal, [500000, 500000, 500000]);

        $forecast = $this->service->forecast($goal);

        expect($forecast->probabilityByTargetDate)->toBe(1.0)
            ->and($forecast->reachedWithinHorizon)->toBe(1.0);
    });

    it('never reaches the goal without contributions', function () {
        seedVaryingForecastCpi();
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 1200000,
            'current_amount' => 0,
            'started_at' => '2026-05-01',
            'target_date' => '2027-12-01',
        ]);
        addMonthlyContributions($goal, [0, 0, 0, 0]);

        $forecast = $this->service->forecast($goal);

        expect($forecast->contributionSource)->toBe(GoalForecast::SOURCE_HISTORY)
            ->and($forecast->probabilityByTargetDate)->toBe(0.0)
            ->and($forecast->reachedWithinHorizon)->toBe(0.0)
            ->and($forecast->completionP10)->toBeNull()
            ->and($forecast->completionP50)->toBeNull()
            ->and($forecast->completionP90)->toBeNull();
    });

    it('uses the plan below three months of history and the history from three', function (int $months, string $source) {
        seedVaryingForecastCpi();
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 1200000,
            'current_amount' => 0,
            'started_at' => Carbon::create(2026, 11, 1)->subMonths($months)->toDateString(),
            'target_date' => '2027-12-01',
        ]);

        $forecast = $this->service->forecast($goal);

        expect($forecast->contributionSource)->toBe($source)
            ->and($forecast->contributionMonths)->toBe($months)
            ->and($forecast->averageMonthlyContribution)->toBe($source === GoalForecast::SOURCE_PLAN
                ? app(GoalCalculationService::class)->requiredMonthlyPaymentWithInflation(1200000, 0, 12)
                : 0);
    })->with([
        'two months' => [2, GoalForecast::SOURCE_PLAN],
        'three months' => [3, GoalForecast::SOURCE_HISTORY],
    ]);

    it('keeps a long plan near even odds when older inflation was higher', function () {
        $older = array_map(fn (int $i) => round(100.9 + 0.5 * sin($i * 1.7) + 0.3 * cos($i * 0.37), 2), range(0, 34));
        $recent = array_map(fn (int $i) => round(100.5 + 0.4 * sin($i * 2.3) + 0.2 * cos($i * 0.9), 2), range(0, 11));
        seedForecastCpi([...$older, ...$recent]);
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 100000000,
            'current_amount' => 4500000,
            'started_at' => '2026-12-01',
            'target_date' => '2030-09-21',
        ]);

        $forecast = $this->service->forecast($goal);

        expect($forecast->contributionSource)->toBe(GoalForecast::SOURCE_PLAN)
            ->and($forecast->probabilityByTargetDate)->toBeGreaterThanOrEqual(0.45)
            ->and($forecast->probabilityByTargetDate)->toBeLessThanOrEqual(0.65)
            ->and($forecast->completionP10)->not->toEqual($forecast->completionP90);
    });

    it('keeps the plan near even odds with a large initial amount', function () {
        seedVaryingForecastCpi(143);
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 100000000,
            'current_amount' => 60000000,
            'started_at' => '2026-12-01',
            'target_date' => '2030-09-21',
        ]);

        $forecast = $this->service->forecast($goal);

        expect($forecast->probabilityByTargetDate)->toBeGreaterThanOrEqual(0.45)
            ->and($forecast->probabilityByTargetDate)->toBeLessThanOrEqual(0.65);
    });

    it('lets the initial amount lose value with the rest of the target', function () {
        seedVaryingForecastCpi(143);
        $withSavings = Goal::factory()->for($this->user)->create([
            'target_amount' => 2400000,
            'current_amount' => 1200000,
            'started_at' => '2026-05-01',
            'target_date' => '2027-12-01',
        ]);
        $remainderOnly = Goal::factory()->for($this->user)->create([
            'target_amount' => 1200000,
            'current_amount' => 0,
            'started_at' => '2026-05-01',
            'target_date' => '2027-12-01',
        ]);
        addMonthlyContributions($withSavings, [115000, 115000, 115000, 115000, 115000, 115000]);
        addMonthlyContributions($remainderOnly, [115000, 115000, 115000, 115000, 115000, 115000]);

        $savingsForecast = $this->service->forecast($withSavings);
        $remainderForecast = $this->service->forecast($remainderOnly);

        expect($savingsForecast->probabilityByTargetDate)->toBeLessThan($remainderForecast->probabilityByTargetDate)
            ->and($savingsForecast->completionP50->gte($remainderForecast->completionP50))->toBeTrue();
    });

    it('meets the deadline in at least 80% of cases with the pessimistic scenario payment', function (string $targetDate) {
        seedForecastCpi(array_map(fn (int $i) => round(100.6 + 0.5 * sin($i * 1.3) + 0.35 * cos($i * 0.41), 2), range(0, 142)));
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 50000000,
            'current_amount' => 5000000,
            'started_at' => '2026-12-01',
            'target_date' => $targetDate,
        ]);
        $scenarios = app(GoalCalculationService::class)->buildScenarios($goal);
        $extra = $scenarios['pessimistic']['monthly_payment'] - $scenarios['baseline']['monthly_payment'];

        $forecast = $this->service->forecast($goal, $extra);

        expect($forecast->contributionSource)->toBe(GoalForecast::SOURCE_PLAN)
            ->and($forecast->averageMonthlyContribution)->toBe($scenarios['baseline']['monthly_payment'])
            ->and($forecast->probabilityByTargetDate)->toBeGreaterThanOrEqual(0.78);
    })->with(['one year' => '2027-12-21', 'four years' => '2030-12-21', 'ten years' => '2036-12-21']);

    it('gives a new goal on the inflation-adjusted plan a real chance', function () {
        seedVaryingForecastCpi();
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 12000000,
            'current_amount' => 0,
            'started_at' => '2026-12-21',
            'target_date' => '2027-12-21',
        ]);

        $forecast = $this->service->forecast($goal);

        expect($forecast->contributionSource)->toBe(GoalForecast::SOURCE_PLAN)
            ->and($forecast->probabilityByTargetDate)->toBeGreaterThan(0.0);
    });

    it('gives a probability spread with irregular contributions', function () {
        seedVaryingForecastCpi();
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 2400000,
            'current_amount' => 0,
            'started_at' => '2026-05-01',
            'target_date' => '2027-12-01',
        ]);
        addMonthlyContributions($goal, [0, 300000, 0, 250000, 0, 200000]);

        $forecast = $this->service->forecast($goal);

        expect($forecast->probabilityByTargetDate)->toBeGreaterThan(0.0)
            ->and($forecast->probabilityByTargetDate)->toBeLessThan(1.0)
            ->and($forecast->completionP10->lte($forecast->completionP50))->toBeTrue()
            ->and($forecast->completionP50->lte($forecast->completionP90))->toBeTrue();
    });

    it('has no probability without a target date', function () {
        seedVaryingForecastCpi();
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 1200000,
            'started_at' => '2026-05-01',
            'target_date' => null,
        ]);
        addMonthlyContributions($goal, [100000, 200000, 100000]);

        $forecast = $this->service->forecast($goal);

        expect($forecast->probabilityByTargetDate)->toBeNull()
            ->and($forecast->completionP50)->not->toBeNull();
    });

    it('has no probability when the deadline is today or past', function (string $targetDate) {
        seedVaryingForecastCpi();
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 1200000,
            'started_at' => '2026-05-01',
            'target_date' => $targetDate,
        ]);
        addMonthlyContributions($goal, [500000, 500000, 500000]);

        $forecast = $this->service->forecast($goal, 5000000);

        expect($forecast->probabilityByTargetDate)->toBeNull()
            ->and($forecast->completionP50)->not->toBeNull();
    })->with(['today' => '2026-12-21', 'past' => '2026-11-06']);

    it('does not lower the probability with an extra monthly amount', function () {
        seedVaryingForecastCpi();
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 2400000,
            'current_amount' => 0,
            'started_at' => '2026-05-01',
            'target_date' => '2027-12-01',
        ]);
        addMonthlyContributions($goal, [0, 300000, 0, 250000, 0, 200000]);

        $base = $this->service->forecast($goal);
        $extra = $this->service->forecast($goal, 50000);

        expect($extra->probabilityByTargetDate)->toBeGreaterThanOrEqual($base->probabilityByTargetDate)
            ->and($extra->completionP50->lte($base->completionP50))->toBeTrue()
            ->and($extra->additionalMonthly)->toBe(50000);
    });

    it('takes the inflation history from January 2015', function () {
        seedVaryingForecastCpi(160);
        $goal = Goal::factory()->for($this->user)->create(['started_at' => '2026-12-01']);

        $forecast = $this->service->forecast($goal);

        expect($forecast->inflationFrom->toDateString())->toBe('2015-01-01')
            ->and($forecast->inflationTo->toDateString())->toBe('2026-11-01')
            ->and($forecast->simulations)->toBe(2000);
    });

    it('sets the horizon from the months left', function (?string $targetDate, int $horizon) {
        seedVaryingForecastCpi();
        $goal = Goal::factory()->for($this->user)->create([
            'started_at' => '2026-12-01',
            'target_date' => $targetDate,
        ]);

        expect($this->service->forecast($goal)->horizonMonths)->toBe($horizon);
    })->with([
        'no date' => [null, 120],
        'five years' => ['2031-12-21', 180],
        'far away' => ['2246-12-21', 600],
    ]);

    it('refuses goals that are not active', function (GoalStatus $status) {
        seedVaryingForecastCpi();
        $goal = Goal::factory()->for($this->user)->create(['status' => $status]);

        expect(fn () => $this->service->forecast($goal))
            ->toThrow(fn (GoalForecastUnavailable $e) => expect($e->reason)->toBe(GoalForecastUnavailable::GOAL_NOT_ACTIVE));
    })->with([GoalStatus::Achieved, GoalStatus::Cancelled]);

    it('refuses without a year of inflation history', function () {
        seedForecastCpi(array_fill(0, 11, 100.5));
        $goal = Goal::factory()->for($this->user)->create();

        expect(fn () => $this->service->forecast($goal))
            ->toThrow(fn (GoalForecastUnavailable $e) => expect($e->reason)->toBe(GoalForecastUnavailable::INFLATION_HISTORY_MISSING));
    });
});
