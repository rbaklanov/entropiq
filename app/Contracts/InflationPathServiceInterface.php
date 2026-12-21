<?php

namespace App\Contracts;

use App\Exceptions\GoalForecastUnavailable;
use Illuminate\Support\Carbon;

interface InflationPathServiceInterface
{
    public const BLOCK_MONTHS = 12;

    public const QUANTILE_MONTHS = 600;

    /**
     * Monthly indices of «All goods and services» since the start of the history window,
     * oldest first, rescaled so their average annual rate equals the current one.
     *
     * @return array{
     *     from: Carbon,
     *     to: Carbon,
     *     values: list<float>,
     * }
     *
     * @throws GoalForecastUnavailable without a year of history
     */
    public function history(): array;

    /**
     * Every run of BLOCK_MONTHS consecutive monthly indices, one per starting month of the history,
     * wrapping around its end. A path of inflation takes a random block for each of its years.
     *
     * @param  list<float>  $indices
     * @return list<list<float>>
     */
    public function blocks(array $indices): array;

    /**
     * Cumulative price growth over the given months that a share $percentile of inflation paths
     * does not exceed. Only the 0.2 and 0.8 quantiles are kept, up to QUANTILE_MONTHS.
     *
     * @throws GoalForecastUnavailable without a year of history
     */
    public function quantileFactor(float $percentile, int $months): float;
}
