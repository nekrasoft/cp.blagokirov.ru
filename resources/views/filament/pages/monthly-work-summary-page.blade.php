<x-filament-panels::page>
    <x-filament::section
        :heading="'Итоги за ' . $summary['period_label']"
        description="Историческая сводка по количеству, объему, выручке и поступлениям."
    >
        <form method="get" class="mb-5 max-w-xs">
            <label for="period" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">Период</label>
            <x-filament::input.wrapper>
                <x-filament::input.select id="period" name="period" onchange="this.form.submit()">
                    <option value="month" @selected($selectedPeriod === 'month')>Месяц</option>
                    <option value="year" @selected($selectedPeriod === 'year')>Год</option>
                </x-filament::input.select>
            </x-filament::input.wrapper>

            @if ($selectedPeriod === 'year')
                <label for="year" class="mb-1 mt-3 block text-sm font-medium text-gray-700 dark:text-gray-200">Год</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="year" name="year" onchange="this.form.submit()">
                        @foreach ($yearOptions as $value => $label)
                            <option value="{{ $value }}" @selected((string) $value === $selectedYear)>{{ $label }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
                <input type="hidden" name="month" value="{{ $selectedMonth }}">
            @else
            <input type="hidden" name="year" value="{{ $selectedYear }}">
            <label for="month" class="mb-1 mt-3 block text-sm font-medium text-gray-700 dark:text-gray-200">
                Месяц
            </label>

            <x-filament::input.wrapper>
                <x-filament::input.select
                    id="month"
                    name="month"
                    onchange="this.form.submit()"
                >
                    @foreach ($monthOptions as $value => $label)
                        <option value="{{ $value }}" @selected($value === $selectedMonth)>
                            {{ $label }}
                        </option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            @endif
        </form>

        @include('filament.dashboard.partials.monthly-work-summary-table', ['summary' => $summary])
    </x-filament::section>
</x-filament-panels::page>
