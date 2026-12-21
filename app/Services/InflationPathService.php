<?php

namespace App\Services;

use App\Contracts\InflationPathServiceInterface;
use App\Contracts\InflationServiceInterface;
use App\Exceptions\GoalForecastUnavailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Random\Engine\Mt19937;
use Random\Randomizer;

class InflationPathService implements InflationPathServiceInterface
{
    public const INFLATION_HISTORY_FROM = '2015-01-01';

    public const QUANTILE_PATHS = 2000;

    private const MIN_HISTORY_MONTHS = 12;

    private const QUANTILES = [0.2, 0.8];

    /**
     * @var ?array{from: Carbon, to: Carbon, values: list<float>}
     */
    private ?array $history = null;

    public function __construct(
        private readonly InflationServiceInterface $inflationService,
    ) {}

    public function history(): array
    {
        if ($this->history !== null) {
            return $this->history;
        }

        $raw = $this->inflationService->totalMonthlyIndicesSince(Carbon::parse(self::INFLATION_HISTORY_FROM));

        if (count($raw['values']) < self::MIN_HISTORY_MONTHS || ! $raw['from'] || ! $raw['to']) {
            throw new GoalForecastUnavailable(GoalForecastUnavailable::INFLATION_HISTORY_MISSING);
        }

        return $this->history = [
            'from' => $raw['from'],
            'to' => $raw['to'],
            'values' => $this->centeredIndices($raw['values'], $this->inflationService->getCurrentCpi()),
        ];
    }

    public function blocks(array $indices): array
    {
        $count = count($indices);
        $blocks = [];

        for ($start = 0; $start < $count; $start++) {
            $block = [];

            for ($month = 0; $month < self::BLOCK_MONTHS; $month++) {
                $block[] = $indices[($start + $month) % $count];
            }

            $blocks[] = $block;
        }

        return $blocks;
    }

    public function quantileFactor(float $percentile, int $months): float
    {
        $key = (string) $percentile;

        if (! in_array($percentile, self::QUANTILES, true)) {
            throw new InvalidArgumentException("Inflation quantile {$key} is not kept.");
        }

        if ($months <= 0) {
            return 1.0;
        }

        return $this->cachedQuantiles()[$key][min($months, self::QUANTILE_MONTHS) - 1];
    }

    /**
     * @return array<string, list<float>>
     */
    private function cachedQuantiles(): array
    {
        $history = $this->history();
        $today = Carbon::today();
        $key = "goal_inflation_quantiles:{$today->toDateString()}:{$history['to']->format('Y-m')}";

        return Cache::remember($key, $today->copy()->endOfDay(), fn () => $this->buildQuantiles($history['values'], $today));
    }

    /**
     * @param  list<float>  $indices
     * @return array<string, list<float>>
     */
    private function buildQuantiles(array $indices, Carbon $today): array
    {
        $randomizer = new Randomizer(new Mt19937(crc32("inflation-quantiles|{$today->toDateString()}")));
        $blocks = $this->blocks($indices);
        $lastBlock = count($blocks) - 1;
        $factorsByMonth = array_fill(0, self::QUANTILE_MONTHS, []);

        for ($path = 0; $path < self::QUANTILE_PATHS; $path++) {
            $factor = 1.0;
            $block = [];

            for ($month = 0; $month < self::QUANTILE_MONTHS; $month++) {
                $offset = $month % self::BLOCK_MONTHS;

                if ($offset === 0) {
                    $block = $blocks[$randomizer->getInt(0, $lastBlock)];
                }

                $factor *= $block[$offset];
                $factorsByMonth[$month][] = $factor;
            }
        }

        $quantiles = array_fill_keys(array_map(strval(...), self::QUANTILES), []);

        foreach ($factorsByMonth as $factors) {
            sort($factors);

            foreach (self::QUANTILES as $percentile) {
                $quantiles[(string) $percentile][] = $factors[max(0, (int) ceil($percentile * self::QUANTILE_PATHS) - 1)];
            }
        }

        return $quantiles;
    }

    /**
     * Rescales the history so its average annual rate equals the current one.
     *
     * The required contribution with inflation is planned on the current annual rate, so the
     * simulation keeps that level and takes only the spread from the history.
     *
     * @param  list<float>  $indices
     * @return list<float>
     */
    private function centeredIndices(array $indices, float $annualInflation): array
    {
        $historyMonthlyLog = array_sum(array_map(log(...), $indices)) / count($indices);
        $factor = exp(log(1 + $annualInflation) / 12 - $historyMonthlyLog);

        return array_map(fn (float $index): float => $index * $factor, $indices);
    }
}
