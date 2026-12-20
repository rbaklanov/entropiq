@props(['model' => 'date', 'label' => null, 'hint' => null])

<div
    wire:ignore
    x-data="{
        fp: null,
        formatDisplay(iso) {
            if (!iso) return '';
            const [y, m, d] = iso.split('-');
            return d + '-' + m + '-' + y;
        },
        init() {
            const initial = $wire.get('{{ $model }}');
            this.$refs.dateDisplay.value = this.formatDisplay(initial);

            this.fp = flatpickr(this.$refs.dateDisplay, {
                dateFormat: 'd-m-Y',
                defaultDate: initial,
                locale: 'ru',
                disableMobile: true,
                parseDate(datestr, format) {
                    if (/^\d{4}-\d{2}-\d{2}$/.test(datestr)) {
                        return new Date(datestr + 'T00:00:00');
                    }
                    const [d, m, y] = datestr.split('-');
                    return new Date(y + '-' + m + '-' + d + 'T00:00:00');
                },
                onChange: (selectedDates) => {
                    if (selectedDates.length) {
                        const d = selectedDates[0];
                        const iso = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
                        $wire.set('{{ $model }}', iso);
                    }
                },
            });
        },
        destroy() {
            this.fp?.destroy();
        },
    }"
>
    <label class="mb-1 block text-sm font-medium text-gray-700">
        {{ $label }}
    </label>
    <div class="relative">
        <input
            type="text"
            x-ref="dateDisplay"
            readonly
            class="w-full cursor-pointer rounded-md border border-gray-300 bg-white px-4 py-3 pl-10 text-sm text-gray-700 outline-none transition-all duration-200 focus:border-gray-900 focus:ring-2 focus:ring-primary-600/30"
        />
        <svg xmlns="http://www.w3.org/2000/svg" class="pointer-events-none absolute left-3 top-3 h-5 w-5 text-gray-400" viewBox="0 0 20 20" fill="currentColor">
            <path fill-rule="evenodd" d="M6 2a1 1 0 00-1 1v1H4a2 2 0 00-2 2v10a2 2 0 002 2h12a2 2 0 002-2V6a2 2 0 00-2-2h-1V3a1 1 0 10-2 0v1H7V3a1 1 0 00-1-1zm0 5a1 1 0 000 2h8a1 1 0 100-2H6z" clip-rule="evenodd" />
        </svg>
    </div>
    @if($hint)
        <p class="mt-1 text-caption text-gray-500">{{ $hint }}</p>
    @endif
    @error($model)
        <p class="mt-1 text-sm text-danger-600">{{ $message }}</p>
    @enderror
</div>
