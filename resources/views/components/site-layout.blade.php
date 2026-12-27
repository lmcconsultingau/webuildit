@props(['title' => 'We Build It', 'withMap' => false, 'centered' => false])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="has-[dialog[open]_#service-area-map]:[scrollbar-gutter:auto]!">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="theme-color" content="#1044cc">
        <title>{{ $title }}</title>
        @php
            $pageRoute = Route::currentRouteName();
            $metaDescription = match ($pageRoute) {
                'home' => __('We assemble flatpack furniture and set up products in homes across Geelong and nearby suburbs. We take the packaging away and recycle as much as we can.'),
                'pricing' => __('We charge $60 for the first hour and $50 per hour after that, billed by the minute. Check travel fees, deposit refunds and payment options.'),
                'booking' => __('Book a visit in Geelong for flatpack assembly, product setup or both. Tell us about the job, choose a time and review your estimated cost.'),
                'quote' => __('Get a free quote for flatpack assembly or product setup in Geelong. Send us a photo or product link to help us estimate the time and cost.'),
                'contact' => __('Ask us about our services or get help with a booking or quote. We’ll reply within one business day after you confirm your email address.'),
                'privacy' => __('Find out how we use your contact details and job photos, how long we keep them and how to ask us to update or delete your information.'),
                'terms' => __('Read our terms for quotes and bookings, including when your visit is confirmed, how we charge for extra time and what happens if you cancel or reschedule.'),
                default => null,
            };
            $privateForm = request()->routeIs('booking', 'quote', 'contact')
                && request()->hasAny(['draft', 'reference', 'quote', 'repeat', 'booking', 'change']);
        @endphp
        @if (! $metaDescription || $privateForm)
            <meta name="robots" content="noindex">
        @endif
        @if ($metaDescription)
            <meta name="description" content="{{ $metaDescription }}">
            <link rel="canonical" href="{{ route($pageRoute) }}">
        @endif
        <link rel="icon" type="image/png" href="{{ asset('images/we-build-it-icon.png') }}">
        <link rel="apple-touch-icon" href="{{ asset('images/we-build-it-icon.png') }}">

        @fonts
        @vite($withMap ? ['resources/css/app.css', 'resources/js/service-area-map.js'] : 'resources/css/app.css')
        @livewireStyles
    </head>
    <body id="top" @class(['@container/page bg-white text-slate-950 antialiased', 'flex min-h-svh flex-col' => $centered || request()->routeIs('dashboard')])>
        <x-skip-to-content />

        @php
            $home = request()->routeIs('home') ? '' : route('home');
            $currentUrl = url()->current();
            $signedIn = auth()->check();
            $accountUrl = route($signedIn ? 'dashboard' : 'login');
            $accountLabel = $signedIn ? __('My account') : __('Log in');
            $navigation = [
                $home.'#services' => __('Services'),
                route('pricing') => __('Pricing'),
                $home.'#service-area' => __('Service area'),
                (request()->routeIs('home', 'pricing') ? '' : $home).'#faqs' => __('FAQs'),
                $accountUrl => $accountLabel,
            ];
        @endphp

        <flux:header class="border-b border-white/25 bg-royal px-0! text-white">
            <div class="mx-auto flex w-[90%] max-w-7xl items-center gap-2 py-3 @max-[19rem]/page:flex-wrap @3xl/page:gap-5 @5xl/page:py-4">
                <a href="{{ $home ?: '#top' }}" class="me-auto w-[clamp(7rem,34vw,13rem)] @max-[19rem]/page:mx-auto @max-[19rem]/page:w-full @3xl/page:w-[19%]">
                    <img src="{{ asset('images/we-build-it.webp') }}" alt="We Build It" width="1400" height="260" class="mx-auto w-full @max-[19rem]/page:max-w-44">
                </a>

                <flux:navbar aria-label="{{ __('Main navigation') }}" class="flex-1 gap-1 py-0! pointer-coarse:hidden @max-5xl/page:hidden @6xl/page:gap-4 @7xl/page:gap-8">
                    @foreach ($navigation as $href => $label)
                        <flux:navbar.item :href="$href" :current="$href === $currentUrl"
                            :aria-current="$href === $currentUrl ? 'page' : null"
                            class="h-11! text-lg! font-semibold! whitespace-nowrap text-white! first:ms-auto last:ms-auto hover:bg-white/10! data-current:after:bg-sunshine!">
                            {{ $label }}
                        </flux:navbar.item>
                    @endforeach
                </flux:navbar>

                <x-book-button compact />

                <flux:dropdown position="bottom" align="end">
                    <flux:button variant="ghost" icon="bars-3" aria-label="{{ __('Menu') }}" class="size-11! text-white! hover:bg-white/10! @5xl/page:not-pointer-coarse:hidden!" />
                    <flux:navmenu class="min-w-[min(12rem,90vw)]! max-w-[90vw]">
                        @foreach ($navigation as $href => $label)
                            <flux:navmenu.item :href="$href" :aria-current="$href === $currentUrl ? 'page' : null" class="min-h-11 text-base!">
                                {{ $label }}
                            </flux:navmenu.item>
                        @endforeach
                    </flux:navmenu>
                </flux:dropdown>
            </div>
        </flux:header>

        <main id="main-content" tabindex="-1" @class(['wrap-anywhere grow', 'content-center' => $centered])>
            {{ $slot }}

            @if (request()->routeIs('home', 'pricing'))
                <section class="bg-royal py-10 @5xl/page:py-14">
                    <div class="mx-auto flex w-[90%] max-w-7xl flex-col items-start justify-between gap-7 @min-[40rem]/page:flex-row @min-[40rem]/page:items-center">
                        <flux:heading level="2" class="font-display text-[clamp(1.5rem,11.25vw,2.25rem)]! leading-[1.14] font-extrabold! tracking-tight text-white @5xl/page:text-6xl!">
                            {{ __('Ready to get your') }}<br>
                            <span class="text-sunshine">{{ __('weekend') }}</span> {{ __('back?') }}
                        </flux:heading>
                        <x-book-button />
                    </div>
                </section>
            @endif
        </main>

        <footer class="bg-[#07152f] py-9 text-white">
            <div class="mx-auto flex w-[90%] max-w-7xl flex-col items-center justify-between gap-5 @5xl/page:flex-row">
                <a href="{{ $home ?: '#top' }}" class="w-44 max-w-full @5xl/page:w-52">
                    <img src="{{ asset('images/we-build-it.webp') }}" alt="We Build It" width="1400" height="260" class="w-full">
                </a>
                <nav aria-label="{{ __('Footer') }}" class="flex flex-wrap items-center justify-center gap-x-5 @min-[40rem]/page:gap-x-8">
                    <flux:link :href="$accountUrl" :aria-current="$accountUrl === $currentUrl ? 'page' : null" variant="ghost" class="inline-flex! min-h-11 items-center text-white!">{{ $accountLabel }}</flux:link>
                    <flux:link :href="route('contact')" variant="ghost" class="inline-flex! min-h-11 items-center text-white!">{{ __('Contact') }}</flux:link>
                    @if (filled(config('services.facebook.page_url')))
                        <flux:link :href="config('services.facebook.page_url')" external rel="noopener" variant="ghost" class="inline-flex! min-h-11 items-center text-white!">
                            {{ __('Facebook') }}
                            <span class="sr-only">{{ __('(opens in a new tab)') }}</span>
                        </flux:link>
                    @endif
                    <flux:link :href="route('privacy')" variant="ghost" class="inline-flex! min-h-11 items-center text-white!">{{ __('Privacy') }}</flux:link>
                    <flux:link :href="route('terms')" variant="ghost" class="inline-flex! min-h-11 items-center text-white!">{{ __('Terms') }}</flux:link>
                </nav>
                <flux:link href="https://lmcconsulting.au/" external rel="noopener" variant="subtle" class="inline-flex! min-h-11 items-center gap-2 rounded-sm text-sm text-white! opacity-85 transition-opacity hover:opacity-100 focus-visible:opacity-100 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-white">
                    {{ __('Website built by') }}
                    <img src="{{ asset('images/lmc-logo-white.svg') }}" alt="LMC" width="948" height="699" class="h-8 w-auto">
                    <span class="sr-only">{{ __('(opens in a new tab)') }}</span>
                </flux:link>
            </div>
        </footer>

        @if ($withMap)
            <x-service-area-map />
        @endif

        @livewireScripts
        @fluxScripts
    </body>
</html>
