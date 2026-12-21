<?php

namespace App\Contracts;

use Illuminate\Support\Carbon;

interface InflationServiceInterface
{
    public function getCurrentCpi(): float;

    public function getCurrentCategoryCpi(string $categoryCode): float;

    public function getCpiByCategory(string $categoryCode, Carbon $period): ?float;

    /**
     * Annual inflation rate per app expense category, keyed by category id.
     * Categories without a mapped CPI group are absent.
     *
     * @return array<int, float>
     */
    public function getAppCategoryRates(): array;

    /**
     * @param  array<int, int>  $categoryIds
     * @return array<int, float>
     */
    public function getCategoryRates(array $categoryIds): array;

    /**
     * Latest published monthly indices of «All goods and services» as ratios
     * (1.0084 is a 0.84% rise), oldest first, at most the given number of months.
     *
     * @return array{
     *     from: ?Carbon,
     *     to: ?Carbon,
     *     values: list<float>,
     * }
     */
    public function recentTotalMonthlyIndices(int $months): array;

    public function calculateRealValue(int $nominalAmount, Carbon $fromDate, Carbon $toDate): int;

    public function latestPublishedPeriod(): ?Carbon;

    /**
     * CPI groups whose latest published month is older than the latest month of
     * «All goods and services», keyed by group code. A group without values has
     * a null month.
     *
     * @return array<string, array{name: string, latest: ?Carbon}>
     */
    public function categoriesBehindTotal(): array;

    public function hasEstimatedMonths(Carbon $from, Carbon $to): bool;

    public function calculatePersonalInflation(int $userId, Carbon $from, Carbon $to): float;

    public function calculateInflationLoss(int $userId, Carbon $from, Carbon $to): int;
}
