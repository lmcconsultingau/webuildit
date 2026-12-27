@props(['includeTravel' => false])

@php
    $prices = [
        __('1 hour') => 60,
        __('1 hour 30 minutes') => 85,
        __('2 hours') => 110,
        __('2 hours 30 minutes') => 135,
        __('3 hours') => 160,
    ];

    if ($includeTravel) {
        $prices[__('4 hours')] = 210;
    }

    $padding = $includeTravel ? 'px-2! @5xl/page:px-4!' : 'px-4! @5xl/page:px-8!';
    $column = $padding.' bg-royal py-4! text-base! font-bold! text-white! @5xl/page:text-xl!';
    $cell = $padding.' border-0! py-4! text-base! text-slate-950! @5xl/page:py-5! @5xl/page:text-xl!';
@endphp

<flux:table
    :aria-label="$includeTravel ? __('Total prices including travel') : __('Labour prices')"
    container:class="overflow-hidden rounded-2xl border border-blue-200"
    class="w-full wrap-normal whitespace-normal! @max-[19rem]/page:table-auto! @max-[16rem]/page:[&_:is(td,th)]:px-1! @max-[12rem]/page:[&_:is(td,th)]:px-0.5! @max-[12rem]/page:[&_:is(td,th)]:text-sm!"
>
    <flux:table.columns>
        <flux:table.column scope="col" :class="$column">{{ __('Time worked') }}</flux:table.column>
        @if ($includeTravel)
            <flux:table.column scope="col" align="center" class="{{ $column }} w-[28%] text-center! text-balance">{{ __('Up to 10 km') }}</flux:table.column>
            <flux:table.column scope="col" align="center" class="{{ $column }} w-1/3 text-center! text-balance">{{ __('Over 10 km to 20 km') }}</flux:table.column>
        @else
            <flux:table.column scope="col" align="end" class="{{ $column }} w-2/5">{{ __('Labour') }}</flux:table.column>
        @endif
    </flux:table.columns>
    <flux:table.rows>
        @foreach ($prices as $duration => $amount)
            <flux:table.row class="even:bg-blue-50">
                <flux:table.column scope="row" class="{{ $cell }} font-normal!">{{ $duration }}</flux:table.column>
                <flux:table.cell :align="$includeTravel ? 'center' : 'end'" class="{{ $cell }} font-bold!">{{ '$'.$amount }}</flux:table.cell>
                @if ($includeTravel)
                    <flux:table.cell align="center" class="{{ $cell }} font-bold!">{{ '$'.($amount + 15) }}</flux:table.cell>
                @endif
            </flux:table.row>
        @endforeach
    </flux:table.rows>
</flux:table>
