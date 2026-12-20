<div class="mx-auto max-w-lg space-y-6">

    {{-- Header --}}
    <div class="flex items-center gap-3">
        <a href="{{ route('recurring.index') }}" aria-label="{{ __('recurring.title') }}" class="flex h-11 w-11 items-center justify-center rounded-md text-gray-500 transition-colors hover:bg-gray-100 hover:text-gray-900">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                <path fill-rule="evenodd" d="M9.707 16.707a1 1 0 01-1.414 0l-6-6a1 1 0 010-1.414l6-6a1 1 0 011.414 1.414L5.414 9H17a1 1 0 110 2H5.414l4.293 4.293a1 1 0 010 1.414z" clip-rule="evenodd" />
            </svg>
        </a>
        <h1 class="text-h2">
            {{ $isEditing ? __('recurring.edit') : __('recurring.create_title') }}
        </h1>
    </div>

    <form wire:submit="save" class="space-y-6">

        {{-- Type tabs --}}
        <div class="flex gap-2">
            <button
                type="button"
                wire:click="setType('expense')"
                @class([
                    'min-h-12 flex-1 rounded-md border text-center text-sm font-semibold transition-colors',
                    'border-gray-900 bg-gray-900 text-white' => $type === 'expense',
                    'border-gray-200 bg-white text-gray-900 hover:border-gray-900' => $type !== 'expense',
                ])
            >
                {{ __('transactions.expense') }}
            </button>
            <button
                type="button"
                wire:click="setType('income')"
                @class([
                    'min-h-12 flex-1 rounded-md border text-center text-sm font-semibold transition-colors',
                    'border-success-600 bg-success-600 text-white' => $type === 'income',
                    'border-gray-200 bg-white text-gray-900 hover:border-gray-900' => $type !== 'income',
                ])
            >
                {{ __('transactions.income') }}
            </button>
        </div>

        {{-- Amount --}}
        <div>
            <div class="relative">
                <input
                    type="text"
                    inputmode="decimal"
                    wire:model.live="amountDisplay"
                    placeholder="0"
                    class="w-full rounded-md border border-gray-300 bg-white py-5 text-center text-number-lg outline-none transition-all duration-200 focus:border-gray-900 focus:ring-2 focus:ring-primary-600/30 {{ $type === 'income' ? 'text-success-600' : 'text-gray-900' }}"
                />
                <span class="pointer-events-none absolute right-6 top-1/2 -translate-y-1/2 font-serif text-2xl font-semibold text-gray-500" aria-hidden="true">₽</span>
            </div>
            @error('amount')
                <p class="mt-1 text-center text-sm text-danger-600">{{ $message }}</p>
            @enderror
        </div>

        {{-- Category grid --}}
        <div>
            <label class="mb-2 block text-sm font-medium text-gray-700">
                {{ __('transactions.category') }}
            </label>
            <x-category-grid :categories="$categories" :selected="$categoryId" />
            @error('categoryId')
                <p class="mt-1 text-sm text-danger-600">{{ $message }}</p>
            @enderror
        </div>

        {{-- Interval --}}
        <div>
            <label for="recurring-interval" class="mb-1 block text-sm font-medium text-gray-700">
                {{ __('recurring.interval') }}
            </label>
            <select
                id="recurring-interval"
                wire:model.live="interval"
                class="w-full rounded-md border border-gray-300 bg-white py-3 pl-4 pr-10 text-sm text-gray-900 outline-none transition-colors hover:border-gray-900 focus:border-gray-900 focus:ring-2 focus:ring-primary-600/30"
            >
                @foreach($intervals as $option)
                    <option value="{{ $option->value }}">
                        {{ __("transactions.interval_{$option->value}") }}
                    </option>
                @endforeach
            </select>
            @if(in_array($interval, ['monthly', 'yearly'], true))
                <p class="mt-1 text-caption text-gray-500">{{ __('recurring.anchor_hint') }}</p>
            @endif
        </div>

        <x-date-input
            model="date"
            :label="$isEditing ? __('recurring.next_run_date') : __('recurring.start_date')"
            :hint="$isEditing ? null : __('recurring.start_date_hint')"
        />

        {{-- Comment --}}
        <div>
            <label for="recurring-comment" class="mb-1 block text-sm font-medium text-gray-700">
                {{ __('transactions.comment') }}
            </label>
            <textarea
                id="recurring-comment"
                wire:model="comment"
                rows="2"
                class="w-full rounded-md border border-gray-300 bg-white px-4 py-3 text-sm text-gray-700 outline-none transition-all duration-200 focus:border-gray-900 focus:ring-2 focus:ring-primary-600/30"
            ></textarea>
            @error('comment')
                <p class="mt-1 text-sm text-danger-600">{{ $message }}</p>
            @enderror
        </div>

        @if($isEditing && ! $isActive)
            <p class="text-caption text-gray-500">{{ __('recurring.paused') }}. {{ __('recurring.resume_hint') }}</p>
        @endif

        {{-- Submit --}}
        <button
            type="submit"
            class="w-full rounded-xl bg-primary-600 py-4 text-center text-sm font-semibold text-white shadow-md transition hover:bg-primary-700 disabled:opacity-50"
            wire:loading.attr="disabled"
        >
            <span wire:loading.remove wire:target="save">{{ __('transactions.save') }}</span>
            <span wire:loading wire:target="save">{{ __('common.loading') }}</span>
        </button>

        @if($isEditing)
            <button
                type="button"
                wire:click="delete"
                wire:confirm="{{ __('recurring.delete_confirm') }}"
                wire:loading.attr="disabled"
                class="flex w-full items-center justify-center gap-2 rounded-xl py-3 text-sm font-semibold text-danger-600 transition hover:bg-danger-50 disabled:opacity-50"
            >
                {{ __('recurring.delete') }}
            </button>
        @endif

    </form>

</div>
