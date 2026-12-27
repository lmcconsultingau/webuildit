<flux:table aria-label="{{ __('Deposit refunds') }}"
    container:class="min-w-0 overflow-hidden rounded-2xl bg-white"
    class="w-full wrap-normal whitespace-normal! @max-[19rem]/page:table-auto! @max-[16rem]/page:[&_:is(td,th)]:px-1! @max-[12rem]/page:[&_:is(td,th)]:px-0.5! @max-[12rem]/page:[&_:is(td,th)]:text-sm!">
    <flux:table.columns>
        <flux:table.column scope="col" class="bg-sunshine px-4! py-4! text-base! font-bold! text-slate-950! @5xl/page:px-8! @5xl/page:text-xl!">
            {{ __('Cancellation') }}
        </flux:table.column>
        <flux:table.column scope="col" align="end" class="w-1/3 bg-sunshine px-4! py-4! text-end! text-base! font-bold! text-slate-950! @5xl/page:px-8! @5xl/page:text-xl!">
            {{ __('Your refund') }}
        </flux:table.column>
    </flux:table.columns>
    <flux:table.rows>
        @foreach ([
            __('More than 24 hours notice') => '$20',
            __('4 to 24 hours notice') => '$10',
            __('Less than 4 hours notice') => '$0',
            __('We cancel your booking') => '$20',
        ] as $cancellation => $refund)
            <flux:table.row class="even:bg-blue-50">
                <flux:table.column scope="row" class="border-0! px-4! py-4! text-base! font-normal! text-slate-950! @5xl/page:px-8! @5xl/page:py-5! @5xl/page:text-xl!">
                    {{ $cancellation }}
                </flux:table.column>
                <flux:table.cell align="end" class="border-0! px-4! py-4! text-base! font-bold! text-slate-950! @5xl/page:px-8! @5xl/page:py-5! @5xl/page:text-xl!">
                    {{ $refund }}
                </flux:table.cell>
            </flux:table.row>
        @endforeach
    </flux:table.rows>
</flux:table>
