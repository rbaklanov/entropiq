<div class="mx-auto max-w-2xl space-y-6">

    {{-- Header --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-3">
            <a href="{{ route('settings.index') }}" aria-label="{{ __('common.settings_title') }}" class="flex h-11 w-11 items-center justify-center rounded-md text-gray-500 transition-colors hover:bg-gray-100 hover:text-gray-900">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor">
                    <path fill-rule="evenodd" d="M9.707 16.707a1 1 0 01-1.414 0l-6-6a1 1 0 010-1.414l6-6a1 1 0 011.414 1.414L5.414 9H17a1 1 0 110 2H5.414l4.293 4.293a1 1 0 010 1.414z" clip-rule="evenodd" />
                </svg>
            </a>
            <h1 class="text-h1">{{ __('categories.title') }}</h1>
        </div>
        @if($canCreate)
            <a href="{{ route('settings.categories.create') }}"
               class="inline-flex min-h-10 items-center gap-1.5 whitespace-nowrap rounded-md bg-primary-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-primary-700">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor">
                    <path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd" />
                </svg>
                {{ __('categories.add') }}
            </a>
        @endif
    </div>

    @if(session('success'))
        <div class="rounded-md border border-success-200 bg-success-50 p-4 text-sm font-medium text-success-700" role="status">
            {{ session('success') }}
        </div>
    @endif

    @if(session('error'))
        <div class="rounded-md border border-danger-200 bg-danger-50 p-4 text-sm font-medium text-danger-700" role="alert">
            {{ session('error') }}
        </div>
    @endif

    <div class="space-y-1 text-caption text-gray-500">
        <p>{{ __('categories.limit_used', ['used' => $categories->count(), 'limit' => $limit]) }}</p>
        @if(! $isPremium)
            <p>
                {{ __('categories.limit_free', ['free' => $freeLimit, 'premium' => $premiumLimit]) }}
                @if(! $canCreate)
                    <a href="{{ route('settings.subscription') }}" class="font-medium text-primary-600 hover:text-primary-700">{{ __('categories.upgrade') }}</a>
                @endif
            </p>
        @endif
    </div>

    @if($categories->isEmpty())
        <x-empty-state
            :title="__('categories.empty')"
            :description="__('categories.empty_cta')"
            :actionUrl="$canCreate ? route('settings.categories.create') : null"
            :actionLabel="$canCreate ? __('categories.add') : null"
        />
    @else
        <ul class="divide-y divide-gray-200 rounded-md border border-gray-200 bg-white">
            @foreach($categories as $category)
                <li wire:key="category-{{ $category->id }}">
                    <a href="{{ route('settings.categories.edit', $category) }}" class="flex items-center gap-3 px-3 py-3 transition-colors hover:bg-gray-50 sm:px-4">
                        <x-category-icon :icon="$category->icon" size="md" />

                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-gray-900">{{ $category->localizedName() }}</p>
                            <p class="truncate text-small text-gray-500">
                                {{ __('categories.inside', ['parent' => $category->parent?->localizedName()]) }}
                                · {{ trans_choice('categories.transactions_count', $category->transactions_count, ['count' => $category->transactions_count]) }}
                            </p>
                        </div>

                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5 shrink-0 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7" />
                        </svg>
                    </a>
                </li>
            @endforeach
        </ul>
    @endif

</div>
