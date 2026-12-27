<section id="quote-result" wire:key="quote-result" aria-labelledby="result-heading"
    class="mx-auto grid w-[90%] max-w-5xl gap-6 py-7 text-lg @3xl/page:gap-8 @3xl/page:py-10 @3xl/page:text-xl print:w-full print:gap-4 print:py-0 print:text-base!">
    <p class="hidden font-display text-2xl font-extrabold print:block">We Build It</p>
    <x-request-result-header :title="__('Your quote request has been received.')" :label="__('Quote reference')" :reference="$submitted->customerReference()">
        @if ($submitted->stage === \App\Models\QuoteStage::Verification)
            <p>{{ __('Check your email and confirm your request within 24 hours. Once confirmed, we’ll get back to you within one business day.') }}</p>
            <flux:link :href="route('quotes.show', $submitted->reference)">{{ __('Need another verification email?') }}</flux:link>
        @else
            <p>{{ __('We’ll review your request and get back to you within one business day.') }}</p>
            <flux:link :href="route('quotes.show', $submitted->reference)">{{ __('View request') }}</flux:link>
        @endif
    </x-request-result-header>
    <div class="grid min-w-0 gap-5 rounded-2xl bg-blue-50 p-5 text-base @3xl/page:grid-cols-2 @3xl/page:gap-8 @3xl/page:p-8 @3xl/page:text-xl print:grid-cols-2 print:border print:border-slate-300 print:p-4 print:text-base!">
        <div class="flex min-w-0 flex-col gap-3 wrap-anywhere">
            <flux:heading level="3" class="font-display text-2xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-3xl!">{{ __('Your job') }}</flux:heading>
            <p class="font-bold">{{ $submitted->serviceNames() }}</p>
            <p class="whitespace-pre-line">{{ $submitted->job['description'] }}</p>
            <p class="flex items-start gap-3">
                <flux:icon.map-pin class="size-6 shrink-0 text-royal" />
                {{ $submitted->job['address'] }}
            </p>
            @foreach ($submitted->job['productLinks'] as $link)
                <p wire:key="submitted-link-{{ $loop->index }}">
                    <flux:link :href="$link" external rel="noopener noreferrer" class="text-royal!">{{ $link }}<span class="sr-only"> {{ __('(opens in a new tab)') }}</span></flux:link>
                </p>
            @endforeach
            @if ($submitted->job['photos'])
                <p>{{ trans_choice('One photo received.|:count photos received.', count($submitted->job['photos'])) }}</p>
            @endif
        </div>
        <div class="flex min-w-0 flex-col gap-3 border-slate-300 wrap-anywhere @max-3xl/page:border-t @max-3xl/page:pt-5 @3xl/page:border-l @3xl/page:ps-8 print:border-t-0 print:border-l print:pt-0 print:ps-4">
            <flux:heading level="3" class="font-display text-2xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-3xl!">{{ __('Your details') }}</flux:heading>
            <p>{{ $submitted->details['firstName'] }} {{ $submitted->details['lastName'] }}</p>
            <p>{{ $submitted->details['email'] }}</p>
            <p>{{ $submitted->details['mobile'] }}</p>
        </div>
    </div>
    <div class="grid gap-4 @min-[56rem]/page:grid-cols-3 print:hidden">
        <flux:button type="button" x-on:click="window.print()" icon="printer"
            class="min-h-14 cursor-pointer rounded-xl! border-2! border-royal! font-display text-base! font-extrabold! text-royal! hover:bg-blue-50! @3xl/page:text-xl!">
            {{ __('Print details') }}
        </flux:button>
        <flux:button :href="route('quote')"
            class="min-h-14 rounded-xl! border-2! border-royal! font-display text-base! font-extrabold! text-royal! hover:bg-blue-50! @3xl/page:text-xl!">
            {{ __('Request another quote') }}
        </flux:button>
        <flux:button :href="route('home')" variant="primary" icon:trailing="arrow-right"
            class="min-h-14 rounded-xl! bg-sunshine! font-display text-lg! font-extrabold! text-slate-950! hover:bg-yellow-300! @3xl/page:text-xl!">
            {{ __('Back to home') }}
        </flux:button>
    </div>
</section>
