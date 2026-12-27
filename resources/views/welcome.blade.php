<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="theme-color" content="#1044cc">

        <title>{{ __('We Build It | Coming soon to Geelong') }}</title>

        <link rel="icon" type="image/png" href="{{ asset('images/we-build-it-icon.png') }}">
        <link rel="apple-touch-icon" href="{{ asset('images/we-build-it-icon.png') }}">

        @fonts
        @vite('resources/css/app.css')
    </head>
    <body class="grid min-h-dvh grid-cols-1 grid-rows-[auto_1fr_auto] bg-royal text-white min-[34rem]:landscape:grid-cols-2 min-[34rem]:landscape:grid-rows-[1fr_auto]">
        <main class="flex items-center justify-center px-[7.5%] pt-[4svh] pb-[2svh] lg:landscape:not-any-pointer-coarse:pb-0">
            <div class="@container w-full max-w-[clamp(16rem,calc(42svh-2rem),36rem)] min-[34rem]:landscape:max-w-[clamp(14rem,calc(75svh-3rem),42rem)]">
                <img
                    src="{{ asset('images/we-build-it.webp') }}"
                    alt="We Build It"
                    width="1400"
                    height="260"
                    class="w-full"
                >

                <flux:text class="mt-[10cqw] font-display text-[5.5cqw] font-extrabold tracking-wide text-sunshine uppercase">
                    {{ __('Coming soon to Geelong') }}
                </flux:text>

                <flux:heading level="1" class="mt-[4cqw] font-display text-[18cqw]! leading-[1.04] font-extrabold! tracking-[-0.045em] text-white [word-spacing:0.1em] min-[34rem]:landscape:text-[13.3cqw]!">
                    <span class="mb-[0.21em] block min-[34rem]:landscape:mb-[0.12em] min-[34rem]:landscape:text-[17cqw]">Get your</span>
                    <span class="text-sunshine">weekend</span> back.
                </flux:heading>

                <flux:text class="mt-[6cqw] text-[clamp(1rem,6.6cqw,2.5rem)] leading-tight font-medium text-balance text-white">
                    {{ __('Flatpack assembly and product setup at your place.') }}
                </flux:text>

                @if (filled(config('services.facebook.page_url')))
                    <flux:button
                        :href="config('services.facebook.page_url')"
                        target="_blank"
                        rel="noopener"
                        variant="primary"
                        icon:trailing="arrow-up-right"
                        icon-trailing:class="size-[1em]!"
                        class="mt-[9cqw] h-auto! min-h-12 w-full rounded-xl! bg-sunshine! px-[6cqw]! py-[4cqw] font-display text-[6cqw]! font-extrabold! text-slate-950! hover:bg-yellow-300! focus-visible:outline-3 focus-visible:outline-offset-4 focus-visible:outline-white min-[34rem]:landscape:w-auto"
                    >
                        {{ __('Follow us on Facebook') }}
                        <span class="sr-only">{{ __('(opens in a new tab)') }}</span>
                    </flux:button>
                @endif
            </div>
        </main>

        <div class="relative min-h-[29svh] border-t-[6px] border-sunshine min-[34rem]:landscape:border-t-0 min-[34rem]:landscape:border-l-[6px] lg:landscape:not-any-pointer-coarse:row-span-2">
            <img
                src="{{ asset('images/dining-room.webp') }}"
                alt=""
                width="1122"
                height="1402"
                fetchpriority="high"
                class="absolute inset-0 size-full object-cover object-[center_58%]"
            >
        </div>

        <footer class="col-span-full mx-auto flex w-[85%] max-w-[clamp(14rem,calc(75svh-3rem),42rem)] justify-center py-2 min-[34rem]:landscape:py-1.5 lg:landscape:not-any-pointer-coarse:col-span-1 lg:landscape:not-any-pointer-coarse:justify-start lg:landscape:not-any-pointer-coarse:pt-[3svh] lg:landscape:not-any-pointer-coarse:pb-[2svh]">
            <flux:link
                href="https://lmcconsulting.au/"
                external
                rel="noopener"
                variant="subtle"
                class="inline-flex! min-h-11 items-center gap-2 rounded-sm text-sm text-white! opacity-85 transition-opacity hover:opacity-100 focus-visible:opacity-100 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-white"
            >
                {{ __('Website built by') }}
                <img src="{{ asset('images/lmc-logo-white.svg') }}" alt="LMC" width="948" height="699" class="h-8 w-auto">
                <span class="sr-only">{{ __('(opens in a new tab)') }}</span>
            </flux:link>
        </footer>
    </body>
</html>
