<div class="mx-auto max-w-lg space-y-6">

    {{-- Header --}}
    <div class="flex items-center gap-3">
        <a href="{{ route('settings.categories.index') }}" aria-label="{{ __('categories.title') }}" class="flex h-11 w-11 items-center justify-center rounded-md text-gray-500 transition-colors hover:bg-gray-100 hover:text-gray-900">
            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                <path fill-rule="evenodd" d="M9.707 16.707a1 1 0 01-1.414 0l-6-6a1 1 0 010-1.414l6-6a1 1 0 011.414 1.414L5.414 9H17a1 1 0 110 2H5.414l4.293 4.293a1 1 0 010 1.414z" clip-rule="evenodd" />
            </svg>
        </a>
        <h1 class="text-h2">
            {{ $isEditing ? __('categories.edit_title') : __('categories.create_title') }}
        </h1>
    </div>

    <form wire:submit="save" class="space-y-6">

        {{-- Type tabs: fixed once created, its transactions already have this type --}}
        @unless($isEditing)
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
        @endunless

        {{-- Name --}}
        <div>
            <label for="category-name" class="mb-1 block text-sm font-medium text-gray-700">
                {{ __('categories.name') }}
            </label>
            <input
                id="category-name"
                type="text"
                wire:model="name"
                maxlength="40"
                placeholder="{{ $type === 'income' ? __('categories.name_placeholder_income') : __('categories.name_placeholder') }}"
                class="w-full rounded-md border border-gray-300 bg-white px-4 py-3 text-sm text-gray-900 outline-none transition-all duration-200 focus:border-gray-900 focus:ring-2 focus:ring-primary-600/30"
            />
            @error('name')
                <p class="mt-1 text-sm text-danger-600">{{ $message }}</p>
            @enderror
        </div>

        {{-- Parent --}}
        <div>
            <label class="mb-1 block text-sm font-medium text-gray-700">
                {{ __('categories.parent') }}
            </label>
            @if($type === 'expense')
                <p class="mb-2 text-caption text-gray-500">{{ __('categories.parent_hint') }}</p>
            @endif
            <x-category-grid :categories="$parents" :selected="$parentId" />
            @error('parentId')
                <p class="mt-1 text-sm text-danger-600">{{ $message }}</p>
            @enderror
        </div>

        {{-- Icon --}}
        <div>
            <label class="mb-2 block text-sm font-medium text-gray-700">
                {{ __('categories.icon') }}
            </label>
            <div class="grid grid-cols-6 gap-2 sm:grid-cols-8">
                @foreach($icons as $key)
                    @php $isSelected = $icon === $key; @endphp
                    <button
                        type="button"
                        wire:click="selectIcon(@js($key))"
                        aria-pressed="{{ $isSelected ? 'true' : 'false' }}"
                        @class([
                            'flex aspect-square min-h-11 items-center justify-center rounded-md border transition-colors',
                            'border-gray-900 bg-gray-900 text-white' => $isSelected,
                            'border-gray-200 bg-white text-gray-900 hover:border-gray-900' => ! $isSelected,
                        ])
                    >
                        <x-category-glyph :icon="$key" class="h-5 w-5" />
                    </button>
                @endforeach
            </div>
            @error('icon')
                <p class="mt-1 text-sm text-danger-600">{{ $message }}</p>
            @enderror
        </div>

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
                wire:confirm="{{ __('categories.delete_confirm', ['parent' => $savedParentName]) }}"
                wire:loading.attr="disabled"
                class="flex w-full items-center justify-center gap-2 rounded-xl py-3 text-sm font-semibold text-danger-600 transition hover:bg-danger-50 disabled:opacity-50"
            >
                {{ __('categories.delete') }}
            </button>
        @endif

    </form>

</div>
