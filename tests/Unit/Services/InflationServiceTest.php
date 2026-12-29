<?php

use App\Contracts\InflationServiceInterface;
use App\Models\Category;
use App\Models\CpiCategory;
use App\Models\CpiValue;
use App\Models\Transaction;
use App\Models\User;
use App\Services\InflationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

mutates(InflationService::class);

beforeEach(function () {
    $this->service = app(InflationService::class);
    $this->user = User::factory()->create();
});

function seedMonthlyTotalCpi(array $monthlyValues, int $startYear = 2025): void
{
    foreach ($monthlyValues as $i => $value) {
        CpiValue::create([
            'period' => Carbon::create($startYear, $i + 1, 1),
            'category_code' => 'TOTAL',
            'value' => $value,
            'source' => 'test',
        ]);
    }
}

function createCategory(): Category
{
    return Category::factory()->expense()->system()->create();
}

describe('getCurrentCpi', function () {
    it('returns default when no data exists', function () {
        $result = $this->service->getCurrentCpi();

        expect($result)->toBe(0.095);
    });

    it('calculates annual rate from 12 months of data', function () {
        seedMonthlyTotalCpi([
            100.50, 100.50, 100.50, 100.50, 100.50, 100.50,
            100.50, 100.50, 100.50, 100.50, 100.50, 100.50,
        ]);

        $result = $this->service->getCurrentCpi();

        // 1.005^12 - 1 ≈ 0.0617
        expect($result)->toBeGreaterThan(0.05);
        expect($result)->toBeLessThan(0.07);
    });

    it('uses trailing 12 months from most recent data', function () {
        seedMonthlyTotalCpi([
            100.80, 100.80, 100.80, 100.80, 100.80, 100.80,
            100.80, 100.80, 100.80, 100.80, 100.80, 100.80,
        ], 2024);

        seedMonthlyTotalCpi([
            101.00, 101.00, 101.00, 101.00, 101.00, 101.00,
            101.00, 101.00, 101.00, 101.00, 101.00, 101.00,
        ], 2025);

        $result = $this->service->getCurrentCpi();

        // Should use 2025 data: 1.01^12 - 1 ≈ 0.1268
        expect($result)->toBeGreaterThan(0.12);
        expect($result)->toBeLessThan(0.13);
    });
});

describe('getCurrentCpi edge cases', function () {
    it('annualizes a single published month', function () {
        seedMonthlyTotalCpi([101.0]);

        expect($this->service->getCurrentCpi())->toEqualWithDelta(1.01 ** 12 - 1, 1e-12);
    });

    it('returns zero for flat prices and a negative rate for falling ones', function () {
        seedMonthlyTotalCpi(array_fill(0, 12, 100.0));

        expect($this->service->getCurrentCpi())->toEqualWithDelta(0.0, 1e-12);

        CpiValue::query()->update(['value' => 99.5]);

        expect($this->service->getCurrentCpi())->toEqualWithDelta(0.995 ** 12 - 1, 1e-12);
    });
});

describe('annual rate window', function () {
    it('annualizes when fewer than 12 months are published', function () {
        for ($i = 1; $i <= 6; $i++) {
            CpiValue::create([
                'period' => Carbon::create(2025, $i, 1),
                'category_code' => 'TOTAL',
                'value' => 101.00,
                'source' => 'test',
            ]);
        }

        $result = $this->service->getCurrentCpi();

        expect($result)->toBeGreaterThan(0.12);
        expect($result)->toBeLessThan(0.13);
    });

    it('does not expose a rate for an arbitrary period', function () {
        expect(method_exists(InflationServiceInterface::class, 'getCpiForPeriod'))->toBeFalse()
            ->and(is_callable([$this->service, 'getCpiForPeriod']))->toBeFalse();
    });
});

describe('totalMonthlyIndicesSince', function () {
    it('returns the total indices from the given month on, oldest first', function () {
        seedMonthlyTotalCpi([101.0, 100.5, 100.2, 99.8], 2014);
        seedMonthlyTotalCpi([100.4, 100.6], 2015);
        CpiValue::create(['period' => Carbon::create(2015, 1, 1), 'category_code' => 'FOOD', 'value' => 105.0, 'source' => 'test']);

        $result = $this->service->totalMonthlyIndicesSince(Carbon::create(2014, 3, 15));

        expect($result['from']->toDateString())->toBe('2014-03-01')
            ->and($result['to']->toDateString())->toBe('2015-02-01')
            ->and($result['values'])->toBe([1.002, 0.998, 1.004, 1.006]);
    });

    it('is empty without published months', function () {
        $result = $this->service->totalMonthlyIndicesSince(Carbon::create(2015, 1, 1));

        expect($result['from'])->toBeNull()
            ->and($result['to'])->toBeNull()
            ->and($result['values'])->toBe([]);
    });
});

describe('categoriesBehindTotal', function () {
    beforeEach(function () {
        foreach (['TOTAL' => 'Все товары и услуги', 'FOOD' => 'Продовольственные товары', 'SERVICES' => 'Услуги', 'NON_FOOD' => 'Непродовольственные товары'] as $code => $name) {
            CpiCategory::create(['code' => $code, 'name' => $name]);
        }
    });

    it('is empty without TOTAL values', function () {
        CpiValue::create(['period' => '2026-09-01', 'category_code' => 'FOOD', 'value' => 100.5, 'source' => 'test']);

        expect($this->service->categoriesBehindTotal())->toBe([]);
    });

    it('returns groups behind the latest TOTAL month or without values', function () {
        foreach (['TOTAL' => '2026-09-01', 'FOOD' => '2026-09-01', 'SERVICES' => '2026-07-01'] as $code => $period) {
            CpiValue::create(['period' => $period, 'category_code' => $code, 'value' => 100.5, 'source' => 'test']);
        }

        $lagging = $this->service->categoriesBehindTotal();

        expect(array_keys($lagging))->toBe(['NON_FOOD', 'SERVICES'])
            ->and($lagging['NON_FOOD'])->toBe(['name' => 'Непродовольственные товары', 'latest' => null])
            ->and($lagging['SERVICES']['name'])->toBe('Услуги')
            ->and($lagging['SERVICES']['latest']->format('Y-m'))->toBe('2026-07');
    });

    it('does not report a group that is ahead of TOTAL', function () {
        foreach (['TOTAL' => '2026-08-01', 'FOOD' => '2026-09-01', 'SERVICES' => '2026-08-01', 'NON_FOOD' => '2026-08-01'] as $code => $period) {
            CpiValue::create(['period' => $period, 'category_code' => $code, 'value' => 100.5, 'source' => 'test']);
        }

        expect($this->service->categoriesBehindTotal())->toBe([]);
    });
});

describe('getCpiByCategory', function () {
    it('returns null when no data', function () {
        $result = $this->service->getCpiByCategory('TOTAL', Carbon::create(2025, 1, 1));

        expect($result)->toBeNull();
    });

    it('returns exact monthly value', function () {
        CpiValue::create([
            'period' => Carbon::create(2025, 3, 1),
            'category_code' => 'FOOD',
            'value' => 100.84,
            'source' => 'test',
        ]);

        $result = $this->service->getCpiByCategory('FOOD', Carbon::create(2025, 3, 1));

        expect($result)->toBe(100.84);
    });
});

describe('calculateRealValue', function () {
    it('returns nominal when no CPI data', function () {
        $result = $this->service->calculateRealValue(50000000, Carbon::create(2025, 1, 1), Carbon::create(2025, 12, 1));

        expect($result)->toBe(50000000);
    });

    it('matches research.md example', function () {
        // research.md: 500_000 ₽, CPI start=100, end=109.5 (9.5% annual)
        // Real = 500_000 / 1.095 = 456_621 ₽
        // Using monthly: 12 months of ~100.76 each → compound ≈ 1.095
        for ($i = 1; $i <= 12; $i++) {
            CpiValue::create([
                'period' => Carbon::create(2025, $i, 1),
                'category_code' => 'TOTAL',
                'value' => 100.76,
                'source' => 'test',
            ]);
        }

        $result = $this->service->calculateRealValue(
            50000000, // 500_000 ₽ in kopecks
            Carbon::create(2025, 1, 1),
            Carbon::create(2025, 12, 1),
        );

        $realRubles = $result / 100;

        // 500_000 / 1.005^12 ≈ 456_000–458_000 range
        expect($realRubles)->toBeGreaterThan(450000);
        expect($realRubles)->toBeLessThan(460000);
    });

    it('deflation increases real value', function () {
        for ($i = 1; $i <= 6; $i++) {
            CpiValue::create([
                'period' => Carbon::create(2025, $i, 1),
                'category_code' => 'TOTAL',
                'value' => 99.50,
                'source' => 'test',
            ]);
        }

        $nominal = 10000000;
        $result = $this->service->calculateRealValue(
            $nominal,
            Carbon::create(2025, 1, 1),
            Carbon::create(2025, 6, 1),
        );

        expect($result)->toBeGreaterThan($nominal);
    });
});

describe('calculatePersonalInflation', function () {
    it('falls back to general CPI when no transactions', function () {
        seedMonthlyTotalCpi([
            100.50, 100.50, 100.50, 100.50, 100.50, 100.50,
            100.50, 100.50, 100.50, 100.50, 100.50, 100.50,
        ]);

        $result = $this->service->calculatePersonalInflation(
            $this->user->id,
            Carbon::create(2025, 1, 1),
            Carbon::create(2025, 12, 31),
        );

        expect($result)->toBeGreaterThan(0.05);
        expect($result)->toBeLessThan(0.07);
    });

    it('weights inflation by spending structure', function () {
        $foodCategory = Category::factory()->expense()->system()->create([
            'name' => ['ru' => 'Продукты', 'en' => 'Food'],
        ]);
        $transportCategory = Category::factory()->expense()->system()->create([
            'name' => ['ru' => 'Транспорт', 'en' => 'Transport'],
        ]);

        CpiCategory::create([
            'code' => 'FOOD',
            'name' => 'Продовольственные товары',
            'mapping_to_app_category_id' => $foodCategory->id,
        ]);
        CpiCategory::create([
            'code' => 'TRANSPORT',
            'name' => 'Транспорт',
            'mapping_to_app_category_id' => $transportCategory->id,
        ]);

        for ($i = 1; $i <= 12; $i++) {
            CpiValue::create([
                'period' => Carbon::create(2025, $i, 1),
                'category_code' => 'FOOD',
                'value' => 101.50,
                'source' => 'test',
            ]);
            CpiValue::create([
                'period' => Carbon::create(2025, $i, 1),
                'category_code' => 'TRANSPORT',
                'value' => 100.30,
                'source' => 'test',
            ]);
            CpiValue::create([
                'period' => Carbon::create(2025, $i, 1),
                'category_code' => 'TOTAL',
                'value' => 100.80,
                'source' => 'test',
            ]);
        }

        // 80% food, 20% transport
        Transaction::factory()->for($this->user)->expense()->create([
            'category_id' => $foodCategory->id,
            'amount' => 8000000,
            'date' => Carbon::create(2025, 6, 15),
        ]);
        Transaction::factory()->for($this->user)->expense()->create([
            'category_id' => $transportCategory->id,
            'amount' => 2000000,
            'date' => Carbon::create(2025, 6, 15),
        ]);

        $personal = $this->service->calculatePersonalInflation(
            $this->user->id,
            Carbon::create(2025, 1, 1),
            Carbon::create(2025, 12, 31),
        );

        $foodInflation = pow(1.015, 12) - 1;    // ~0.1956
        $transportInflation = pow(1.003, 12) - 1; // ~0.0366

        // Personal should be closer to food inflation since 80% spending is food
        expect($personal)->toBeGreaterThan($transportInflation);
        expect($personal)->toBeLessThan($foodInflation);
        expect($personal)->toBeGreaterThan(0.15);
    });
});

describe('calculateInflationLoss', function () {
    it('returns zero when no savings', function () {
        $category = createCategory();

        Transaction::factory()->for($this->user)->expense()->create([
            'category_id' => $category->id,
            'amount' => 5000000,
            'date' => Carbon::create(2025, 6, 15),
        ]);

        $result = $this->service->calculateInflationLoss(
            $this->user->id,
            Carbon::create(2025, 1, 1),
            Carbon::create(2025, 12, 31),
        );

        expect($result)->toBe(0);
    });

    it('returns zero when no CPI data', function () {
        $category = createCategory();

        Transaction::factory()->for($this->user)->income()->create([
            'category_id' => $category->id,
            'amount' => 10000000,
            'date' => Carbon::create(2025, 6, 15),
        ]);

        $result = $this->service->calculateInflationLoss(
            $this->user->id,
            Carbon::create(2025, 1, 1),
            Carbon::create(2025, 12, 31),
        );

        expect($result)->toBe(0);
    });

    it('calculates loss proportional to savings and inflation', function () {
        $category = createCategory();

        seedMonthlyTotalCpi([
            100.80, 100.80, 100.80, 100.80, 100.80, 100.80,
            100.80, 100.80, 100.80, 100.80, 100.80, 100.80,
        ]);

        Transaction::factory()->for($this->user)->income()->create([
            'category_id' => $category->id,
            'amount' => 120000000,
            'date' => Carbon::create(2025, 6, 15),
        ]);
        Transaction::factory()->for($this->user)->expense()->create([
            'category_id' => $category->id,
            'amount' => 100000000,
            'date' => Carbon::create(2025, 6, 15),
        ]);

        $result = $this->service->calculateInflationLoss(
            $this->user->id,
            Carbon::create(2025, 1, 1),
            Carbon::create(2025, 12, 31),
        );

        // savings = 200_000 ₽ = 20_000_000 kopecks
        // compound = 1.008^12 ≈ 1.1003
        // loss = 20_000_000 * (1 - 1/1.1003) ≈ 1_822_000 kopecks ≈ 18_220 ₽
        $lossRubles = $result / 100;

        expect($lossRubles)->toBeGreaterThan(15000);
        expect($lossRubles)->toBeLessThan(20000);
        expect($result)->toBeGreaterThan(0);
    });

    it('returns zero when expenses exceed income', function () {
        $category = createCategory();

        seedMonthlyTotalCpi([
            100.80, 100.80, 100.80, 100.80, 100.80, 100.80,
            100.80, 100.80, 100.80, 100.80, 100.80, 100.80,
        ]);

        Transaction::factory()->for($this->user)->income()->create([
            'category_id' => $category->id,
            'amount' => 5000000,
            'date' => Carbon::create(2025, 6, 15),
        ]);
        Transaction::factory()->for($this->user)->expense()->create([
            'category_id' => $category->id,
            'amount' => 8000000,
            'date' => Carbon::create(2025, 6, 15),
        ]);

        $result = $this->service->calculateInflationLoss(
            $this->user->id,
            Carbon::create(2025, 1, 1),
            Carbon::create(2025, 12, 31),
        );

        expect($result)->toBe(0);
    });
});

describe('calculateInflationLoss exact values', function () {
    it('rounds the loss to the nearest kopeck', function () {
        $category = createCategory();
        seedMonthlyTotalCpi([110.0]);
        Transaction::factory()->for($this->user)->income()->create(['category_id' => $category->id, 'amount' => 1000006, 'date' => Carbon::create(2025, 1, 15)]);

        $result = $this->service->calculateInflationLoss($this->user->id, Carbon::create(2025, 1, 1), Carbon::create(2025, 1, 31));

        expect($result)->toBe((int) round(1000006 * (1 - 1 / 1.1)))
            ->and($result)->toBe(90910);
    });

    it('is zero and not negative when the expenses exceed the income in a period with CPI', function () {
        $category = createCategory();
        seedMonthlyTotalCpi([110.0]);
        Transaction::factory()->for($this->user)->expense()->create(['category_id' => $category->id, 'amount' => 1000000, 'date' => Carbon::create(2025, 1, 15)]);

        expect($this->service->calculateInflationLoss($this->user->id, Carbon::create(2025, 1, 1), Carbon::create(2025, 1, 31)))->toBe(0);
    });
});

function seedPublishedTotalCpi(int $months, float $value = 100.5, int $endYear = 2025, int $endMonth = 12): void
{
    $end = Carbon::create($endYear, $endMonth, 1);

    for ($i = 0; $i < $months; $i++) {
        CpiValue::create([
            'period' => $end->copy()->subMonths($i),
            'category_code' => 'TOTAL',
            'value' => $value,
            'source' => 'test',
        ]);
    }
}

describe('estimation of unpublished months', function () {
    it('estimates months after the latest published CPI by the recent average', function () {
        seedPublishedTotalCpi(12);

        $result = $this->service->calculateRealValue(1000000, Carbon::create(2026, 1, 1), Carbon::create(2026, 2, 1));

        expect($result)->toBe((int) round(1000000 / (1.005 ** 2)));
    });

    it('combines published and estimated months in one period', function () {
        seedPublishedTotalCpi(12);

        $result = $this->service->calculateRealValue(1000000, Carbon::create(2025, 12, 1), Carbon::create(2026, 1, 1));

        expect($result)->toBe((int) round(1000000 / (1.005 ** 2)));
    });

    it('uses the geometric mean of the last 12 published months', function () {
        foreach (range(1, 12) as $month) {
            CpiValue::create([
                'period' => Carbon::create(2025, $month, 1),
                'category_code' => 'TOTAL',
                'value' => $month % 2 === 0 ? 101.0 : 100.0,
                'source' => 'test',
            ]);
        }

        $result = $this->service->calculateRealValue(1000000, Carbon::create(2026, 1, 1), Carbon::create(2026, 1, 1));

        expect($result)->toBe((int) round(1000000 / sqrt(1.01)));
    });

    it('ignores published months older than the last 12', function () {
        CpiValue::create(['period' => Carbon::create(2024, 12, 1), 'category_code' => 'TOTAL', 'value' => 125.0, 'source' => 'test']);
        seedPublishedTotalCpi(12);

        $result = $this->service->calculateRealValue(1000000, Carbon::create(2026, 1, 1), Carbon::create(2026, 1, 1));

        expect($result)->toBe((int) round(1000000 / 1.005));
    });

    it('keeps real value unchanged for fully published periods', function () {
        seedPublishedTotalCpi(12);

        $result = $this->service->calculateRealValue(1000000, Carbon::create(2025, 11, 1), Carbon::create(2025, 12, 1));

        expect($result)->toBe((int) round(1000000 / (1.005 ** 2)));
    });

    it('does not store estimates', function () {
        seedPublishedTotalCpi(12);

        $this->service->calculateRealValue(1000000, Carbon::create(2026, 1, 1), Carbon::create(2026, 6, 1));

        expect(CpiValue::count())->toBe(12);
    });

    it('stays nominal when no CPI has ever been published', function () {
        $result = $this->service->calculateRealValue(1000000, Carbon::create(2026, 1, 1), Carbon::create(2026, 2, 1));

        expect($result)->toBe(1000000);
    });

    it('stays nominal for a past period before the first published month', function () {
        seedPublishedTotalCpi(12);

        $result = $this->service->calculateRealValue(1000000, Carbon::create(2015, 1, 1), Carbon::create(2015, 3, 1));

        expect($result)->toBe(1000000);
    });

    it('applies the estimate to inflation loss', function () {
        seedPublishedTotalCpi(12);
        $category = createCategory();

        Transaction::factory()->for($this->user)->income()->create([
            'category_id' => $category->id,
            'amount' => 1000000,
            'date' => Carbon::create(2026, 1, 15),
        ]);

        $result = $this->service->calculateInflationLoss(
            $this->user->id,
            Carbon::create(2026, 1, 1),
            Carbon::create(2026, 1, 31),
        );

        expect($result)->toBe((int) round(1000000 * (1 - 1 / 1.005)));
    });
});

describe('published period tracking', function () {
    it('returns the latest published month', function () {
        seedPublishedTotalCpi(3);

        expect($this->service->latestPublishedPeriod()->toDateString())->toBe('2025-12-01');
    });

    it('returns null when nothing is published', function () {
        expect($this->service->latestPublishedPeriod())->toBeNull();
    });

    it('reports estimated months only when the period ends after the latest published month', function () {
        seedPublishedTotalCpi(3);

        expect($this->service->hasEstimatedMonths(Carbon::create(2025, 10, 1), Carbon::create(2025, 12, 31)))->toBeFalse()
            ->and($this->service->hasEstimatedMonths(Carbon::create(2025, 12, 1), Carbon::create(2026, 1, 31)))->toBeTrue()
            ->and($this->service->hasEstimatedMonths(Carbon::create(2026, 2, 1), Carbon::create(2026, 2, 28)))->toBeTrue();
    });

    it('never reports estimated months without published data', function () {
        expect($this->service->hasEstimatedMonths(Carbon::create(2026, 1, 1), Carbon::create(2026, 2, 28)))->toBeFalse();
    });
});

function seedCategoryCpi(string $code, array $monthlyValues, int $year = 2026, int $startMonth = 1): void
{
    foreach ($monthlyValues as $i => $value) {
        CpiValue::create([
            'period' => Carbon::create($year, $startMonth + $i, 1),
            'category_code' => $code,
            'value' => $value,
            'source' => 'test',
        ]);
    }
}

function mappedCpiCategory(string $code): Category
{
    $category = Category::factory()->expense()->system()->create(['name' => ['ru' => $code, 'en' => $code]]);

    CpiCategory::create(['code' => $code, 'name' => $code, 'mapping_to_app_category_id' => $category->id]);

    return $category;
}

describe('getCurrentCategoryCpi', function () {
    it('annualizes the last 12 published months of the category', function () {
        seedMonthlyTotalCpi(array_fill(0, 12, 100.50), 2025);
        seedCategoryCpi('FOOD', array_fill(0, 12, 101.00), 2025);

        expect($this->service->getCurrentCategoryCpi('FOOD'))->toEqualWithDelta(1.01 ** 12 - 1, 0.0001);
    });

    it('uses the same window as the overall rate even when the category has older data', function () {
        seedMonthlyTotalCpi(array_fill(0, 12, 100.50), 2025);
        seedCategoryCpi('FOOD', [130.0], 2024, 6);
        seedCategoryCpi('FOOD', array_fill(0, 12, 100.20), 2025);

        expect($this->service->getCurrentCategoryCpi('FOOD'))->toEqualWithDelta(1.002 ** 12 - 1, 0.0001);
    });

    it('returns the overall rate for TOTAL', function () {
        seedMonthlyTotalCpi(array_fill(0, 12, 100.50), 2025);

        expect($this->service->getCurrentCategoryCpi('TOTAL'))->toBe($this->service->getCurrentCpi());
    });

    it('falls back to the overall rate when the category has fewer than 6 months in the window', function () {
        seedMonthlyTotalCpi(array_fill(0, 12, 100.50), 2025);
        seedCategoryCpi('FOOD', array_fill(0, 5, 90.00), 2025, 8);

        expect($this->service->getCurrentCategoryCpi('FOOD'))->toBe($this->service->getCurrentCpi());
    });

    it('takes its own rate from exactly 6 months in the window', function () {
        seedMonthlyTotalCpi(array_fill(0, 12, 100.50), 2025);
        seedCategoryCpi('FOOD', array_fill(0, 6, 101.00), 2025, 7);

        expect($this->service->getCurrentCategoryCpi('FOOD'))->toEqualWithDelta(1.01 ** 12 - 1, 1e-12);
    });

    it('takes the month eleven months back and not the one before it', function () {
        seedMonthlyTotalCpi(array_fill(0, 12, 100.50), 2025);
        seedCategoryCpi('FOOD', [150.0], 2024, 12);
        seedCategoryCpi('FOOD', [110.0, ...array_fill(0, 11, 100.0)], 2025);

        expect($this->service->getCurrentCategoryCpi('FOOD'))->toEqualWithDelta(0.1, 1e-12);
    });

    it('falls back to the overall rate for an unknown category', function () {
        seedMonthlyTotalCpi(array_fill(0, 12, 100.50), 2025);

        expect($this->service->getCurrentCategoryCpi('NOPE'))->toBe($this->service->getCurrentCpi());
    });

    it('returns the default rate when nothing is published', function () {
        expect($this->service->getCurrentCategoryCpi('FOOD'))->toBe(0.095);
    });

    it('is not distorted by a seasonal drop in the last two months', function () {
        seedMonthlyTotalCpi(array_fill(0, 12, 100.50), 2025);
        seedCategoryCpi('TRANSPORT', [100.5, 100.5, 100.5, 100.5, 100.5, 100.5, 100.5, 100.5, 100.5, 100.5, 98.81, 96.30], 2025);

        $rate = $this->service->getCurrentCategoryCpi('TRANSPORT');

        expect($rate)->toBeGreaterThan(-0.1)->toBeLessThan(0.1);
    });
});

function personalSpending(User $user, Category $category, int $amount): void
{
    Transaction::factory()->for($user)->expense()->create(['category_id' => $category->id, 'amount' => $amount, 'date' => Carbon::create(2025, 12, 10)]);
}

describe('calculatePersonalInflation shares', function () {
    beforeEach(function () {
        seedMonthlyTotalCpi(array_fill(0, 12, 100.50), 2025);
        seedCategoryCpi('FOOD', array_fill(0, 12, 102.00), 2025);
        $this->food = mappedCpiCategory('FOOD');
        $this->other = createCategory();
    });

    it('uses the category rate for spending of one kopeck', function () {
        personalSpending($this->user, $this->food, 1);

        expect($this->service->calculatePersonalInflation($this->user->id, Carbon::create(2025, 12, 1), Carbon::create(2025, 12, 31)))
            ->toEqualWithDelta($this->service->getCurrentCategoryCpi('FOOD'), 1e-12);
    });

    it('falls back to the overall rate below a 1% mapped share', function () {
        personalSpending($this->user, $this->food, 5);
        personalSpending($this->user, $this->other, 995);

        expect($this->service->calculatePersonalInflation($this->user->id, Carbon::create(2025, 12, 1), Carbon::create(2025, 12, 31)))
            ->toBe($this->service->getCurrentCpi());
    });

    it('mixes in the category rate from a 1% mapped share', function () {
        personalSpending($this->user, $this->food, 1);
        personalSpending($this->user, $this->other, 99);

        $expected = 0.01 * $this->service->getCurrentCategoryCpi('FOOD') + 0.99 * $this->service->getCurrentCpi();

        expect($this->service->calculatePersonalInflation($this->user->id, Carbon::create(2025, 12, 1), Carbon::create(2025, 12, 31)))
            ->toEqualWithDelta($expected, 1e-12);
    });
});

describe('calculatePersonalInflation over different periods', function () {
    beforeEach(function () {
        seedMonthlyTotalCpi(array_fill(0, 12, 100.50), 2025);
        seedCategoryCpi('FOOD', array_fill(0, 12, 101.00), 2025);
        seedCategoryCpi('TRANSPORT', [100.5, 100.5, 100.5, 100.5, 100.5, 100.5, 100.5, 100.5, 100.5, 100.5, 98.81, 96.30], 2025);

        $this->food = mappedCpiCategory('FOOD');
        $this->transport = mappedCpiCategory('TRANSPORT');

        Transaction::factory()->for($this->user)->expense()->create(['category_id' => $this->food->id, 'amount' => 6000000, 'date' => Carbon::create(2025, 12, 10)]);
        Transaction::factory()->for($this->user)->expense()->create(['category_id' => $this->transport->id, 'amount' => 4000000, 'date' => Carbon::create(2025, 12, 12)]);
    });

    it('does not change with the length of the selected period', function () {
        $week = $this->service->calculatePersonalInflation($this->user->id, Carbon::create(2025, 12, 8), Carbon::create(2025, 12, 14));
        $quarter = $this->service->calculatePersonalInflation($this->user->id, Carbon::create(2025, 10, 1), Carbon::create(2025, 12, 31));
        $year = $this->service->calculatePersonalInflation($this->user->id, Carbon::create(2025, 1, 1), Carbon::create(2025, 12, 31));

        expect($week)->toEqualWithDelta($quarter, 0.00001)->toEqualWithDelta($year, 0.00001);
    });

    it('stays within a sensible range after a seasonal drop in one category', function () {
        $rate = $this->service->calculatePersonalInflation($this->user->id, Carbon::create(2025, 10, 1), Carbon::create(2025, 12, 31));

        expect($rate)->toBeGreaterThan(0.0)->toBeLessThan(0.15);
    });

    it('weights category rates by the spending shares of the selected period', function () {
        $rate = $this->service->calculatePersonalInflation($this->user->id, Carbon::create(2025, 12, 1), Carbon::create(2025, 12, 31));

        $expected = 0.6 * $this->service->getCurrentCategoryCpi('FOOD') + 0.4 * $this->service->getCurrentCategoryCpi('TRANSPORT');

        expect($rate)->toEqualWithDelta($expected, 0.00001);
    });
});

describe('getAppCategoryRates', function () {
    it('uses the broadest CPI group when its subgroups map to the same category', function () {
        seedMonthlyTotalCpi(array_fill(0, 12, 100.50), 2025);
        seedCategoryCpi('FOOD', array_fill(0, 12, 100.40), 2025);
        seedCategoryCpi('FOOD_FRUIT', array_fill(0, 12, 102.00), 2025);
        $groceries = Category::factory()->expense()->system()->create(['name' => ['ru' => 'Продукты', 'en' => 'Groceries']]);
        CpiCategory::create(['code' => 'FOOD_FRUIT', 'name' => 'Плодоовощная продукция', 'parent_code' => 'FOOD', 'mapping_to_app_category_id' => $groceries->id]);
        CpiCategory::create(['code' => 'FOOD', 'name' => 'Продовольственные товары', 'parent_code' => 'TOTAL', 'mapping_to_app_category_id' => $groceries->id]);

        $rates = $this->service->getAppCategoryRates();

        expect($rates[$groceries->id])->toEqualWithDelta(1.004 ** 12 - 1, 0.00001);
    });

    it('averages broad CPI groups that map to the same category', function () {
        seedMonthlyTotalCpi(array_fill(0, 12, 100.50), 2025);
        seedCategoryCpi('NON_FOOD_MEDICINE', array_fill(0, 12, 100.20), 2025);
        seedCategoryCpi('SERVICES_HEALTH', array_fill(0, 12, 101.00), 2025);
        $health = Category::factory()->expense()->system()->create(['name' => ['ru' => 'Здоровье', 'en' => 'Health']]);
        CpiCategory::create(['code' => 'NON_FOOD_MEDICINE', 'name' => 'Медикаменты', 'parent_code' => 'NON_FOOD', 'mapping_to_app_category_id' => $health->id]);
        CpiCategory::create(['code' => 'SERVICES_HEALTH', 'name' => 'Медицинские услуги', 'parent_code' => 'SERVICES', 'mapping_to_app_category_id' => $health->id]);

        $rates = $this->service->getAppCategoryRates();

        expect($rates[$health->id])->toEqualWithDelta(((1.002 ** 12 - 1) + (1.01 ** 12 - 1)) / 2, 0.00001);
    });

    it('feeds the broadest group into personal inflation', function () {
        seedMonthlyTotalCpi(array_fill(0, 12, 100.50), 2025);
        seedCategoryCpi('FOOD', array_fill(0, 12, 100.40), 2025);
        seedCategoryCpi('FOOD_FRUIT', array_fill(0, 12, 102.00), 2025);
        $groceries = Category::factory()->expense()->system()->create(['name' => ['ru' => 'Продукты', 'en' => 'Groceries']]);
        CpiCategory::create(['code' => 'FOOD', 'name' => 'Продовольственные товары', 'parent_code' => 'TOTAL', 'mapping_to_app_category_id' => $groceries->id]);
        CpiCategory::create(['code' => 'FOOD_FRUIT', 'name' => 'Плодоовощная продукция', 'parent_code' => 'FOOD', 'mapping_to_app_category_id' => $groceries->id]);
        Transaction::factory()->for($this->user)->expense()->create([
            'category_id' => $groceries->id,
            'amount' => 500000,
            'date' => Carbon::create(2025, 6, 15),
        ]);

        $personal = $this->service->calculatePersonalInflation($this->user->id, Carbon::create(2025, 1, 1), Carbon::create(2025, 12, 31));

        expect($personal)->toEqualWithDelta(1.004 ** 12 - 1, 0.00001);
    });
});
