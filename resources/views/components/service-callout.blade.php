@props(['icon', 'heading'])

<flux:callout color="emerald" {{ $attributes->class('rounded-2xl! @max-[19rem]/page:flex-col @min-[40rem]/page:items-center @min-[40rem]/page:gap-3 @min-[40rem]/page:p-5!') }}>
    <x-slot name="icon">
        <flux:icon :icon="$icon" class="size-8 text-emerald-700 @min-[40rem]/page:size-12 @5xl/page:size-14" />
    </x-slot>
    <flux:callout.heading class="font-display text-xl! font-extrabold! tracking-tight text-slate-950! @5xl/page:text-3xl!">
        {{ $heading }}
    </flux:callout.heading>
    <flux:callout.text class="text-base! text-slate-900! @min-[40rem]/page:text-lg! @5xl/page:text-xl!">
        {{ $slot }}
    </flux:callout.text>
</flux:callout>
