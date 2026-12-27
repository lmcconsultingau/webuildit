@props(['active', 'heading', 'subheading'])

<div class="mx-auto grid w-[90%] max-w-5xl grid-cols-1 gap-6 py-7 [--color-accent:var(--color-royal)] [--color-accent-content:var(--color-royal)] @3xl/page:gap-8 @3xl/page:py-10">
    <div>
        <flux:button :href="route('dashboard')" variant="ghost" icon="arrow-left" class="-ms-3 min-h-11 text-base! font-semibold! text-royal! hover:bg-blue-50!">
            {{ __('Back to My account') }}
        </flux:button>

        <flux:navbar aria-label="{{ __('Account settings') }}" class="mt-3 gap-2 border-b border-slate-300 py-3!">
            @foreach (['profile.edit' => __('Profile'), 'security.edit' => __('Security')] as $route => $label)
                <flux:navbar.item :href="route($route)" :current="$route === $active"
                    :aria-current="$route === $active ? 'page' : null"
                    class="h-11! font-display text-lg! font-extrabold! text-slate-700 hover:bg-blue-50! data-current:text-royal! data-current:after:h-1!">
                    {{ $label }}
                </flux:navbar.item>
            @endforeach
        </flux:navbar>
    </div>

    <div>
        <flux:heading level="2" class="font-display text-3xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-4xl!">
            {{ $heading }}
        </flux:heading>
        <p class="mt-2 text-pretty @3xl/page:text-lg">{{ $subheading }}</p>
    </div>

    <div class="grid min-w-0 grid-cols-1 gap-8 [&_[data-flux-label]]:font-display [&_[data-flux-label]]:text-lg! [&_[data-flux-label]]:font-extrabold! [&_[data-flux-label]]:text-slate-950
        [&_input[data-flux-control]]:min-h-12 [&_input[data-flux-control]]:text-base! [&_input[data-flux-control]:not([data-invalid])]:border-slate-400 [&_[data-flux-error]]:text-red-700">
        {{ $slot }}
    </div>
    <flux:toast.group>
        <flux:toast />
    </flux:toast.group>
</div>
