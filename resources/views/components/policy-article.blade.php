@props(['title', 'updated'])

<article class="mx-auto grid w-[90%] max-w-3xl gap-8 py-8 text-lg leading-relaxed text-pretty @3xl/page:gap-10 @3xl/page:py-12 @3xl/page:text-xl
    [&_section]:grid [&_section]:gap-3 [&_h2]:font-display [&_h2]:text-3xl! [&_h2]:leading-tight! [&_h2]:font-extrabold! [&_h2]:tracking-tight [&_h2]:text-slate-950 @3xl/page:[&_h2]:text-4xl!
    [&_a]:font-semibold [&_a]:text-royal! [&_a]:underline [&_a]:underline-offset-4">
    <flux:heading level="1" class="hidden print:block">{{ $title }}</flux:heading>
    <p class="text-base font-medium text-slate-700">{{ __('Last updated') }} <time datetime="{{ $updated }}">{{ Illuminate\Support\Carbon::parse($updated)->translatedFormat('j F Y') }}</time></p>

    {{ $slot }}
</article>
