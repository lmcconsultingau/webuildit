@props([
    'title', 'headingId', 'description', 'action', 'submitLabel', 'submitTest',
    'status' => session('status'),
])

<x-site-layout :title="$title" centered>
    <div class="mx-auto grid w-[90%] max-w-7xl gap-10 py-8 @3xl/page:grid-cols-2 @3xl/page:py-12 @5xl/page:gap-16 @5xl/page:py-16">
        <section aria-labelledby="{{ $headingId }}" {{ $attributes->class('mx-auto w-full max-w-md min-w-0 [--color-accent:var(--color-royal)] [--color-accent-content:var(--color-royal)]') }}>
            <flux:heading level="1" :id="$headingId"
                class="font-display text-[clamp(2rem,8.5vw,3rem)]! leading-[1.12] font-extrabold! tracking-tight text-slate-950 @3xl/page:text-[clamp(2.5rem,5vw,3.5rem)]!">
                {{ $heading }}
            </flux:heading>
            <p class="mt-3 text-lg text-pretty @3xl/page:text-xl">{{ $description }}</p>

            <x-auth-session-status role="status" class="mt-5 text-base! text-green-800!" :status="$status" />

            <form method="POST" action="{{ $action }}"
                class="mt-7 grid gap-5 [&_[data-flux-error]]:text-red-700 [&_input[data-flux-control]]:min-h-12 [&_input[data-flux-control]]:text-base! [&_input[data-flux-control]:not([data-invalid])]:border-slate-500">
                @csrf

                {{ $slot }}

                <flux:button variant="primary" type="submit" icon:trailing="arrow-right" :data-test="$submitTest"
                    class="min-h-14 w-full cursor-pointer rounded-xl! bg-sunshine! font-display text-lg! font-extrabold! text-slate-950! hover:bg-yellow-300! focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-royal">
                    {{ $submitLabel }}
                </flux:button>
            </form>

            {{ $footer ?? '' }}
        </section>

        <div class="relative hidden overflow-hidden rounded-2xl @3xl/page:block">
            <img src="{{ asset('images/dining-room.webp') }}" alt="" width="1122" height="1402" loading="lazy"
                class="absolute inset-0 size-full object-cover" />
        </div>
    </div>
</x-site-layout>
