@props(['title', 'highlight', 'description' => null])

<section class="bg-royal text-white print:hidden">
    <div class="mx-auto w-[90%] max-w-7xl py-5 @3xl/page:py-6">
        <flux:heading level="1" class="font-display text-[clamp(2.25rem,6vw,5rem)]! leading-[1.12] font-extrabold! tracking-[-0.04em] text-white">
            {{ $title }} <span class="text-sunshine">{{ $highlight }}</span>
        </flux:heading>
        @if ($description)
            <p class="mt-3 text-lg text-pretty @3xl/page:text-xl">{{ $description }}</p>
        @endif
    </div>
</section>
