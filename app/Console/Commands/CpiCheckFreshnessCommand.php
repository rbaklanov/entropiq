<?php

namespace App\Console\Commands;

use App\Contracts\AdminAlertServiceInterface;
use App\Contracts\InflationServiceInterface;
use App\Mail\CpiCategoriesStaleMail;
use App\Mail\CpiDataStaleMail;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class CpiCheckFreshnessCommand extends Command
{
    protected $signature = 'cpi:check-freshness
        {--no-alert : Do not email the administrator when the data is stale}';

    protected $description = 'Check that the latest published CPI month is not older than allowed, that no CPI group is behind it, and alert the administrator';

    private const MAX_LAG_MONTHS = 2;

    private const ALERT_THROTTLE_KEY = 'cpi-data-stale';

    private const CATEGORIES_ALERT_THROTTLE_KEY = 'cpi-categories-stale';

    private const ALERT_THROTTLE_HOURS = 24;

    public function handle(InflationServiceInterface $inflation, AdminAlertServiceInterface $alerts): int
    {
        $expectedAtLeast = now()->subMonths(self::MAX_LAG_MONTHS)->startOfMonth();
        $latest = $inflation->latestPublishedPeriod();

        if ($latest !== null && $latest->gte($expectedAtLeast)) {
            $this->info("CPI is fresh: latest month {$latest->format('Y-m')}, expected not earlier than {$expectedAtLeast->format('Y-m')}.");

            return $this->checkCategories($inflation, $alerts, $latest);
        }

        $latestLabel = $latest?->format('Y-m') ?? 'none';
        $this->error("CPI is stale: latest month {$latestLabel}, expected not earlier than {$expectedAtLeast->format('Y-m')}.");

        if (! $this->option('no-alert')) {
            $alerts->send(
                new CpiDataStaleMail($latest, $expectedAtLeast, now()),
                self::ALERT_THROTTLE_KEY,
                self::ALERT_THROTTLE_HOURS,
            );
        }

        return self::FAILURE;
    }

    private function checkCategories(InflationServiceInterface $inflation, AdminAlertServiceInterface $alerts, Carbon $latestTotal): int
    {
        $lagging = $inflation->categoriesBehindTotal();

        if ($lagging === []) {
            $this->info("All CPI groups are loaded up to {$latestTotal->format('Y-m')}.");

            return self::SUCCESS;
        }

        $list = collect($lagging)
            ->map(fn (array $category, string $code) => "{$code} (".($category['latest']?->format('Y-m') ?? 'none').')')
            ->implode(', ');

        $this->error("CPI groups behind {$latestTotal->format('Y-m')}: {$list}.");

        if (! $this->option('no-alert')) {
            $alerts->send(
                new CpiCategoriesStaleMail($lagging, $latestTotal, now()),
                self::CATEGORIES_ALERT_THROTTLE_KEY,
                self::ALERT_THROTTLE_HOURS,
            );
        }

        return self::FAILURE;
    }
}
