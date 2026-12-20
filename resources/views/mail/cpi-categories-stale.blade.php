<x-mail::message>
# {{ __('cpi_alert.categories_heading') }}

{{ __('cpi_alert.categories_intro', ['month' => $latestTotal->format('m.Y')]) }}

| {{ __('cpi_alert.categories_column_group') }} | {{ __('cpi_alert.categories_column_latest') }} |
|---|---|
@foreach($laggingCategories as $code => $category)
| {{ $category['name'] }} ({{ $code }}) | {{ $category['latest']?->format('m.Y') ?? __('cpi_alert.stale_none') }} |
@endforeach

**{{ __('cpi_alert.time') }}:** {{ $checkedAt->format('d.m.Y H:i') }}

{{ __('cpi_alert.categories_effect') }}

{{ __('cpi_alert.categories_next_step') }}

```
php artisan cpi:sync --from=2023-01-01
```
</x-mail::message>
