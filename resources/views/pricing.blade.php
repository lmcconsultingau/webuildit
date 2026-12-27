<x-site-layout :title="__('Pricing | We Build It')" with-map>
    <section class="bg-royal text-white">
        <div
            class="@3xl/page:py-12 @5xl/page:py-16 mx-auto w-[90%] max-w-7xl py-9">
            <flux:heading level="1"
                class="font-display text-[clamp(1.875rem,8.5vw,3rem)]! font-extrabold! @3xl/page:text-[clamp(3rem,6vw,5rem)]! text-balance leading-[1.12] tracking-[-0.04em] text-white">
                {{ __('Simple, transparent') }} <span
                    class="text-sunshine">{{ __('pricing.') }}</span>
            </flux:heading>
            <flux:text
                class="@3xl/page:text-xl @5xl/page:text-2xl mt-4 text-balance text-lg font-medium leading-snug text-white">
                {{ __('From $60 for the first hour and $50 per hour after that. No callout fees.') }}
            </flux:text>
        </div>
    </section>

    <section
        class="@3xl/page:grid-cols-[2fr_3fr] @5xl/page:gap-x-16 @5xl/page:gap-y-10 @5xl/page:py-16 mx-auto grid w-[90%] max-w-7xl grid-cols-1 items-center gap-8 py-10">
        <div>
            <flux:heading level="2"
                class="font-display text-3xl! font-extrabold! @5xl/page:text-5xl! text-balance leading-[1.12] tracking-tight text-slate-950">
                {{ __('How our pricing works') }}
            </flux:heading>
            <dl
                class="@5xl/page:mt-8 @5xl/page:space-y-7 @5xl/page:text-xl mt-6 space-y-5 text-lg leading-snug">
                <div>
                    <dt
                        class="font-display @5xl/page:text-2xl text-xl font-extrabold tracking-tight">
                        <span class="text-royal">{{ __('$60') }}</span>
                        {{ __('for the first hour') }}
                    </dt>
                    <dd class="mt-1">
                        {{ __('The minimum booking is one hour.') }}</dd>
                </div>
                <div>
                    <dt
                        class="font-display @5xl/page:text-2xl text-xl font-extrabold tracking-tight">
                        <span class="text-royal">{{ __('$50') }}</span>
                        {{ __('per hour after that') }}
                    </dt>
                    <dd class="mt-1 text-pretty">
                        {{ __('Book extra time in blocks of 30 minutes for $25 each. After the first hour, you only pay for the actual minutes we work.') }}
                    </dd>
                </div>
            </dl>
        </div>

        <div class="min-w-0">
            <flux:heading level="3"
                class="font-display text-xl! font-extrabold! @5xl/page:text-2xl! mb-4 tracking-tight text-slate-950">
                {{ __('Total cost including travel') }}
            </flux:heading>
            <x-pricing-table include-travel />
        </div>

        <x-service-callout icon="clock" :heading="__('If we finish early')" class="col-span-full">
            {{ __('If you book two hours and we finish in 90 minutes, you pay $85 instead of $110, plus any travel fee.') }}
        </x-service-callout>
    </section>

    <div class="bg-blue-50">
        <div
            class="@3xl/page:grid-cols-2 @5xl/page:gap-20 @5xl/page:py-16 @5xl/page:text-xl mx-auto grid w-[90%] max-w-7xl grid-cols-1 gap-10 py-10 text-lg leading-relaxed">
            <section>
                <flux:heading level="2"
                    class="font-display text-3xl! font-extrabold! @5xl/page:text-5xl! leading-tight tracking-tight text-slate-950">
                    {{ __('What’s included') }}
                </flux:heading>
                <ul class="mt-6 space-y-4">
                    @foreach ([
                        __('Unpacking your items'),
                        __('Assembling your flatpack'),
                        __('Setting up your products'),
                        __('Checking everything works'),
                        __('Tidying up after the job'),
                        __('Taking away packaging and job rubbish'),
                        __('Recycling as much as possible'),
                    ] as $item)
                        <li class="flex items-start gap-3 text-pretty">
                            <flux:icon.check-circle variant="solid" class="mt-1 size-6 shrink-0 text-emerald-700 @5xl/page:size-7" aria-hidden="true" />
                            <span>{{ $item }}</span>
                        </li>
                    @endforeach
                </ul>
            </section>

            <section>
                <flux:heading level="2"
                    class="font-display text-3xl! font-extrabold! @5xl/page:text-5xl! leading-tight tracking-tight text-slate-950">
                    {{ __('Travel charges') }}
                </flux:heading>
                <p class="mt-6 text-pretty">
                    {{ __('Travel is free up to 10 km by road from Lovely Banks. Over 10 km and up to 20 km, it’s $15 per visit.') }}
                </p>
                <flux:modal.trigger name="service-area-map">
                    <flux:button
                        variant="outline"
                        icon="map"
                        aria-haspopup="dialog"
                        class="mt-5 h-auto! min-h-12 max-w-full cursor-pointer rounded-xl! border-2! border-royal! bg-transparent! px-5! py-2! font-display text-base! font-extrabold! text-balance whitespace-normal! text-royal! hover:bg-blue-100! focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-royal @max-[16rem]/page:px-2! @3xl/page:min-h-[clamp(3rem,4vw,3.5rem)] @3xl/page:w-full @3xl/page:text-[clamp(1rem,1.5vw,1.25rem)]!"
                    >
                        {{ __('View the service area map') }}
                    </flux:button>
                </flux:modal.trigger>
                <p class="mt-8 text-pretty">
                    {{ __('Further than 20 km away? We can check your address and let you know if we can help.') }}
                </p>
                <x-quote-button />
            </section>
        </div>
    </div>

    <section id="deposits" class="bg-royal py-10 text-white @5xl/page:py-16">
        <div class="mx-auto grid w-[90%] max-w-7xl grid-cols-1 items-center gap-8 @3xl/page:grid-cols-[2fr_3fr] @5xl/page:gap-16">
            <div class="@5xl/page:text-xl text-lg leading-relaxed">
                <flux:heading level="2"
                    class="font-display text-3xl! font-extrabold! @5xl/page:text-5xl! text-balance leading-[1.12] tracking-tight text-white">
                    {{ __('Deposits and cancellations') }}
                </flux:heading>
                <p class="mt-6 text-pretty">
                    {{ __('A $20 deposit secures your booking and goes towards your final bill.') }}
                </p>

                <flux:heading level="3" class="mt-6 font-display text-xl! font-extrabold! tracking-tight text-white @5xl/page:text-2xl!">
                    {{ __('Need to reschedule?') }}
                </flux:heading>
                <p class="mt-2 text-pretty">
                    {{ __('You can reschedule once with more than 24 hours notice and keep your full $20 deposit. For later or further changes, cancel and book again.') }}
                </p>
            </div>

            <x-deposit-refunds />
        </div>
    </section>

    <section id="payment-methods" class="bg-blue-50 py-10 @5xl/page:py-16">
        <div class="mx-auto grid w-[90%] max-w-7xl grid-cols-1 items-center gap-8 @3xl/page:grid-cols-[2fr_3fr] @5xl/page:gap-16">
            <div class="text-lg leading-relaxed @5xl/page:text-xl">
                <flux:heading level="2"
                    class="font-display text-3xl! font-extrabold! @5xl/page:text-5xl! text-balance leading-[1.12] tracking-tight text-slate-950">
                    {{ __('Payment methods') }}
                </flux:heading>
                <p class="mt-6 text-pretty">
                    {{ __('Pay your $20 deposit when you book and the balance when we finish the job.') }}
                </p>
                <p class="mt-4 text-pretty">
                    {{ __('We accept cash when the job is done. If you’d prefer to pay online, we can email you a payment link.') }}
                </p>
                <p class="mt-4 text-pretty">
                    {{ __('At checkout, you can pay by card or select PayTo to use your PayID. Apple Pay and Google Pay are also available on supported devices.') }}
                </p>
                <p class="mt-4 text-pretty">
                    {{ __('For example, if your visit costs $110, you’ll have $90 left to pay after your deposit.') }}
                </p>
            </div>

            <flux:table aria-label="{{ __('Accepted payment methods') }}"
                container:class="min-w-0 overflow-hidden rounded-2xl border border-blue-200 bg-white"
                class="w-full whitespace-normal! @max-[19rem]/page:[&_:is(td,th)]:px-1! @max-[16rem]/page:[&_:is(td,th)]:text-sm! @max-[13rem]/page:[&_thead_th]:px-0! @max-[13rem]/page:[&_thead_th]:text-xs! @max-[13rem]/page:[&_thead_th]:tracking-tighter">
                <flux:table.columns>
                    <flux:table.column scope="col" class="bg-royal px-3! py-4! text-base! font-bold! text-white! @max-[13rem]/page:[&>div]:justify-center @5xl/page:px-8! @5xl/page:text-xl!">
                        {{ __('Method') }}
                    </flux:table.column>
                    <flux:table.column scope="col" align="center" class="bg-royal px-2! py-4! text-center! text-base! font-bold! text-white! @5xl/page:text-xl!">
                        {{ __('Online deposit') }}
                    </flux:table.column>
                    <flux:table.column scope="col" align="center" class="bg-royal px-2! py-4! text-center! text-base! font-bold! text-white! @5xl/page:text-xl!">
                        {{ __('Balance') }}
                    </flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @foreach ([
                        __('Card') => [true, true],
                        __('PayID') => [true, true],
                        __('Apple Pay') => [true, true],
                        __('Google Pay') => [true, true],
                        __('Cash') => [false, true],
                    ] as $method => $payments)
                        <flux:table.row class="even:bg-blue-50">
                            <flux:table.column scope="row" class="border-0! px-3! py-4! text-base! font-semibold! text-slate-950! @5xl/page:px-8! @5xl/page:py-5! @5xl/page:text-xl!">
                                {{ $method }}
                            </flux:table.column>
                            @foreach ($payments as $accepted)
                                <flux:table.cell align="center" class="border-0! px-2! py-4! text-base! text-slate-700! @5xl/page:py-5! @5xl/page:text-xl!">
                                    @if ($accepted)
                                        <flux:icon.check-circle variant="solid" class="size-6 text-emerald-700 @5xl/page:size-7" aria-hidden="true" />
                                        <span class="sr-only">{{ __('Yes') }}</span>
                                    @else
                                        <flux:icon.x-circle variant="solid" class="size-6 text-red-700 @5xl/page:size-7" aria-hidden="true" />
                                        <span class="sr-only">{{ __('No') }}</span>
                                    @endif
                                </flux:table.cell>
                            @endforeach
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>
    </section>

    <section id="faqs"
        class="@3xl/page:grid-cols-[2fr_3fr] @5xl/page:gap-16 @5xl/page:py-16 mx-auto grid w-[90%] max-w-7xl grid-cols-1 items-start gap-6 py-10">
        <flux:heading level="2"
            class="font-display text-3xl! font-extrabold! @5xl/page:text-5xl! text-balance leading-[1.12] tracking-tight text-slate-950">
            {{ __('Frequently asked questions') }}
        </flux:heading>
        <x-faqs :questions="[
            __('When do you start charging?') => __(
                'We charge from when we arrive at your address until we leave. That includes checking the job, doing the work, cleaning up and completing any paperwork at your place. We don’t charge you for time spent driving.',
            ),
            __('What happens if you finish early?') => __(
                'The first hour costs $60 even if we finish sooner. After that, you only pay for the minutes we work. Any travel fee stays the same.',
            ),
            __('What if you need more time?') => __(
                'We’ll ask before working past your booked time. Without your approval, we stop when your booking ends. If you agree to another 10 minutes after the first hour, your total for 70 minutes is $68.33 before travel.',
            ),
            __('Can I combine multiple jobs in one visit?') => __(
                'Yes. We count the total time for all your jobs together. The $60 minimum and any travel fee apply just once per visit.',
            ),
            __('How do you calculate the travel fee?') => __(
                'We use the shortest practical driving route from our base in Lovely Banks to your address, measured one way. The map is a guide. We check your address to confirm the fee.',
            ),
        ]" />
    </section>
</x-site-layout>
