@props(['title', 'label', 'reference'])

<div class="col-span-full grid min-w-0 gap-3">
    <div class="flex items-center gap-3 @3xl/page:gap-4" role="status">
        @isset($icon)
            {{ $icon }}
        @else
            <flux:icon.check-circle variant="solid" class="size-11! shrink-0 text-emerald-700 @3xl/page:size-16!" />
        @endisset
        <flux:heading level="2" id="result-heading" tabindex="-1" class="font-display text-3xl! leading-tight font-extrabold! tracking-tight text-balance text-slate-950 focus:outline-none @3xl/page:text-4xl! @5xl/page:text-5xl! print:text-3xl!">
            {{ $title }}
        </flux:heading>
    </div>
    {{ $slot }}
    <div class="flex flex-wrap items-center gap-x-4">
        <span>{{ $label }}</span>
        <flux:input readonly copyable :value="$reference" :aria-label="$label"
            class="w-48! print:hidden! [&_button]:size-11! [&_button]:cursor-pointer [&_button]:text-royal! [&_svg]:size-6!"
            class:input="min-h-11 border-0! bg-transparent! ps-0! font-display text-xl! font-extrabold! text-royal! shadow-none!" />
        <strong class="hidden print:block">{{ $reference }}</strong>
    </div>
    {{ $additional ?? '' }}
</div>
