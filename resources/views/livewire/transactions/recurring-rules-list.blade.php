<div class="space-y-6">

    {{-- Header --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-3">
            <a href="{{ route('transactions.index') }}" aria-label="{{ __('transactions.title') }}" class="flex h-11 w-11 items-center justify-center rounded-md text-gray-500 transition-colors hover:bg-gray-100 hover:text-gray-900">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                    <path fill-rule="evenodd" d="M9.707 16.707a1 1 0 01-1.414 0l-6-6a1 1 0 010-1.414l6-6a1 1 0 011.414 1.414L5.414 9H17a1 1 0 110 2H5.414l4.293 4.293a1 1 0 010 1.414z" clip-rule="evenodd" />
                </svg>
            </a>
            <h1 class="text-h1">{{ __('recurring.title') }}</h1>
        </div>
        <a href="{{ route('recurring.create') }}"
           class="inline-flex min-h-10 items-center gap-1.5 whitespace-nowrap rounded-md bg-primary-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-primary-700">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                <path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd" />
            </svg>
            {{ __('recurring.add') }}
        </a>
    </div>

    @if(session('success'))
        <div class="rounded-md border border-success-200 bg-success-50 p-4 text-sm font-medium text-success-700" role="status">
            {{ session('success') }}
        </div>
    @endif

    @if($status)
        <div class="rounded-md border border-success-200 bg-success-50 p-4 text-sm font-medium text-success-700" role="status">
            {{ $status }}
        </div>
    @endif

    @if(! $isPremium)
        <p class="text-caption text-gray-500">{{ __('recurring.free_limit_note', ['limit' => $freeLimit]) }}</p>
    @endif

    @if($rules->isEmpty())
        <x-empty-state
            :title="__('recurring.no_rules')"
            :description="__('recurring.no_rules_cta')"
            :actionUrl="route('recurring.create')"
            :actionLabel="__('recurring.add')"
        />
    @else
        <ul class="divide-y divide-gray-200 rounded-md border border-gray-200 bg-white">
            @foreach($rules as $rule)
                <li wire:key="rule-{{ $rule->id }}" @class(['flex items-center gap-3 px-3 py-3 sm:px-4', 'opacity-60' => ! $rule->is_active])>
                    <a href="{{ route('recurring.edit', $rule) }}" class="flex min-w-0 flex-1 items-center gap-3">
                        <x-category-icon :icon="$rule->category?->icon ?? '📦'" size="md" />

                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-gray-900">
                                {{ $rule->category?->localizedName() ?? __('transactions.category') }}
                            </p>
                            <p class="line-clamp-2 text-small text-gray-500">
                                @if($rule->is_active)
                                    {{ __('recurring.next_run', ['date' => $rule->next_run_at->translatedFormat('j F Y')]) }}
                                @else
                                    {{ __('recurring.paused') }}
                                @endif
                                · {{ __("transactions.interval_{$rule->interval->value}") }}
                                @if($rule->comment)
                                    · {{ $rule->comment }}
                                @endif
                            </p>
                        </div>

                        <x-money-display
                            :amount="$rule->amount"
                            :type="$rule->type->value"
                            :showSign="true"
                            size="sm"
                        />
                    </a>

                    @if($rule->is_active)
                        <button
                            type="button"
                            wire:click="pause({{ $rule->id }})"
                            aria-label="{{ __('recurring.pause') }}"
                            class="inline-flex min-h-10 min-w-10 shrink-0 items-center justify-center gap-1.5 rounded-md border border-gray-200 px-2.5 text-sm text-gray-700 transition-colors hover:border-gray-900"
                        >
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                <path d="M6 4a1 1 0 00-1 1v10a1 1 0 102 0V5a1 1 0 00-1-1zm8 0a1 1 0 00-1 1v10a1 1 0 102 0V5a1 1 0 00-1-1z" />
                            </svg>
                            <span class="hidden sm:inline">{{ __('recurring.pause') }}</span>
                        </button>
                    @else
                        <button
                            type="button"
                            wire:click="resume({{ $rule->id }})"
                            title="{{ __('recurring.resume_hint') }}"
                            aria-label="{{ __('recurring.resume') }}"
                            class="inline-flex min-h-10 min-w-10 shrink-0 items-center justify-center gap-1.5 rounded-md border border-gray-900 px-2.5 text-sm font-medium text-gray-900 transition-colors hover:bg-gray-100"
                        >
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                <path d="M6.3 3.2A1 1 0 004.8 4v12a1 1 0 001.5.8l10-6a1 1 0 000-1.7l-10-6z" />
                            </svg>
                            <span class="hidden sm:inline">{{ __('recurring.resume') }}</span>
                        </button>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

</div>
