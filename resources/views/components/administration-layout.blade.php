@props(['title'])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="theme-color" content="#1044cc">
        <meta name="robots" content="noindex">
        <title>{{ $title }}</title>
        <link rel="icon" type="image/png" href="{{ asset('images/we-build-it-icon.png') }}">
        <link rel="apple-touch-icon" href="{{ asset('images/we-build-it-icon.png') }}">
        @fonts
        @vite('resources/css/app.css')
        @livewireStyles
    </head>
    <body class="min-h-svh bg-slate-50 text-slate-950 antialiased">
        <x-skip-to-content />

        <flux:sidebar sticky collapsible="mobile" class="bg-royal text-white [&_[data-flux-sidebar-item]]:min-h-12 [&_[data-content]]:text-base! [&_[data-content]]:font-semibold! [&_svg]:size-5!">
            <flux:sidebar.header>
                <a href="{{ route('administration') }}" class="px-2 py-3">
                    <img src="{{ asset('images/we-build-it.webp') }}" alt="We Build It" width="1400" height="260" class="w-40">
                </a>
                <flux:sidebar.toggle icon="x-mark" aria-label="{{ __('Close menu') }}" class="size-11! text-white! hover:bg-white/10! lg:hidden!" />
            </flux:sidebar.header>

            <flux:sidebar.nav aria-label="{{ __('Administration') }}" class="gap-1">
                @foreach ([
                    'administration' => ['squares-2x2', __('Dashboard')],
                    'administration.bookings' => ['clipboard-document-list', __('Bookings')],
                    'administration.quotes' => ['document-text', __('Quotes')],
                    'administration.enquiries' => ['chat-bubble-left-right', __('Enquiries')],
                    'administration.calendar' => ['calendar', __('Calendar')],
                ] as $route => [$icon, $label])
                    @php($current = request()->routeIs($route) || ($route !== 'administration' && request()->routeIs($route.'.*')))
                    <flux:sidebar.item :icon="$icon" :href="route($route)" :current="$current"
                        :aria-current="$current ? 'page' : null"
                        class="text-white! hover:bg-white/10! data-current:border-transparent! data-current:bg-sunshine! data-current:text-slate-950!">
                        {{ $label }}
                    </flux:sidebar.item>
                @endforeach
            </flux:sidebar.nav>

            <flux:spacer />

            <flux:sidebar.nav aria-label="{{ __('Account and website') }}" class="gap-1 border-t border-white/30 pt-4">
                <flux:sidebar.item icon="globe-alt" :href="route('home')" class="text-white! hover:bg-white/10!">
                    {{ __('View website') }}
                </flux:sidebar.item>
                <flux:sidebar.item icon="user-circle" :href="route('dashboard')" class="text-white! hover:bg-white/10!">
                    {{ __('My account') }}
                </flux:sidebar.item>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <flux:sidebar.item type="submit" icon="arrow-right-start-on-rectangle" class="cursor-pointer text-white! hover:bg-white/10!">
                        {{ __('Log out') }}
                    </flux:sidebar.item>
                </form>
            </flux:sidebar.nav>
        </flux:sidebar>

        <flux:header class="justify-between bg-royal px-[5%]! py-2 lg:hidden!">
            <img src="{{ asset('images/we-build-it.webp') }}" alt="We Build It" width="1400" height="260" class="w-36">
            <flux:sidebar.toggle icon="bars-3" aria-label="{{ __('Open menu') }}" class="size-11! text-white! hover:bg-white/10!" />
        </flux:header>

        <flux:main class="@container/page min-w-0 px-[5%]! py-6! lg:p-10!">
            <main id="main-content" tabindex="-1" @class(['mx-auto wrap-anywhere', request()->routeIs('administration.calendar') ? 'max-w-screen-2xl' : 'max-w-5xl'])>
                {{ $slot }}
            </main>
        </flux:main>

        @livewireScripts
        @fluxScripts
    </body>
</html>
