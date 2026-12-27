@props(['compact' => false])

<flux:button
    :href="request()->routeIs('booking') ? '#your-job' : route('booking')"
    variant="primary"
    icon:trailing="arrow-right"
    icon-trailing:class="size-[1.1em]!"
    {{ $attributes->class([
        'h-auto! max-w-full whitespace-normal! rounded-xl! bg-sunshine! font-display font-extrabold! text-slate-950! hover:bg-yellow-300! focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-white',
        'min-h-11 px-3! @max-[19rem]/page:me-auto @max-[19rem]/page:flex-1 @max-[19rem]/page:px-1! @max-[22rem]/page:[&>svg]:hidden text-sm! @min-[40rem]/page:px-6! @min-[40rem]/page:text-base!' => $compact,
        'min-h-13 px-3! text-base! @min-[22rem]/page:px-5! @5xl/page:min-h-16 @5xl/page:px-8! @5xl/page:text-xl!' => ! $compact,
    ]) }}
>
    {{ __('Book now') }}
</flux:button>
