<?php

use App\Contracts\InflationPathServiceInterface;
use App\Exceptions\GoalForecastUnavailable;
use App\Models\CpiValue;
use App\Services\InflationPathService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

mutates(InflationPathService::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-21 10:00:00');
});

/**
 * @param  list<float>  $pattern
 */
function seedPathCpi(Carbon $from, int $months, array $pattern): void
{
    foreach (range(0, $months - 1) as $i) {
        CpiValue::create([
            'period' => $from->copy()->addMonths($i),
            'category_code' => 'TOTAL',
            'value' => $pattern[$i % count($pattern)],
            'source' => 'test',
        ]);
    }
}

function varyingPathPattern(): array
{
    return [100.2, 100.9, 100.5, 101.4, 100.1, 100.7, 100.3, 101.1, 99.9, 100.6, 100.4, 101.8, 100.2, 100.5];
}

describe('history', function () {
    it('starts in January 2015 and keeps the order of months', function () {
        seedPathCpi(Carbon::create(2014, 1, 1), 155, varyingPathPattern());

        $history = app(InflationPathServiceInterface::class)->history();

        expect($history['from']->toDateString())->toBe('2015-01-01')
            ->and($history['to']->toDateString())->toBe('2026-11-01')
            ->and($history['values'])->toHaveCount(143)
            ->and($history['values'][1] / $history['values'][0])->toEqualWithDelta(100.5 / 100.2, 1e-12);
    });

    it('is centered on the current annual rate', function () {
        seedPathCpi(Carbon::create(2015, 1, 1), 143, varyingPathPattern());

        $history = app(InflationPathServiceInterface::class)->history();
        $monthlyLog = array_sum(array_map(log(...), $history['values'])) / count($history['values']);
        $lastYear = CpiValue::where('period', '>=', '2025-12-01')->pluck('value')
            ->reduce(fn (float $carry, $value) => $carry * $value / 100, 1.0);

        expect(exp(12 * $monthlyLog))->toEqualWithDelta($lastYear, 1e-9);
    });

    it('accepts exactly a year of history', function () {
        seedPathCpi(Carbon::create(2025, 12, 1), 12, [100.5]);

        expect(app(InflationPathServiceInterface::class)->history()['values'])->toHaveCount(12);
    });

    it('reads the history once per instance', function () {
        seedPathCpi(Carbon::create(2025, 12, 1), 12, [100.5]);
        $paths = app(InflationPathServiceInterface::class);
        $first = $paths->history();

        CpiValue::query()->delete();

        expect($paths->history())->toBe($first);
    });

    it('needs a year of history', function () {
        seedPathCpi(Carbon::create(2025, 12, 1), 11, [100.5]);

        expect(fn () => app(InflationPathServiceInterface::class)->history())
            ->toThrow(fn (GoalForecastUnavailable $e) => expect($e->reason)->toBe(GoalForecastUnavailable::INFLATION_HISTORY_MISSING));
    });
});

describe('blocks', function () {
    it('takes twelve consecutive months from every month and wraps around the end', function () {
        $indices = [1.01, 1.02, 1.03, 1.04, 1.05];

        $blocks = app(InflationPathServiceInterface::class)->blocks($indices);

        expect($blocks)->toHaveCount(5)
            ->and($blocks[3])->toBe(array_map(fn (int $i) => $indices[(3 + $i) % 5], range(0, 11)));
    });
});

describe('quantileFactor', function () {
    it('keeps the 20% quantile at or below the 80% one for every month', function () {
        seedPathCpi(Carbon::create(2015, 1, 1), 143, varyingPathPattern());
        $paths = app(InflationPathServiceInterface::class);

        foreach (range(1, InflationPathServiceInterface::QUANTILE_MONTHS) as $months) {
            expect($paths->quantileFactor(0.2, $months))->toBeLessThanOrEqual($paths->quantileFactor(0.8, $months));
        }

        expect($paths->quantileFactor(0.2, 120))->toBeLessThan($paths->quantileFactor(0.8, 120))
            ->and($paths->quantileFactor(0.8, 900))->toBe($paths->quantileFactor(0.8, 600));
    });

    it('equals the current rate when every month is the same', function () {
        seedPathCpi(Carbon::create(2015, 1, 1), 143, [100.6]);
        $paths = app(InflationPathServiceInterface::class);

        foreach ([1, 7, 12, 45, 600] as $months) {
            expect($paths->quantileFactor(0.2, $months))->toEqualWithDelta(pow(1.006, $months), 1e-9)
                ->and($paths->quantileFactor(0.8, $months))->toEqualWithDelta(pow(1.006, $months), 1e-9);
        }
    });

    it('is built once a day and again for a new published month', function () {
        seedPathCpi(Carbon::create(2015, 1, 1), 143, varyingPathPattern());
        $first = app(InflationPathServiceInterface::class)->quantileFactor(0.8, 45);

        expect(Cache::has('goal_inflation_quantiles:2026-12-21:2026-11'))->toBeTrue()
            ->and(app(InflationPathServiceInterface::class)->quantileFactor(0.8, 45))->toBe($first);

        CpiValue::create(['period' => '2026-12-01', 'category_code' => 'TOTAL', 'value' => 104.0, 'source' => 'test']);

        expect(app(InflationPathServiceInterface::class)->quantileFactor(0.8, 45))->not->toBe($first)
            ->and(Cache::has('goal_inflation_quantiles:2026-12-21:2026-12'))->toBeTrue();

        Carbon::setTestNow('2026-12-22 10:00:00');
        app(InflationPathServiceInterface::class)->quantileFactor(0.8, 45);

        expect(Cache::has('goal_inflation_quantiles:2026-12-22:2026-12'))->toBeTrue();
    });

    it('is one for no months ahead', function (int $months) {
        seedPathCpi(Carbon::create(2015, 1, 1), 143, varyingPathPattern());

        expect(app(InflationPathServiceInterface::class)->quantileFactor(0.2, $months))->toBe(1.0)
            ->and(app(InflationPathServiceInterface::class)->quantileFactor(0.8, $months))->toBe(1.0);
    })->with([0, -1]);

    it('keeps the exact quantiles of a fixed history and day until the model changes on purpose', function () {
        seedPathCpi(Carbon::create(2015, 1, 1), 143, varyingPathPattern());
        $paths = app(InflationPathServiceInterface::class);

        expect([
            $paths->quantileFactor(0.2, 1),
            $paths->quantileFactor(0.8, 1),
            $paths->quantileFactor(0.2, 12),
            $paths->quantileFactor(0.8, 12),
            $paths->quantileFactor(0.2, 120),
            $paths->quantileFactor(0.8, 600),
        ])->toEqualWithDelta([
            1.0017929893772817,
            1.0107911300004309,
            1.0662927755548435,
            1.0790627489147813,
            1.9989341752071574,
            35.21056777297251,
        ], 1e-12);
    });

    it('keeps only the 20% and 80% quantiles', function () {
        seedPathCpi(Carbon::create(2015, 1, 1), 143, [100.6]);

        expect(fn () => app(InflationPathServiceInterface::class)->quantileFactor(0.5, 12))
            ->toThrow(InvalidArgumentException::class);
    });
});

it('is bound to its interface', function () {
    expect(app(InflationPathServiceInterface::class))->toBeInstanceOf(InflationPathService::class);
});
