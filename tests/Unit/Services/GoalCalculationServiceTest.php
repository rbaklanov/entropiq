<?php

use App\Contracts\GoalCalculationServiceInterface;
use App\Models\Goal;
use App\Models\User;
use App\Services\GoalCalculationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->service = app(GoalCalculationService::class);
    $this->user = User::factory()->create();
});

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

    it('matches research.md example approximately', function () {
        // research.md: 200_000 ₽ goal, 12 months, inflation 9.5%
        // GOAL_nominal = 200_000 * (1.095)^1 = 219_000
        // PMT = 219_000 / 12 ≈ 18_250
        $result = $this->service->requiredMonthlyPaymentWithInflation(20000000, 0, 12, 0.095);

        // 200_000 ₽ = 20_000_000 kopecks
        // GOAL_nominal = 20_000_000 * 1.095 = 21_900_000
        // PMT = 21_900_000 / 12 = 1_825_000
        expect($result)->toBe(1825000);
    });
});

describe('predictCompletionMonths', function () {
    it('returns null when payment is zero', function () {
        $result = $this->service->predictCompletionMonths(1000000, 0, 0);

        expect($result)->toBeNull();
    });

    it('returns zero when goal already achieved', function () {
        $result = $this->service->predictCompletionMonths(1000000, 1000000, 50000);

        expect($result)->toBe(0);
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

    it('returns a future date', function () {
        $result = $this->service->predictCompletionDate(1000000, 0, 100000);

        expect($result)->not->toBeNull();
        expect($result->isFuture())->toBeTrue();
    });
});

describe('buildScenarios', function () {
    it('returns three scenarios with correct inflation values relative to current CPI', function () {
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 5000000,
            'current_amount' => 0,
            'target_date' => now()->addMonths(12),
        ]);

        $result = $this->service->buildScenarios($goal);
        $baseline = $this->service->getCurrentAnnualInflation();

        expect($result)->toHaveKeys(['optimistic', 'baseline', 'pessimistic']);
        expect($result['baseline']['inflation'])->toBe($baseline);
        expect($result['optimistic']['inflation'])->toBe(max(0.01, $baseline - 0.04));
        expect($result['pessimistic']['inflation'])->toBe($baseline + 0.05);
    });

    it('pessimistic requires higher monthly payment', function () {
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 5000000,
            'current_amount' => 0,
            'target_date' => now()->addMonths(12),
        ]);

        $result = $this->service->buildScenarios($goal);

        expect($result['pessimistic']['monthly_payment'])
            ->toBeGreaterThan($result['optimistic']['monthly_payment']);
    });

    it('all scenarios have completion dates', function () {
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 5000000,
            'current_amount' => 1000000,
            'started_at' => now()->subMonths(3),
            'target_date' => now()->addMonths(12),
        ]);
        $goal->contributions()->create(['amount' => 400000, 'date' => now()->subMonth()->startOfMonth()]);

        $result = $this->service->buildScenarios($goal);

        expect($result['optimistic']['completion_date'])->not->toBeNull();
        expect($result['baseline']['completion_date'])->not->toBeNull();
        expect($result['pessimistic']['completion_date'])->not->toBeNull();
    });
});

describe('whatIf', function () {
    it('returns correct structure', function () {
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 5000000,
            'current_amount' => 1000000,
            'started_at' => now()->subMonths(3),
            'target_date' => now()->addMonths(12),
        ]);

        $result = $this->service->whatIf($goal, 50000);

        expect($result)->toHaveKeys([
            'current_monthly', 'new_monthly',
            'current_completion', 'new_completion',
            'days_saved',
        ]);
    });

    it('new monthly equals current plus additional', function () {
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 5000000,
            'current_amount' => 1000000,
            'started_at' => now()->subMonths(3),
            'target_date' => now()->addMonths(12),
        ]);

        $result = $this->service->whatIf($goal, 50000);

        expect($result['new_monthly'])->toBe($result['current_monthly'] + 50000);
    });

    it('days saved is positive with additional payment', function () {
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 3000000,
            'current_amount' => 1500000,
            'started_at' => now()->subMonths(3),
            'target_date' => now()->addMonths(12),
        ]);

        $result = $this->service->whatIf($goal, 500000);

        expect($result['days_saved'])->toBeGreaterThan(0);
    });

    it('new completion is earlier than current', function () {
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 3000000,
            'current_amount' => 1500000,
            'started_at' => now()->subMonths(3),
            'target_date' => now()->addMonths(12),
        ]);

        $result = $this->service->whatIf($goal, 500000);

        expect(Carbon::parse($result['new_completion'])->lt(Carbon::parse($result['current_completion'])))->toBeTrue();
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
    it('averages monthly contributions after the start month', function () {
        Carbon::setTestNow('2026-12-21 10:00:00');
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 1200000,
            'current_amount' => 600000,
            'started_at' => '2026-09-10',
            'target_date' => '2027-09-10',
        ]);
        $goal->contributions()->create(['amount' => 300000, 'date' => '2026-09-10']);
        $goal->contributions()->create(['amount' => 100000, 'date' => '2026-10-05']);
        $goal->contributions()->create(['amount' => 200000, 'date' => '2026-11-15']);

        expect($this->service->estimateCurrentMonthlyPayment($goal))->toBe(150000);
    });

    it('ignores the initial amount', function () {
        Carbon::setTestNow('2026-12-21 10:00:00');
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 5000000,
            'current_amount' => 3100000,
            'started_at' => '2026-09-01',
            'target_date' => '2027-09-01',
        ]);
        $goal->contributions()->create(['amount' => 3000000, 'date' => '2026-09-01']);
        $goal->contributions()->create(['amount' => 100000, 'date' => '2026-10-20']);

        expect($this->service->estimateCurrentMonthlyPayment($goal))->toBe(50000);
    });

    it('falls back to equal division without full months of history', function () {
        Carbon::setTestNow('2026-12-21 10:00:00');
        $goal = Goal::factory()->for($this->user)->create([
            'target_amount' => 1200000,
            'current_amount' => 0,
            'started_at' => '2026-12-01',
            'target_date' => null,
        ]);

        expect($this->service->estimateCurrentMonthlyPayment($goal))->toBe(100000);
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

    it('is empty for a goal started this or last month', function (string $startedAt) {
        Carbon::setTestNow('2026-12-21 10:00:00');
        $goal = Goal::factory()->for($this->user)->create(['started_at' => $startedAt]);

        expect($this->service->monthlyContributionHistory($goal))->toBe([]);
    })->with(['2026-12-01', '2026-11-30']);
});

it('is bound to its interface', function () {
    expect(app(GoalCalculationServiceInterface::class))->toBeInstanceOf(GoalCalculationService::class);
});
