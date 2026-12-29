<x-mail::message>
# {{ __('advice_alert.heading') }}

{{ __('advice_alert.intro') }}

| | |
|---|---|
| **{{ __('advice_alert.templates') }}** | {{ $templates }} {{ __('advice_alert.of') }} {{ $total }} ({{ round($templates / max(1, $total) * 100) }}%) |
| **{{ __('advice_alert.period') }}** | {{ $since->format('d.m.Y H:i') }} → {{ $checkedAt->format('d.m.Y H:i') }} |

{{ __('advice_alert.causes') }}

{{ __('advice_alert.next_step') }}

```
docker exec entropiq-prod-app sh -c 'grep -h "GigaChat" storage/logs/laravel-*.log | tail -20'
docker exec -u www-data entropiq-prod-app php artisan advice:stats --days=1
```
</x-mail::message>
