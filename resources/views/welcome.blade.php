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
    <body class="bg-royal text-white">
        <main class="grid min-h-dvh grid-rows-[auto_1fr] min-[34rem]:landscape:grid-cols-2 min-[34rem]:landscape:grid-rows-1">
            <div class="flex items-center justify-center px-[7.5%] py-[4svh]">
                <div class="@container w-full max-w-[clamp(16rem,40svh,36rem)] min-[34rem]:landscape:max-w-[clamp(16rem,73svh,42rem)]">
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
                        <span class="block min-[34rem]:landscape:text-[17cqw]">Get your</span>
                        <span class="text-sunshine">weekend</span> back.
                    </flux:heading>

                    <flux:text class="mt-[6cqw] text-[clamp(1rem,6.6cqw,2.5rem)] leading-tight font-medium text-balance text-white">
                        {{ __('Flat-pack assembly and product setup at your place.') }}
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
                        </flux:button>
                    @endif
                </div>
            </div>

            <div class="relative min-h-[30svh] border-t-[6px] border-sunshine min-[34rem]:landscape:border-t-0 min-[34rem]:landscape:border-l-[6px]">
                <img
                    src="{{ asset('images/dining-room.webp') }}"
                    alt=""
                    width="1122"
                    height="1402"
                    fetchpriority="high"
                    class="absolute inset-0 size-full object-cover object-[center_58%]"
                >
            </div>
        </main>
    </body>
</html>
