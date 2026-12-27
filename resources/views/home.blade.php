<x-site-layout :title="__('We Build It | Flatpack assembly and product setup in Geelong')" with-map>
    <section class="grid grid-cols-1 bg-royal text-white @3xl/page:grid-cols-2">
        <div class="@container mx-auto w-[90%] max-w-xl self-center py-10 @min-[40rem]/page:py-14 @3xl/page:ms-[max(10%,calc(100%-40rem))] @3xl/page:me-0 @3xl/page:w-[84%] @5xl/page:py-20 @7xl/page:py-24">
            <flux:heading level="1" class="font-display text-[max(2rem,13.3cqw)]! leading-[1.04] font-extrabold! tracking-[-0.045em] text-white [word-spacing:0.1em]">
                <span class="mb-[0.15em] block">Get your</span>
                <span class="text-sunshine">weekend</span> back.
            </flux:heading>
            <flux:text class="mt-6 max-w-[26ch] text-[clamp(1.25rem,6cqw,2.125rem)] leading-tight font-medium text-balance text-white @5xl/page:mt-9">
                {{ __('Flatpack assembly and product setup at your place.') }}
            </flux:text>
            <flux:text class="mt-4 font-display text-[clamp(1.125rem,5.3cqw,1.875rem)] leading-tight font-extrabold text-white @5xl/page:mt-6">
                {{ __('From $60 for the first hour.') }}
            </flux:text>

            <div class="mt-7 flex flex-wrap gap-2 @max-[19rem]/page:flex-col @min-[22rem]/page:gap-3 @5xl/page:mt-10 @5xl/page:gap-5">
                <x-book-button />
                <flux:button href="#pricing" class="h-auto! min-h-13 whitespace-normal! rounded-xl! border-2! border-white! bg-transparent! px-3! font-display text-base! font-extrabold! text-white! hover:bg-white/10! @min-[22rem]/page:px-5! @5xl/page:min-h-16 @5xl/page:px-8! @5xl/page:text-xl!">
                    {{ __('View pricing') }}
                </flux:button>
            </div>
        </div>
        <div class="relative aspect-[4/3] border-t-[6px] border-sunshine @min-[40rem]/page:aspect-[2/1] @3xl/page:aspect-auto @3xl/page:border-t-0 @3xl/page:border-l-[6px]">
            <img src="{{ asset('images/dining-room.webp') }}" alt="" width="1122" height="1402" fetchpriority="high" class="absolute inset-0 size-full object-cover object-[center_58%]">
        </div>
    </section>

    <section id="services" class="mx-auto w-[90%] max-w-7xl py-12 @5xl/page:py-20">
        <flux:heading level="2" class="font-display text-[clamp(1.5rem,11.25vw,2.25rem)]! leading-tight font-extrabold! tracking-tight text-slate-950 @5xl/page:text-6xl!">
            {{ __('What we do') }}
        </flux:heading>
        <div class="mt-7 grid gap-8 @min-[40rem]/page:grid-cols-2 @5xl/page:mt-10 @5xl/page:gap-10">
            <div>
                <img
                    src="{{ asset('images/flatpack-assembly.webp') }}"
                    alt="{{ __('A partially assembled oak side table with its final leg, tools and instructions.') }}"
                    width="1536"
                    height="1024"
                    loading="lazy"
                    class="h-auto w-full rounded-2xl"
                >
                <flux:heading level="3" class="mt-5 font-display text-2xl! font-extrabold! tracking-tight text-slate-950 @5xl/page:text-4xl!">
                    {{ __('Flatpack assembly') }}
                </flux:heading>
                <flux:text class="mt-2 text-lg text-slate-900 @5xl/page:text-2xl">{{ __('Beds, drawers, tables and more.') }}</flux:text>
            </div>
            <div>
                <img
                    src="{{ asset('images/product-setup.webp') }}"
                    alt="{{ __('A desktop computer, keyboard and mouse set up on a home office desk.') }}"
                    width="1536"
                    height="1024"
                    loading="lazy"
                    class="h-auto w-full rounded-2xl"
                >
                <flux:heading level="3" class="mt-5 font-display text-2xl! font-extrabold! tracking-tight text-slate-950 @5xl/page:text-4xl!">
                    {{ __('Product setup') }}
                </flux:heading>
                <flux:text class="mt-2 text-lg text-slate-900 @5xl/page:text-2xl">{{ __('We unpack, set up and test your products.') }}</flux:text>
            </div>
        </div>

        <x-service-callout icon="recycle" :heading="__('We take the mess with us.')" class="mt-8 @5xl/page:mt-10">
            {{ __('We remove the packaging and rubbish from your job and recycle as much as possible.') }}
        </x-service-callout>
    </section>

    <section class="bg-royal py-12 text-white @5xl/page:py-18">
        <div class="mx-auto w-[90%] max-w-7xl">
            <flux:heading level="2" class="font-display text-[clamp(1.5rem,11.25vw,2.25rem)]! leading-tight font-extrabold! tracking-tight text-white @5xl/page:text-6xl!">
                {{ __('How it works') }}
            </flux:heading>
            <ol class="mt-8 grid gap-7 @min-[40rem]/page:grid-cols-3 @5xl/page:mt-12">
                @foreach ([
                    'clipboard-list' => __('Tell us what you need'),
                    'calendar-days' => __('Choose a time'),
                    'wrench' => __('We get it done'),
                ] as $icon => $step)
                    <li class="flex items-center gap-5 @max-[16rem]/page:flex-col @max-[16rem]/page:text-center font-display text-xl leading-tight font-extrabold tracking-tight @min-[40rem]/page:flex-col @min-[40rem]/page:text-center @5xl/page:text-3xl">
                        <flux:icon :icon="$icon" class="size-12 text-sunshine @min-[40rem]/page:size-16 @5xl/page:size-20" />
                        <span class="text-balance">{{ $loop->iteration }}. {{ $step }}</span>
                    </li>
                @endforeach
            </ol>
        </div>
    </section>

    <section id="pricing" class="mx-auto grid w-[90%] max-w-7xl grid-cols-1 items-center gap-8 py-12 @3xl/page:grid-cols-[4fr_5fr] @5xl/page:gap-20 @5xl/page:py-20">
        <div class="space-y-4 text-lg leading-snug @5xl/page:text-2xl">
            <flux:heading level="2" class="mb-6 font-display text-[clamp(1.5rem,11.25vw,2.25rem)]! leading-[1.08] font-extrabold! tracking-tight text-balance text-slate-950 @5xl/page:text-6xl!">
                {{ __('Simple, transparent pricing') }}
            </flux:heading>
            <p><strong>{{ __('$60 for the first hour.') }}</strong> {{ __('No callout fee.') }}</p>
            <p>{{ __('Book extra time in blocks of 30 minutes. After the first hour, pay by the minute at $50 per hour.') }}</p>
            <p>{{ __('We ask before working beyond your booking.') }}</p>
            <flux:link :href="route('pricing')" class="inline-flex min-h-11 items-center gap-2 font-semibold text-royal!">
                {{ __('View prices including travel') }}
                <flux:icon.arrow-right variant="mini" />
            </flux:link>
        </div>

        <x-pricing-table />
    </section>

    <section id="service-area" class="bg-blue-50 py-12 @5xl/page:py-16">
        <div class="mx-auto grid w-[90%] max-w-7xl grid-cols-1 items-center gap-8 @3xl/page:grid-cols-[6fr_5fr] @5xl/page:gap-16">
            <figure class="@container">
                <flux:modal.trigger name="service-area-map">
                    <flux:button
                        variant="ghost"
                        aria-haspopup="dialog"
                        aria-labelledby="expand-map-label"
                        aria-describedby="service-area-preview"
                        x-data="{ startedOnMap: true }"
                        x-on:pointerdown="startedOnMap = $el.contains(document.elementFromPoint($event.clientX, $event.clientY))"
                        x-on:click="if ($event.detail && !startedOnMap) $event.stopPropagation()"
                        class="group block! h-auto! w-full cursor-zoom-in overflow-hidden rounded-2xl! p-0! focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-royal"
                    >
                        <x-service-area-image id="service-area-preview" class="h-auto w-full" />
                        <span id="expand-map-label" class="absolute top-[2%] right-[9%] flex h-8 items-center gap-1.5 rounded-xl bg-sunshine px-3 font-display text-xs font-extrabold text-slate-950 shadow-sm group-hover:bg-yellow-300 @md:h-11 @md:gap-2 @md:px-5 @md:text-base">
                            <flux:icon.arrows-pointing-out variant="mini" class="size-[1.25em]" />
                            {{ __('Expand map') }}
                        </span>
                    </flux:button>
                </flux:modal.trigger>
                <figcaption class="mt-2 text-right text-xs @5xl/page:text-sm">
                    <flux:link href="https://www.openstreetmap.org/copyright" external rel="noopener" variant="subtle" class="text-slate-600! hover:text-slate-900!">
                        {{ __('© OpenStreetMap contributors') }}
                        <span class="sr-only">{{ __('(opens in a new tab)') }}</span>
                    </flux:link>
                </figcaption>
            </figure>

            <div class="@max-3xl/page:contents">
                <div class="@max-3xl/page:order-first">
                    <flux:heading level="2" class="font-display text-[clamp(1.5rem,11.25vw,2.25rem)]! leading-[1.08] font-extrabold! tracking-tight text-slate-950 @3xl/page:text-[clamp(2rem,4.05vw,3.75rem)]!">
                        {{ __('Our service area') }}
                    </flux:heading>
                    <flux:text class="mt-5 text-xl leading-snug font-medium text-slate-950 @3xl/page:text-[clamp(1.125rem,2vw,1.875rem)] @3xl/page:text-pretty">
                        {{ __('We’re based in Lovely Banks and serve Geelong and the surrounding suburbs.') }}
                    </flux:text>
                    <dl class="mt-7 space-y-5 text-base font-medium @3xl/page:mb-7 @5xl/page:my-10 @5xl/page:text-xl">
                        <div class="flex items-center justify-between gap-2 @max-[18rem]/page:flex-col @max-[18rem]/page:items-start">
                            <dt class="flex items-center gap-3">
                                <span class="size-6 shrink-0 rounded-md border-2 border-emerald-700 bg-emerald-200 @5xl/page:size-8"></span>
                                {{ __('Up to 10 km') }}
                            </dt>
                            <dd class="font-display font-extrabold text-emerald-800 @max-[18rem]/page:ms-9">{{ __('Free') }}</dd>
                        </div>
                        <div class="flex items-center justify-between gap-2 @max-[18rem]/page:flex-col @max-[18rem]/page:items-start">
                            <dt class="flex items-center gap-3">
                                <span class="size-6 shrink-0 rounded-md border-2 border-amber-600 bg-amber-200 @5xl/page:size-8"></span>
                                {{ __('Over 10 km to 20 km') }}
                            </dt>
                            <dd class="shrink-0 font-display font-extrabold text-amber-800 @max-[18rem]/page:ms-9">{{ __('$15 per visit') }}</dd>
                        </div>
                    </dl>
                </div>

                <div class="text-center">
                    <flux:separator />
                    <flux:heading level="3" class="mt-6 font-display text-xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-[clamp(1.25rem,2vw,1.875rem)]!">
                        {{ __('A little further out?') }}
                    </flux:heading>
                    <flux:text class="mt-1 text-base text-slate-800 @5xl/page:text-xl">
                        {{ __('We may still be able to help.') }}
                    </flux:text>
                    <x-quote-button />
                </div>
            </div>
        </div>
    </section>

    <section id="faqs" class="mx-auto w-[90%] max-w-7xl py-12 @5xl/page:py-20">
        <flux:heading level="2" class="font-display text-[clamp(1.5rem,11.25vw,2.25rem)]! leading-tight font-extrabold! tracking-tight text-slate-950 @5xl/page:text-6xl!">
            {{ __('Frequently asked questions') }}
        </flux:heading>
        <div class="mt-7 grid grid-cols-1 items-start gap-8 @3xl/page:grid-cols-2 @5xl/page:mt-10 @5xl/page:gap-16">
            <x-faqs :questions="[
                __('How much time should I book?') => __('If you’re unsure, tell us what you need assembled or set up and we can help you estimate how much time to allow.'),
                __('Can I book multiple jobs in one visit?') => __('Yes. You can combine multiple tasks in one booking and pay any applicable travel fee just once.'),
                __('What if you finish early?') => __('You only pay for the time we work, subject to the $60 minimum charge.'),
                __('What if my job takes longer?') => __('We’ll ask for your approval before continuing. Additional time is charged by the minute at $50 per hour.'),
                __('Do you take the rubbish with you?') => __('Yes. We take the packaging and rubbish from your job and recycle as much as possible.'),
            ]" />
            <img
                src="{{ asset('images/tv-soundbar.webp') }}"
                alt="{{ __('A TV and soundbar set up on an oak entertainment unit.') }}"
                width="1536"
                height="1024"
                loading="lazy"
                class="h-auto w-full rounded-2xl object-cover object-[82%_center] @3xl/page:h-[min(44vw,22rem)] @5xl/page:h-100"
            >
        </div>
    </section>
</x-site-layout>
