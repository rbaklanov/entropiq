@props([
    'series' => [],
    'categories' => [],
    'height' => 320,
    'colors' => null,
])

@php
    $defaultColors = null;
    $chartColors = $colors ?? $defaultColors;
@endphp

<div
    {{ $attributes->merge(['class' => 'w-full']) }}
    x-data="{
        chart: null,
        stopWatchingTheme: null,
        get locale() {
            return document.documentElement.lang || 'ru';
        },
        themeOptions() {
            const locale = this.locale;
            const axisLabels = { colors: window.themeColor('gray-500'), fontSize: '12px' };

            // updateOptions replaces axis objects whole, so the axes carry their categories and formatters here.
            return {
                colors: {{ Js::from($chartColors) }} ?? [window.themeColor('gray-900'), window.themeColor('primary-600')],
                xaxis: {
                    categories: {{ Js::from($categories) }},
                    labels: { style: axisLabels },
                    axisBorder: { show: false },
                    axisTicks: { show: false },
                },
                yaxis: {
                    labels: {
                        style: axisLabels,
                        formatter: (val) => new Intl.NumberFormat(locale, { notation: 'compact' }).format(Math.round(val / 100)) + ' ₽',
                    },
                },
                grid: { borderColor: window.themeColor('gray-200') },
                legend: { labels: { colors: window.themeColor('gray-700') } },
                tooltip: { theme: document.documentElement.classList.contains('dark') ? 'dark' : 'light' },
            };
        },
        init() {
            const locale = this.locale;
            const theme = this.themeOptions();

            this.chart = new ApexCharts(this.$refs.chart, {
                chart: {
                    type: 'area',
                    height: {{ $height }},
                    fontFamily: 'Golos Text, ui-sans-serif, system-ui, sans-serif',
                    animations: { enabled: ! window.prefersReducedMotion(), speed: 900 },
                    toolbar: { show: false },
                    zoom: { enabled: false },
                },
                series: {{ Js::from($series) }},
                colors: theme.colors,
                xaxis: theme.xaxis,
                yaxis: theme.yaxis,
                stroke: {
                    curve: 'smooth',
                    width: 2.5,
                },
                fill: {
                    type: 'solid',
                    opacity: 0.06,
                },
                dataLabels: {
                    enabled: false,
                },
                grid: {
                    borderColor: theme.grid.borderColor,
                    strokeDashArray: 4,
                    padding: { left: 8, right: 8 },
                },
                legend: {
                    position: 'top',
                    horizontalAlign: 'left',
                    fontWeight: 500,
                    fontSize: '13px',
                    labels: { colors: theme.legend.labels.colors },
                    markers: { radius: 3 },
                    itemMargin: { horizontal: 12 },
                },
                tooltip: {
                    theme: theme.tooltip.theme,
                    y: {
                        formatter: (val) => new Intl.NumberFormat(locale).format(Math.round(val / 100)) + ' ₽',
                    },
                },
            });
            this.chart.render();
            this.stopWatchingTheme = window.onThemeChange(() => this.chart.updateOptions(this.themeOptions(), false, false));
        },
        destroy() {
            this.stopWatchingTheme?.();
            this.chart?.destroy();
        },
    }"
>
    <div x-ref="chart"></div>
</div>
