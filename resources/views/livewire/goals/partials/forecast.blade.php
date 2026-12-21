@php
    $monthFormat = fn (?\Illuminate\Support\Carbon $date) => $date?->translatedFormat('M Y');
    $probability = $forecast->probabilityByTargetDate;
    $probabilityClass = match (true) {
        $probability === null => 'text-gray-900',
        $probability >= 0.8 => 'text-success-600',
        $probability < 0.5 => 'text-warning-600',
        default => 'text-gray-900',
    };
    $rubles = fn (int $cents) => number_format($cents / 100, 0, '.', ' ').' ₽';
    $deadlineMonth = $probability !== null ? $goal->target_date->copy()->startOfMonth() : null;
    $delayMonths = $deadlineMonth && $forecast->completionP50?->gt($deadlineMonth)
        ? (int) $deadlineMonth->diffInMonths($forecast->completionP50)
        : 0;
    $singleMonth = $forecast->completionP10 && $forecast->completionP90 && $forecast->completionP10->eq($forecast->completionP90);
    $fromHistory = $forecast->contributionSource === \App\Dto\GoalForecast::SOURCE_HISTORY;
@endphp

<div class="space-y-4 rounded-md border border-gray-200 bg-white p-6" data-testid="goal-forecast">
    <h2 class="text-[15px] font-semibold text-gray-900">{{ __('goals.forecast_title') }}</h2>

    @if($forecast->reachedWithinHorizon === 0.0)
        <p class="text-[15px] text-gray-900">
            {{ __('goals.forecast_unreachable', ['date' => $monthFormat($forecastHorizonEnd)]) }}
        </p>
    @else
        @if($goal->target_date && $probability === null)
            <p class="text-sm text-gray-500">
                {{ __('goals.forecast_deadline_passed', ['date' => $goal->target_date->translatedFormat('d M Y')]) }}
            </p>
        @endif

        @if($probability !== null)
            <div>
                <p class="font-serif text-4xl font-semibold tabular-nums {{ $probabilityClass }}">
                    {{ (int) round($probability * 100) }}%
                </p>
                <p class="mt-1 text-sm text-gray-500">
                    {{ __('goals.forecast_probability', ['date' => $goal->target_date->translatedFormat('d M Y')]) }}
                </p>
            </div>
        @endif

        @if($confidentMonthlyPayment)
            <div data-testid="forecast-confident">
                <p class="text-[15px] text-gray-900">
                    {{ __('goals.forecast_confident', ['amount' => $rubles($confidentMonthlyPayment)]) }}
                </p>
                <p class="mt-1 text-sm text-gray-500">{{ __('goals.forecast_confident_hint') }}</p>
            </div>
        @endif

        @if($fromHistory)
            <p class="text-[15px] text-gray-900" data-testid="forecast-pace">
                {{ $probability !== null
                    ? __('goals.forecast_pace_needed', ['average' => $rubles($forecast->averageMonthlyContribution), 'needed' => $rubles($this->monthlyPaymentInflation)])
                    : __('goals.forecast_pace', ['average' => $rubles($forecast->averageMonthlyContribution)]) }}
            </p>
        @endif

        <div class="space-y-1 text-[15px] text-gray-900">
            <p>
                @if($singleMonth)
                    {{ __('goals.forecast_single_month', ['date' => $monthFormat($forecast->completionP50)]) }}
                @else
                    {{ __('goals.forecast_range', [
                        'from' => $monthFormat($forecast->completionP10),
                        'to' => $forecast->completionP90
                            ? $monthFormat($forecast->completionP90)
                            : __('goals.forecast_later', ['date' => $monthFormat($forecastHorizonEnd)]),
                    ]) }}
                @endif
            </p>
            <p class="text-sm text-gray-500">
                @if(! $forecast->completionP50)
                    {{ __('goals.forecast_median_later', ['date' => $monthFormat($forecastHorizonEnd)]) }}
                @elseif($delayMonths > 0 && $singleMonth)
                    {{ __('goals.forecast_late', ['months' => $delayMonths]) }}
                @elseif($delayMonths > 0)
                    {{ __('goals.forecast_median_late', ['date' => $monthFormat($forecast->completionP50), 'months' => $delayMonths]) }}
                @elseif(! $singleMonth)
                    {{ __('goals.forecast_median', ['date' => $monthFormat($forecast->completionP50)]) }}
                @endif
            </p>
        </div>
    @endif

    <div class="space-y-1 border-t border-gray-200 pt-3 text-xs text-gray-500">
        <p>
            @if($forecast->contributionSource === \App\Dto\GoalForecast::SOURCE_HISTORY)
                {{ __('goals.forecast_source_history', ['months' => $forecast->contributionMonths]) }}
            @else
                {{ __('goals.forecast_source_plan', ['amount' => $rubles($forecast->averageMonthlyContribution)]) }}
            @endif
        </p>
        <p>
            {{ __('goals.forecast_hint', [
                'count' => number_format($forecast->simulations, 0, '.', ' '),
                'from' => $monthFormat($forecast->inflationFrom),
                'to' => $monthFormat($forecast->inflationTo),
            ]) }}
        </p>
    </div>
</div>
