<div class="space-y-6">

    {{-- Header --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-h1">{{ __('transactions.title') }}</h1>
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('recurring.index') }}"
               class="inline-flex min-h-10 items-center gap-1.5 whitespace-nowrap rounded-md border border-gray-200 px-4 text-sm font-medium text-gray-900 transition-colors hover:border-gray-900">
                <x-icons.repeat class="h-4 w-4" />
                {{ __('recurring.nav_link') }}
            </a>
            <a href="{{ route('transactions.create') }}"
               class="inline-flex min-h-10 items-center gap-1.5 whitespace-nowrap rounded-md bg-primary-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-primary-700">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                    <path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd" />
                </svg>
                {{ __('transactions.add') }}
            </a>
        </div>
    </div>

    {{-- Summary cards --}}
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <div class="rounded-xl bg-white p-4 shadow-sm">
            <p class="text-small text-gray-500">{{ __('transactions.summary_income') }}</p>
            <x-money-display :amount="$summary['income']" type="income" size="md" />
        </div>
        <div class="rounded-xl bg-white p-4 shadow-sm">
            <p class="text-small text-gray-500">{{ __('transactions.summary_expense') }}</p>
            <x-money-display :amount="$summary['expense']" type="expense" size="md" />
            @if($summary['savings'] > 0)
                <p class="mt-1 text-caption text-gray-500">
                    {{ __('transactions.summary_savings') }}
                    <x-money-display :amount="$summary['savings']" size="sm" />
                </p>
            @endif
        </div>
        <div class="rounded-xl bg-white p-4 shadow-sm">
            <p class="text-small text-gray-500">{{ __('transactions.summary_balance') }}</p>
            <x-money-display :amount="$summary['balance']" size="md" :showSign="true" />
        </div>
    </div>

    {{-- Upsell: transaction limit warning --}}
    @if($transactionsRemaining !== null && $transactionsRemaining <= 10)
        <x-upsell-banner
            :message="__('transactions.limit_warning', ['count' => $transactionsRemaining]) . ' ' . __('transactions.limit_upgrade')"
        />
    @endif

    {{-- Filters --}}
    <div class="space-y-3">

        {{-- Type tabs --}}
        <div class="flex gap-2">
            @foreach(['' => __('transactions.filter_all'), 'income' => __('transactions.filter_income'), 'expense' => __('transactions.filter_expense')] as $key => $label)
                <button
                    type="button"
                    wire:click="setType('{{ $key }}')"
                    aria-pressed="{{ $type === $key ? 'true' : 'false' }}"
                    class="min-h-10 rounded-md border px-4 text-sm transition-colors
                        {{ $type === $key
                            ? 'border-gray-900 bg-gray-900 text-white'
                            : 'border-gray-200 text-gray-900 hover:border-gray-900' }}"
                >
                    {{ $label }}
                </button>
            @endforeach
        </div>

        {{-- Period + Category + Search --}}
        <div class="flex flex-wrap items-center gap-3">
            <select
                wire:model.live="period"
                class="min-h-10 min-w-0 flex-1 rounded-md border border-gray-300 bg-white py-2 pl-3 pr-10 text-sm text-gray-900 sm:flex-none outline-none transition-colors hover:border-gray-900 focus:border-gray-900 focus:ring-2 focus:ring-primary-600/30"
            >
                <option value="week">{{ __('transactions.filter_week') }}</option>
                <option value="month">{{ __('transactions.filter_month') }}</option>
                <option value="year">{{ __('transactions.filter_year') }}</option>
                <option value="custom">{{ __('transactions.filter_custom') }}</option>
            </select>

            <select
                wire:model.live="categoryId"
                class="min-h-10 min-w-0 flex-1 rounded-md border border-gray-300 bg-white py-2 pl-3 pr-10 text-sm text-gray-900 sm:flex-none outline-none transition-colors hover:border-gray-900 focus:border-gray-900 focus:ring-2 focus:ring-primary-600/30"
            >
                <option value="0">{{ __('transactions.category') }}</option>
                @foreach($categories as $cat)
                    <option value="{{ $cat->id }}">{{ $cat->parent_id ? "\u{00A0}\u{00A0}\u{00A0}" : '' }}{{ $cat->localizedName() }}</option>
                @endforeach
            </select>

            <div class="relative min-w-0 basis-full sm:basis-auto sm:flex-1">
                <input
                    type="text"
                    wire:model.live.debounce.300ms="search"
                    placeholder="{{ __('transactions.search_placeholder') }}"
                    class="w-full rounded-md border border-gray-300 bg-white px-3 py-2 pl-9 text-sm text-gray-700 outline-none transition-all duration-200 focus:border-gray-900 focus:ring-2 focus:ring-primary-600/30"
                />
                <svg xmlns="http://www.w3.org/2000/svg" class="absolute left-3 top-2.5 h-4 w-4 text-gray-400" viewBox="0 0 20 20" fill="currentColor">
                    <path fill-rule="evenodd" d="M8 4a4 4 0 100 8 4 4 0 000-8zM2 8a6 6 0 1110.89 3.476l4.817 4.817a1 1 0 01-1.414 1.414l-4.816-4.816A6 6 0 012 8z" clip-rule="evenodd" />
                </svg>
            </div>
        </div>

        {{-- Period navigation (week / month / year) --}}
        @if(in_array($period, ['week', 'month', 'year']))
            <div class="flex items-center justify-center gap-4">
                <button
                    wire:click="prevPeriod"
                    class="flex h-11 w-11 items-center justify-center rounded-md text-gray-500 transition-colors hover:bg-gray-100 hover:text-gray-900"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M12.707 5.293a1 1 0 010 1.414L9.414 10l3.293 3.293a1 1 0 01-1.414 1.414l-4-4a1 1 0 010-1.414l4-4a1 1 0 011.414 0z" clip-rule="evenodd" />
                    </svg>
                </button>
                <span class="min-w-[160px] text-center font-serif text-lg font-semibold capitalize text-gray-900">
                    {{ $periodLabel }}
                </span>
                <button
                    wire:click="nextPeriod"
                    class="flex h-11 w-11 items-center justify-center rounded-md text-gray-500 transition-colors hover:bg-gray-100 hover:text-gray-900"
                >
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M7.293 14.707a1 1 0 010-1.414L10.586 10 7.293 6.707a1 1 0 011.414-1.414l4 4a1 1 0 010 1.414l-4 4a1 1 0 01-1.414 0z" clip-rule="evenodd" />
                    </svg>
                </button>
            </div>
        @endif

        {{-- Custom date range --}}
        @if($period === 'custom')
            <div
                wire:ignore
                x-data="{
                    fpFrom: null,
                    fpTo: null,
                    init() {
                        const inputClass = 'w-full cursor-pointer rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-gray-700 outline-none transition-all duration-200 focus:border-gray-900 focus:ring-2 focus:ring-primary-600/30';

                        this.fpFrom = flatpickr(this.$refs.customFrom, {
                            dateFormat: 'd-m-Y',
                            defaultDate: $wire.get('customFrom') || undefined,
                            locale: 'ru',
                            disableMobile: true,
                            parseDate(datestr) {
                                if (/^\d{4}-\d{2}-\d{2}$/.test(datestr)) return new Date(datestr + 'T00:00:00');
                                const [d, m, y] = datestr.split('-');
                                return new Date(y + '-' + m + '-' + d + 'T00:00:00');
                            },
                            onChange: (sel) => {
                                if (sel.length) {
                                    const d = sel[0];
                                    const iso = d.getFullYear() + '-' + String(d.getMonth()+1).padStart(2,'0') + '-' + String(d.getDate()).padStart(2,'0');
                                    $wire.set('customFrom', iso);
                                }
                            },
                        });

                        this.fpTo = flatpickr(this.$refs.customTo, {
                            dateFormat: 'd-m-Y',
                            defaultDate: $wire.get('customTo') || undefined,
                            locale: 'ru',
                            disableMobile: true,
                            parseDate(datestr) {
                                if (/^\d{4}-\d{2}-\d{2}$/.test(datestr)) return new Date(datestr + 'T00:00:00');
                                const [d, m, y] = datestr.split('-');
                                return new Date(y + '-' + m + '-' + d + 'T00:00:00');
                            },
                            onChange: (sel) => {
                                if (sel.length) {
                                    const d = sel[0];
                                    const iso = d.getFullYear() + '-' + String(d.getMonth()+1).padStart(2,'0') + '-' + String(d.getDate()).padStart(2,'0');
                                    $wire.set('customTo', iso);
                                }
                            },
                        });
                    },
                    destroy() {
                        this.fpFrom?.destroy();
                        this.fpTo?.destroy();
                    },
                }"
                class="flex items-center gap-2"
            >
                <div class="relative flex-1">
                    <input
                        type="text"
                        x-ref="customFrom"
                        readonly
                        placeholder="{{ __('transactions.filter_from') }}"
                        class="w-full cursor-pointer rounded-md border border-gray-300 bg-white px-3 py-2 pl-9 text-sm text-gray-700 outline-none transition-all duration-200 focus:border-gray-900 focus:ring-2 focus:ring-primary-600/30"
                    />
                    <svg xmlns="http://www.w3.org/2000/svg" class="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-gray-400" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M6 2a1 1 0 00-1 1v1H4a2 2 0 00-2 2v10a2 2 0 002 2h12a2 2 0 002-2V6a2 2 0 00-2-2h-1V3a1 1 0 10-2 0v1H7V3a1 1 0 00-1-1zm0 5a1 1 0 000 2h8a1 1 0 100-2H6z" clip-rule="evenodd" />
                    </svg>
                </div>
                <span class="text-sm text-gray-400">—</span>
                <div class="relative flex-1">
                    <input
                        type="text"
                        x-ref="customTo"
                        readonly
                        placeholder="{{ __('transactions.filter_to') }}"
                        class="w-full cursor-pointer rounded-md border border-gray-300 bg-white px-3 py-2 pl-9 text-sm text-gray-700 outline-none transition-all duration-200 focus:border-gray-900 focus:ring-2 focus:ring-primary-600/30"
                    />
                    <svg xmlns="http://www.w3.org/2000/svg" class="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-gray-400" viewBox="0 0 20 20" fill="currentColor">
                        <path fill-rule="evenodd" d="M6 2a1 1 0 00-1 1v1H4a2 2 0 00-2 2v10a2 2 0 002 2h12a2 2 0 002-2V6a2 2 0 00-2-2h-1V3a1 1 0 10-2 0v1H7V3a1 1 0 00-1-1zm0 5a1 1 0 000 2h8a1 1 0 100-2H6z" clip-rule="evenodd" />
                    </svg>
                </div>
            </div>
        @endif
    </div>

    {{-- Transactions list grouped by date --}}
    @if($grouped->isEmpty())
        <x-empty-state
            :title="__('transactions.no_transactions')"
            :description="__('transactions.no_transactions_cta')"
            :actionUrl="route('transactions.create')"
            :actionLabel="__('transactions.add')"
        />
    @else
        <div class="space-y-6">
            @foreach($grouped as $dateLabel => $transactions)
                <div>
                    <h3 class="border-b border-gray-900 pb-1.5 text-caption font-semibold text-gray-900">{{ $dateLabel }}</h3>
                    <div class="divide-y divide-gray-200 border-b border-gray-200">
                        @foreach($transactions as $transaction)
                            <x-transaction-row :transaction="$transaction" />
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>

        {{-- Load more --}}
        @if($hasMore)
            <div class="flex justify-center pt-2" x-intersect="$wire.loadMore()">
                <div wire:loading wire:target="loadMore" class="flex items-center gap-2 text-sm text-gray-500">
                    <svg class="h-4 w-4 animate-spin" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                    </svg>
                    {{ __('common.loading') }}
                </div>
            </div>
        @endif

        <p class="text-center text-small text-gray-500">
            {{ __('transactions.all_transactions') }}: {{ $total }}
        </p>
    @endif

</div>
