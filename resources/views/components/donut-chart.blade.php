@props([
    'data' => [],
    'labels' => [],
    'colors' => [],
    'height' => 320,
])

<div
    {{ $attributes->merge(['class' => 'w-full']) }}
    x-data="{
        chart: null,
        stopWatchingTheme: null,
        get locale() {
            return document.documentElement.lang || 'ru';
        },
        themeOptions() {
            return {
                colors: {{ Js::from($colors) }}.map((c) => c.startsWith('#') ? c : window.themeColor(c)),
                plotOptions: { pie: { donut: { labels: {
                    total: { color: window.themeColor('gray-500') },
                    value: { color: window.themeColor('gray-900') },
                } } } },
                stroke: { colors: [window.themeColor('white')] },
                tooltip: { theme: document.documentElement.classList.contains('dark') ? 'dark' : 'light' },
            };
        },
        init() {
            const locale = this.locale;
            const theme = this.themeOptions();

            this.chart = new ApexCharts(this.$refs.chart, {
                chart: {
                    type: 'donut',
                    height: {{ $height }},
                    fontFamily: 'Golos Text, ui-sans-serif, system-ui, sans-serif',
                },
                series: {{ Js::from($data) }},
                labels: {{ Js::from($labels) }},
                colors: theme.colors,
                plotOptions: {
                    pie: {
                        donut: {
                            size: '60%',
                            labels: {
                                show: true,
                                total: {
                                    show: true,
                                    label: '{{ __('analytics.total') }}',
                                    fontWeight: 600,
                                    fontSize: '14px',
                                    color: theme.plotOptions.pie.donut.labels.total.color,
                                    formatter: (w) => {
                                        const total = w.globals.series.reduce((a, b) => a + b, 0);
                                        return new Intl.NumberFormat(locale).format(Math.round(total / 100)) + ' ₽';
                                    },
                                },
                                value: {
                                    fontWeight: 700,
                                    fontSize: '18px',
                                    color: theme.plotOptions.pie.donut.labels.value.color,
                                    formatter: (val) => new Intl.NumberFormat(locale).format(Math.round(val / 100)) + ' ₽',
                                },
                            },
                        },
                    },
                },
                dataLabels: {
                    enabled: false,
                },
                legend: {
                    show: false,
                },
                stroke: {
                    width: 2,
                    colors: theme.stroke.colors,
                },
                tooltip: {
                    theme: theme.tooltip.theme,
                    y: {
                        formatter: (val) => new Intl.NumberFormat(locale).format(Math.round(val / 100)) + ' ₽',
                    },
                },
                states: {
                    hover: { filter: { type: 'darken', value: 0.9 } },
                    active: { filter: { type: 'none' } },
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
