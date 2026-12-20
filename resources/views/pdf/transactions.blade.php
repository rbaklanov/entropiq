@php($currencySign = fn (string $code): string => $code === 'RUB' ? '<span class="currency">₽</span>' : e($code))
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('export.pdf_title') }}</title>
    <style>
        /* DomPDF reads TTF only; the files carry Latin and Cyrillic. Colours mirror the "Paper and ink" tokens. */
        @font-face { font-family: 'Golos Text'; font-weight: 400; src: url("{{ resource_path('fonts/GolosText-Regular.ttf') }}") format('truetype'); }
        @font-face { font-family: 'Golos Text'; font-weight: 600; src: url("{{ resource_path('fonts/GolosText-SemiBold.ttf') }}") format('truetype'); }
        @font-face { font-family: 'Literata'; font-weight: 400; src: url("{{ resource_path('fonts/Literata-Regular.ttf') }}") format('truetype'); }
        @font-face { font-family: 'Literata'; font-weight: 600; src: url("{{ resource_path('fonts/Literata-SemiBold.ttf') }}") format('truetype'); }

        @page { margin: 28px 32px; }
        body { font-family: 'Golos Text', 'DejaVu Sans', sans-serif; font-size: 10px; color: #1e1a15; }
        {{-- Golos Text and Literata have no ruble sign, the bundled DejaVu Sans has it. --}}
        .currency { font-family: 'DejaVu Sans', sans-serif; font-weight: normal; }
        .wordmark { font-family: 'Literata', 'DejaVu Serif', serif; font-size: 14px; font-weight: 600; margin: 0 0 14px; }
        .wordmark span { color: #a3431f; }
        h1 { font-family: 'Literata', 'DejaVu Serif', serif; font-size: 20px; font-weight: 600; margin: 0 0 4px; }
        .muted { color: #5c544a; }
        .summary { margin: 14px 0 10px; width: 100%; border-collapse: collapse; }
        .summary td { padding: 8px 10px 8px 0; border-top: 1px solid #1e1a15; vertical-align: top; }
        .summary .label { display: block; color: #5c544a; font-size: 9px; }
        .summary .value { font-family: 'Literata', 'DejaVu Serif', serif; font-size: 14px; font-weight: 600; }
        {{-- Fixed layout with set widths keeps the column grid identical across the row chunks below. --}}
        table.rows { width: 100%; border-collapse: collapse; table-layout: fixed; }
        table.rows.first { margin-top: 6px; }
        table.rows .col-date { width: 13%; }
        table.rows .col-type { width: 10%; }
        table.rows .col-category { width: 22%; }
        table.rows .col-amount { width: 19%; }
        table.rows .col-comment { width: 36%; }
        table.rows th { text-align: left; font-weight: 600; padding: 5px 6px 5px 0; border-bottom: 1px solid #1e1a15; }
        table.rows td { padding: 5px 6px 5px 0; border-bottom: 1px solid #d9cfbe; }
        table.rows .num { text-align: right; white-space: nowrap; padding-right: 16px; }
        .income { color: #2f6b3f; }
    </style>
</head>
<body>
    <p class="wordmark">entropiq<span>.</span></p>
    <h1>{{ __('export.pdf_title') }}</h1>
    <div class="muted">
        @if($from || $to)
            {{ __('export.period') }}:
            {{ $from?->format('d.m.Y') ?? '…' }} — {{ $to?->format('d.m.Y') ?? '…' }}.
        @else
            {{ __('export.period_all') }}.
        @endif
        {{ __('export.generated') }}: {{ $generatedAt->format('d.m.Y H:i') }}
    </div>
    @if($totalCount > $transactions->count())
        <p class="muted">{{ __('export.pdf_truncated', ['shown' => number_format($transactions->count(), 0, ',', ' '), 'total' => number_format($totalCount, 0, ',', ' ')]) }}</p>
    @endif

    <table class="summary">
        <tr>
            <td><span class="label">{{ __('export.income') }}</span><span class="value income">{{ number_format($income / 100, 2, ',', ' ') }} {!! $currencySign($currency) !!}</span></td>
            <td><span class="label">{{ __('export.expense') }}</span><span class="value">{{ number_format($expense / 100, 2, ',', ' ') }} {!! $currencySign($currency) !!}</span></td>
            @if($savings > 0)
                <td><span class="label">{{ __('export.savings') }}</span><span class="value">{{ number_format($savings / 100, 2, ',', ' ') }} {!! $currencySign($currency) !!}</span></td>
            @endif
            <td><span class="label">{{ __('export.balance') }}</span><span class="value">{{ $balance < 0 ? '−' : '' }}{{ number_format(abs($balance) / 100, 2, ',', ' ') }} {!! $currencySign($currency) !!}</span></td>
        </tr>
    </table>

    {{-- DomPDF holds the whole cell map of a table in memory; one table of 1 200 rows took about 340 MB. Short tables keep it flat. --}}
    @foreach($transactions->chunk(100) as $chunk)
    <table @class(['rows', 'first' => $loop->first])>
        <colgroup>
            <col class="col-date">
            <col class="col-type">
            <col class="col-category">
            <col class="col-amount">
            <col class="col-comment">
        </colgroup>
        @if($loop->first)
            <thead>
                <tr>
                    <th class="col-date">{{ __('export.date') }}</th>
                    <th class="col-type">{{ __('export.type') }}</th>
                    <th class="col-category">{{ __('export.category') }}</th>
                    <th class="col-amount num">{{ __('export.amount') }}</th>
                    <th class="col-comment">{{ __('export.comment') }}</th>
                </tr>
            </thead>
        @endif
        <tbody>
            @foreach($chunk as $transaction)
                @php($isIncome = $transaction->type === \App\Enums\TransactionType::Income)
                <tr>
                    <td>{{ $transaction->date->format('d.m.Y') }}</td>
                    <td>{{ $isIncome ? __('export.income') : __('export.expense') }}</td>
                    <td>{{ $transaction->category->localizedName() }}</td>
                    <td class="num {{ $isIncome ? 'income' : '' }}">
                        {{ $isIncome ? '+' : '−' }}{{ number_format($transaction->amount / 100, 2, ',', ' ') }} {!! $currencySign($transaction->currency_code) !!}
                    </td>
                    <td>{{ $transaction->comment }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @endforeach
</body>
</html>
