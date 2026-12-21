<?php

use App\Models\CpiValue;
use Illuminate\Support\Carbon;
use Tests\DuskTestCase;
use Tests\TestCase;

uses(
    DuskTestCase::class,
    // Illuminate\Foundation\Testing\DatabaseMigrations::class,
)->in('Browser');

uses(TestCase::class)->in('Feature', 'Unit');

/**
 * Publishes monthly «All goods and services» indices up to November 2026, repeating the pattern.
 *
 * @param  list<float>  $pattern
 */
function seedTotalCpiHistory(int $months = 24, array $pattern = [100.2, 100.9, 100.5, 101.4, 100.1, 100.7]): void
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
