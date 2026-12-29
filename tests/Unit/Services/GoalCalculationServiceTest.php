<?php

use App\Contracts\GoalCalculationServiceInterface;
use App\Contracts\InflationPathServiceInterface;
use App\Exceptions\GoalForecastUnavailable;
use App\Models\CpiValue;
use App\Models\Goal;
use App\Models\User;
use App\Services\GoalCalculationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

mutates(GoalCalculationService::class);

beforeEach(function () {
    $this->service = app(GoalCalculationService::class);
    $this->user = User::factory()->create();
});

/**
 * @param  list<float>  $pattern
 */
function seedCalculationCpi(array $pattern = [100.2, 100.9, 100.5, 101.4, 100.1, 100.7], int $months = 36): void
{
    $period = Carbon::create(2026, 11, 1)->subMonths($months - 1);

    foreach (range(0, $months - 1) as $i) {
        CpiValue::create([
            'period' => $period->copy()->addMonths($i),
            'category_code' => 'TOTAL',
            'value' => $pattern[$i % count($pattern)],
            'source' => 'test',
        ]);
    }
}

describe('requiredMonthlyPayment', function () {
    it('calculates simple division', function () {
        $result = $this->service->requiredMonthlyPayment(1200000, 0, 12);

        expect($result)->toBe(100000);
    });

    it('accounts for already saved amount', function () {
        $result = $this->service->requiredMonthlyPayment(1200000, 600000, 12);

        expect($result)->toBe(50000);
    });

    it('returns zero when goal already achieved', function () {
        $result = $this->service->requiredMonthlyPayment(1000000, 1000000, 12);

        expect($result)->toBe(0);
    });

    it('returns zero when over-saved', function () {
        $result = $this->service->requiredMonthlyPayment(1000000, 1500000, 12);

        expect($result)->toBe(0);
    });

    it('returns zero when no months left', function () {
        $result = $this->service->requiredMonthlyPayment(1000000, 0, 0);

        expect($result)->toBe(0);
    });

    it('asks for a single kopeck left over and for the whole rest in the last month', function () {
        expect($this->service->requiredMonthlyPayment(1000001, 1000000, 12))->toBe(1)
            ->and($this->service->requiredMonthlyPayment(1200000, 0, 1))->toBe(1200000);
    });

    it('rounds up to nearest integer', function () {
        $result = $this->service->requiredMonthlyPayment(1000000, 0, 7);

        expect($result)->toBe(142858);
    });
});

describe('requiredMonthlyPaymentWithInflation', function () {
    it('returns higher payment than without inflation', function () {
        $withoutInflation = $this->service->requiredMonthlyPayment(2000000, 0, 12);
        $withInflation = $this->service->requiredMonthlyPaymentWithInflation(2000000, 0, 12, 0.095);

        expect($withInflation)->toBeGreaterThan($withoutInflation);
    });

    it('returns zero when goal achieved', function () {
        $result = $this->service->requiredMonthlyPaymentWithInflation(1000000, 1000000, 12);

        expect($result)->toBe(0);
    });

    it('returns zero when no months left', function () {
        $result = $this->service->requiredMonthlyPaymentWithInflation(1000000, 0, 0);

        expect($result)->toBe(0);
    });

    it('higher inflation means higher payment', function () {
        $low = $this->service->requiredMonthlyPaymentWithInflation(2000000, 0, 12, 0.05);
        $high = $this->service->requiredMonthlyPaymentWithInflation(2000000, 0, 12, 0.15);

        expect($high)->toBeGreaterThan($low);
    });

    it('matches the research.md example', function () {
        expect($this->service->requiredMonthlyPaymentWithInflation(20000000, 0, 12, 0.095))->toBe(1825000)
            ->and($this->service->requiredMonthlyPaymentWithInflation(20000000, 5000000, 12, 0.095))->toBe(1408334);
    });

    it('grows the whole target with inflation and keeps the savings nominal', function () {
        $expected = (int) ceil((100000000 * pow(1.0728, 45 / 12) - 4500000) / 45);

        expect($this->service->requiredMonthlyPaymentWithInflation(100000000, 4500000, 45, 0.0728))->toBe($expected)
            ->and($expected)->toBeGreaterThan((int) ceil(95500000 * pow(1.0728, 45 / 12) / 45));
    });

    it('returns zero when the savings cover the target grown with inflation', function () {
        expect($this->service->requiredMonthlyPaymentWithInflation(1000000, 1200000, 12, 0.08))->toBe(0);
    });

    it('asks for the whole grown rest in the last month', function () {
        expect($this->service->requiredMonthlyPaymentWithInflation(1200000, 0, 1, 0.12))
            ->toBe((int) ceil(1200000 * pow(1.12, 1 / 12)));
    });

    it('returns zero when falling prices shrink the target below the savings', function () {
        expect($this->service->requiredMonthlyPaymentWithInflation(1000000, 999999, 12, -0.1))->toBe(0);
    });
});

describe('inflationFactor', function () {
    it('compounds the annual rate monthly', function () {
        expect($this->service->inflationFactor(12, 0.08))->toEqualWithDelta(1.08, 1e-12)
            ->and($this->service->inflationFactor(6, 0.08))->toEqualWithDelta(sqrt(1.08), 1e-12)
            ->and($this->service->inflationFactor(0, 0.08))->toBe(1.0);
    });
});

describe('predictCompletionMonths', function () {
    it('returns null when payment is zero', function () {
        $result = $this->service->predictCompletionMonths(1000000, 0, 0);

        expect($result)->toBeNull();
    });

    it('counts months exactly without inflation', function (int $target, int $payment, int $months) {
        expect($this->service->predictCompletionMonths($target, 0, $payment, 0.0))->toBe($months);
    })->with([
        'one month' => [100000, 100000, 1],
        'one kopeck a month' => [10, 1, 10],
        'the last month of the limit' => [1200, 1, 1200],
    ]);

    it('returns zero when goal already achieved', function () {
        expect($this->service->predictCompletionMonths(1000000, 1000000, 50000))->toBe(0)
            ->and($this->service->predictCompletionMonths(1000000, 1000000, 0))->toBe(0);
    });

    it('meets the deadline with exactly the required payment with inflation', function (int $target, int $current, int $months, float $inflation) {
        $payment = $this->service->requiredMonthlyPaymentWithInflation($target, $current, $months, $inflation);

        expect($this->service->predictCompletionMonths($target, $current, $payment, $inflation))->toBeLessThanOrEqual($months);
    })->with([
        'university' => [100000000, 4500000, 45, 0.0728],
        'two years' => [2400000, 0, 24, 0.08],
        'with savings' => [20000000, 5000000, 12, 0.095],
        'ten years' => [500000000, 0, 120, 0.12],
    ]);

    it('counts the initial amount as savings that do not grow', function () {
        expect($this->service->predictCompletionMonths(1000000, 900000, 20000, 0.12))->toBe(10);
    });

    it('calculates months for simple case', function () {
        // 100_000 remaining, 10_000/month, with inflation it takes slightly more
        $result = $this->service->predictCompletionMonths(100000, 0, 10000, 0.0);

        expect($result)->toBe(10);
    });

    it('inflation increases months needed', function () {
        $withoutInflation = $this->service->predictCompletionMonths(1000000, 0, 100000, 0.0);
        $withInflation = $this->service->predictCompletionMonths(1000000, 0, 100000, 0.095);

        expect($withInflation)->toBeGreaterThan($withoutInflation);
    });

    it('larger payment means fewer months', function () {
        $small = $this->service->predictCompletionMonths(1000000, 0, 50000);
        $large = $this->service->predictCompletionMonths(1000000, 0, 100000);

        expect($large)->toBeLessThan($small);
    });
});

describe('predictCompletionDate', function () {
    it('returns null when payment is zero', function () {
        $result = $this->service->predictCompletionDate(1000000, 0, 0);

        expect($result)->toBeNull();
    });

    it('uses the given inflation instead of the current one', function () {
        Carbon::setTestNow('2026-12-21 10:00:00');

        expect($this->service->predictCompletionDate(1200000, 0, 100000, 0.0)->toDateString())->toBe('2027-12-01');
    });

    it('returns a future date', function () {
        $result = $this->service->predictCompletionDate(1000000, 0, 100000);

        expect($result)->not->toBeNull();
        expect($result->isFuture())->toBeTrue();
    });
});

describe('buildScenarios', function () {
    it('takes the baseline from the current rate and matches the required payment with inflation', function () {
        seedCalculationCpi();
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 5000000,
            'current_amount' => 1000000,
            'target_date' => now()->addMonths(24),
        ]);

        $result = $this->service->buildScenarios($goal);
        $monthsLeft = $this->service->getMonthsLeft($goal);

        expect($result)->toHaveKeys(['optimistic', 'baseline', 'pessimistic'])
            ->and($result['baseline']['inflation'])->toBe($this->service->getCurrentAnnualInflation())
            ->and($result['baseline']['monthly_payment'])
            ->toBe($this->service->requiredMonthlyPaymentWithInflation(5000000, 1000000, $monthsLeft));
    });

    it('takes the optimistic and pessimistic rates from the 20% and 80% inflation quantiles', function () {
        seedCalculationCpi([100.2, 100.9, 100.5, 101.4, 100.1, 100.7, 100.3, 101.1, 99.9, 100.6, 100.4, 101.8, 100.2, 100.5]);
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 5000000,
            'current_amount' => 0,
            'target_date' => now()->addMonths(24),
        ]);
        $paths = app(InflationPathServiceInterface::class);

        $result = $this->service->buildScenarios($goal);

        expect($result['optimistic']['inflation'])->toEqualWithDelta(pow($paths->quantileFactor(0.2, 24), 0.5) - 1, 1e-12)
            ->and($result['pessimistic']['inflation'])->toEqualWithDelta(pow($paths->quantileFactor(0.8, 24), 0.5) - 1, 1e-12)
            ->and($result['optimistic']['inflation'])->toBeLessThan($result['baseline']['inflation'])
            ->and($result['pessimistic']['inflation'])->toBeGreaterThan($result['baseline']['inflation'])
            ->and($result['optimistic']['monthly_payment'])->toBeLessThan($result['baseline']['monthly_payment'])
            ->and($result['pessimistic']['monthly_payment'])->toBeGreaterThan($result['baseline']['monthly_payment']);
    });

    it('rates a short deadline over a year', function () {
        seedCalculationCpi([100.2, 100.9, 100.5, 101.4, 100.1, 100.7, 100.3, 101.1, 99.9, 100.6, 100.4, 101.8, 100.2, 100.5]);
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 5000000,
            'current_amount' => 0,
            'target_date' => now()->addMonths(2),
        ]);
        $paths = app(InflationPathServiceInterface::class);

        $result = $this->service->buildScenarios($goal);

        expect($result['optimistic']['inflation'])->toEqualWithDelta($paths->quantileFactor(0.2, 12) - 1, 1e-12)
            ->and($result['pessimistic']['inflation'])->toEqualWithDelta($paths->quantileFactor(0.8, 12) - 1, 1e-12);
    });

    it('collapses to the current rate when every month of the history is the same', function () {
        seedCalculationCpi([100.6]);
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 5000000,
            'current_amount' => 0,
            'target_date' => now()->addMonths(30),
        ]);

        $result = $this->service->buildScenarios($goal);

        expect($result['optimistic']['inflation'])->toEqualWithDelta($result['baseline']['inflation'], 1e-9)
            ->and($result['pessimistic']['inflation'])->toEqualWithDelta($result['baseline']['inflation'], 1e-9);
    });

    it('gives every scenario a completion date at the current pace', function () {
        seedCalculationCpi();
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 5000000,
            'current_amount' => 1000000,
            'started_at' => now()->subMonths(3),
            'target_date' => now()->addMonths(12),
        ]);
        $goal->contributions()->create(['amount' => 400000, 'date' => now()->subMonth()->startOfMonth()]);

        $result = $this->service->buildScenarios($goal);

        expect($result['optimistic']['completion_date'])->not->toBeNull()
            ->and($result['baseline']['completion_date'])->not->toBeNull()
            ->and($result['pessimistic']['completion_date'])->not->toBeNull()
            ->and($result['optimistic']['completion_date'] <= $result['pessimistic']['completion_date'])->toBeTrue();
    });

    it('is unavailable without a year of inflation history', function () {
        seedCalculationCpi([100.5], 11);
        $goal = Goal::factory()->for($this->user)->create(['target_date' => now()->addMonths(12)]);

        expect(fn () => $this->service->buildScenarios($goal))
            ->toThrow(fn (GoalForecastUnavailable $e) => expect($e->reason)->toBe(GoalForecastUnavailable::INFLATION_HISTORY_MISSING));
    });
});

describe('whatIf', function () {
    beforeEach(function () {
        Carbon::setTestNow('2026-12-21 10:00:00');
    });

    it('starts from the current pace and adds the extra amount', function () {
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 5000000,
            'current_amount' => 1000000,
            'started_at' => '2026-08-10',
            'target_date' => '2027-12-21',
        ]);
        $goal->contributions()->create(['amount' => 200000, 'date' => '2026-09-10']);
        $goal->contributions()->create(['amount' => 300000, 'date' => '2026-10-10']);
        $goal->contributions()->create(['amount' => 250000, 'date' => '2026-11-10']);

        $result = $this->service->whatIf($goal, 50000);
        $months = $this->service->predictCompletionMonths(5000000, 1000000, 250000);

        expect($result['current_monthly'])->toBe(250000)
            ->and($result['new_monthly'])->toBe(300000)
            ->and($result['current_completion'])->toBe(Carbon::create(2026, 12, 1)->addMonths($months)->toDateString());
    });

    it('saves nothing without an extra amount', function () {
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 3000000,
            'current_amount' => 1500000,
            'started_at' => now()->subMonths(3),
            'target_date' => now()->addMonths(12),
        ]);

        $result = $this->service->whatIf($goal, 0);

        expect($result['days_saved'])->toBe(0)
            ->and($result['new_completion'])->toBe($result['current_completion']);
    });

    it('moves the completion earlier with an extra amount', function () {
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 3000000,
            'current_amount' => 1500000,
            'started_at' => now()->subMonths(3),
            'target_date' => now()->addMonths(12),
        ]);

        $result = $this->service->whatIf($goal, 500000);

        expect($result['days_saved'])->toBeGreaterThan(0)
            ->and(Carbon::parse($result['new_completion'])->lt(Carbon::parse($result['current_completion'])))->toBeTrue()
            ->and($result['days_saved'])->toBe((int) Carbon::parse($result['new_completion'])->diffInDays(Carbon::parse($result['current_completion'])));
    });

    it('has no completion at all when nothing was contributed for months', function () {
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 3000000,
            'current_amount' => 0,
            'started_at' => '2026-07-01',
            'target_date' => '2027-12-21',
        ]);
        $goal->contributions()->create(['amount' => 0, 'date' => '2026-09-10']);

        $result = $this->service->whatIf($goal, 0);

        expect($result['current_monthly'])->toBe(0)
            ->and($result['current_completion'])->toBeNull()
            ->and($result['new_completion'])->toBeNull()
            ->and($result['days_saved'])->toBe(0);
    });

    it('has no current completion when nothing is saved', function () {
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 3000000,
            'current_amount' => 0,
            'started_at' => '2026-07-01',
            'target_date' => '2027-12-21',
        ]);

        $result = $this->service->whatIf($goal, 500000);

        expect($result['current_monthly'])->toBe(0)
            ->and($result['current_completion'])->toBeNull()
            ->and($result['new_completion'])->not->toBeNull()
            ->and($result['days_saved'])->toBe(0);
    });
});

describe('getMonthsLeft', function () {
    it('returns 12 when no target date', function () {
        $goal = Goal::factory()->for($this->user)->create([
            'target_date' => null,
        ]);

        expect($this->service->getMonthsLeft($goal))->toBe(12);
    });

    it('returns at least 1', function () {
        $goal = Goal::factory()->for($this->user)->create([
            'target_date' => now()->subDay(),
        ]);

        expect($this->service->getMonthsLeft($goal))->toBe(1);
    });

    it('returns correct months for future date', function () {
        $goal = Goal::factory()->for($this->user)->create([
            'target_date' => now()->addMonths(6),
        ]);

        $months = $this->service->getMonthsLeft($goal);

        expect($months)->toBe(6);
    });

    it('counts a deadline in the past as one month', function () {
        Carbon::setTestNow('2026-12-21 10:00:00');

        expect($this->service->monthsUntil(Carbon::parse('2026-06-21')))->toBe(1);
    });

    it('counts payments up to the target date', function (string $now, string $targetDate, int $expected) {
        $this->travelTo(Carbon::parse($now));
        $goal = Goal::factory()->for($this->user)->create([
            'target_date' => $targetDate,
        ]);

        expect($this->service->getMonthsLeft($goal))->toBe($expected);
    })->with([
        'exact months in the middle of the day' => ['2026-11-21 16:30:00', '2027-03-21', 4],
        'incomplete last month' => ['2026-11-24 10:00:00', '2027-03-21', 4],
        'one day over a month' => ['2026-11-21 10:00:00', '2026-12-22', 2],
        'less than a month' => ['2026-11-21 10:00:00', '2026-12-01', 1],
        'target is today' => ['2026-11-21 10:00:00', '2026-11-21', 1],
    ]);
});

describe('estimateCurrentMonthlyPayment', function () {
    it('averages three or more months of contributions after the start month', function () {
        Carbon::setTestNow('2026-12-21 10:00:00');
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 1200000,
            'current_amount' => 750000,
            'started_at' => '2026-08-10',
            'target_date' => '2027-09-10',
        ]);
        $goal->contributions()->create(['amount' => 300000, 'date' => '2026-08-10']);
        $goal->contributions()->create(['amount' => 100000, 'date' => '2026-09-05']);
        $goal->contributions()->create(['amount' => 200000, 'date' => '2026-10-15']);
        $goal->contributions()->create(['amount' => 150000, 'date' => '2026-11-15']);

        expect($this->service->estimateCurrentMonthlyPayment($goal))->toBe(150000);
    });

    it('ignores the initial amount', function () {
        Carbon::setTestNow('2026-12-21 10:00:00');
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 5000000,
            'current_amount' => 3100000,
            'started_at' => '2026-08-01',
            'target_date' => '2027-09-01',
        ]);
        $goal->contributions()->create(['amount' => 3000000, 'date' => '2026-08-01']);
        $goal->contributions()->create(['amount' => 100000, 'date' => '2026-10-20']);

        expect($this->service->estimateCurrentMonthlyPayment($goal))->toBe(33334);
    });

    it('takes the required payment with inflation below three months of history', function (string $startedAt) {
        Carbon::setTestNow('2026-12-21 10:00:00');
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 1200000,
            'current_amount' => 200000,
            'started_at' => $startedAt,
            'target_date' => null,
        ]);
        $goal->contributions()->create(['amount' => 500000, 'date' => '2026-11-15']);

        expect($this->service->estimateCurrentMonthlyPayment($goal))
            ->toBe($this->service->requiredMonthlyPaymentWithInflation(1200000, 200000, 12));
    })->with(['no full month' => '2026-12-01', 'two months' => '2026-09-20']);
});

describe('expectedSavedNow', function () {
    it('follows a straight line to the target grown with inflation', function () {
        Carbon::setTestNow('2026-07-01 10:00:00');
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 1200000,
            'current_amount' => 0,
            'started_at' => '2026-01-01',
            'target_date' => '2027-01-01',
        ]);

        expect($this->service->expectedSavedNow($goal))->toBe((int) round(1200000 * 1.095 / 2));
    });

    it('expects the initial amount right after the start and the grown target after the deadline', function () {
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 1200000,
            'current_amount' => 300000,
            'started_at' => '2026-01-01',
            'target_date' => '2027-01-01',
        ]);
        $goal->contributions()->create(['amount' => 300000, 'date' => '2026-01-01']);

        Carbon::setTestNow('2026-01-20 10:00:00');
        expect($this->service->expectedSavedNow($goal))->toBe(300000);

        Carbon::setTestNow('2026-07-01 10:00:00');
        expect($this->service->expectedSavedNow($goal))->toBe((int) round(300000 + (1200000 * 1.095 - 300000) / 2));

        Carbon::setTestNow('2027-05-01 10:00:00');
        expect($this->service->expectedSavedNow($goal))->toBe((int) round(1200000 * 1.095));
    });

    it('counts only whole months of the plan and of the time passed', function (string $now, string $targetDate, int $expected) {
        Carbon::setTestNow($now);
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 1000000,
            'current_amount' => 0,
            'started_at' => '2026-01-01',
            'target_date' => $targetDate,
        ]);

        expect($this->service->expectedSavedNow($goal))->toBe($expected);
    })->with([
        'three of six and a half months' => ['2026-04-01 10:00:00', '2026-07-20', (int) round(1000000 * pow(1.095, 6 / 12) * 3 / 6)],
        'a plan shorter than two months' => ['2026-03-01 10:00:00', '2026-02-15', (int) round(1000000 * pow(1.095, 1 / 12))],
    ]);

    it('expects nothing before the start', function () {
        Carbon::setTestNow('2026-07-01 10:00:00');
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 1000000,
            'current_amount' => 0,
            'started_at' => '2026-07-10',
            'target_date' => '2027-07-10',
        ]);

        expect($this->service->expectedSavedNow($goal))->toBe(0);
    });

    it('is null without a deadline', function () {
        $goal = Goal::factory()->for($this->user)->create(['target_date' => null]);

        expect($this->service->expectedSavedNow($goal))->toBeNull();
    });
});

describe('monthlyContributionHistory', function () {
    it('returns month totals with empty months as zero', function () {
        Carbon::setTestNow('2026-12-21 10:00:00');
        $goal = Goal::factory()->for($this->user)->create(['started_at' => '2026-08-15']);
        $goal->contributions()->create(['amount' => 500000, 'date' => '2026-08-15']);
        $goal->contributions()->create(['amount' => 10000, 'date' => '2026-09-01']);
        $goal->contributions()->create(['amount' => 20000, 'date' => '2026-09-30']);
        $goal->contributions()->create(['amount' => 30000, 'date' => '2026-11-30']);
        $goal->contributions()->create(['amount' => 40000, 'date' => '2026-12-05']);

        expect($this->service->monthlyContributionHistory($goal))->toBe([30000, 0, 30000]);
    });

    it('keeps only the latest months', function () {
        Carbon::setTestNow('2026-12-21 10:00:00');
        $goal = Goal::factory()->for($this->user)->create(['started_at' => '2024-01-01']);
        $goal->contributions()->create(['amount' => 70000, 'date' => '2026-11-03']);
        $goal->contributions()->create(['amount' => 90000, 'date' => '2026-06-03']);

        expect($this->service->monthlyContributionHistory($goal, 3))->toBe([0, 0, 70000])
            ->and($this->service->monthlyContributionHistory($goal))->toHaveCount(12);
    });

    it('keeps a single month', function () {
        Carbon::setTestNow('2026-12-21 10:00:00');
        $goal = Goal::factory()->for($this->user)->create(['started_at' => '2024-01-01']);
        $goal->contributions()->create(['amount' => 70000, 'date' => '2026-11-03']);

        expect($this->service->monthlyContributionHistory($goal, 1))->toBe([70000])
            ->and($this->service->monthlyContributionHistory($goal, 0))->toBe([]);
    });

    it('is empty for a goal started this or last month', function (string $startedAt) {
        Carbon::setTestNow('2026-12-21 10:00:00');
        $goal = Goal::factory()->for($this->user)->create(['started_at' => $startedAt]);

        expect($this->service->monthlyContributionHistory($goal))->toBe([]);
    })->with(['2026-12-01', '2026-11-30']);
});

it('is bound to its interface', function () {
    expect(app(GoalCalculationServiceInterface::class))->toBeInstanceOf(GoalCalculationService::class);
});
