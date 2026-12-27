<flux:button
    :href="route('quote')"
    variant="primary"
    icon:trailing="arrow-right"
    icon-trailing:class="size-[1.1em]!"
    class="mt-5 h-auto! min-h-12 max-w-full rounded-xl! bg-royal! px-5! py-2! text-balance whitespace-normal! @max-[16rem]/page:px-2! font-display text-base! font-extrabold! text-white! hover:bg-blue-800! focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-royal @3xl/page:min-h-[clamp(3rem,4vw,3.5rem)] @3xl/page:w-full @3xl/page:text-[clamp(1rem,1.5vw,1.25rem)]!"
>
    {{ __('Request a free quote') }}
</flux:button>
