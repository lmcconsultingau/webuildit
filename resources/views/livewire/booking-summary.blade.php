@if ($needsHelp)
    @if ($assisted ?? false)
        <flux:callout icon="clock" :heading="__('Duration and time to confirm')" />
    @else
        <flux:callout class="rounded-2xl! bg-blue-50!" icon="clock">
            <flux:callout.heading>{{ __('We’ll help you plan your visit') }}</flux:callout.heading>
            <flux:callout.text>{{ __('We’ll check the job details and contact you to agree on a time and price. There’s no deposit to pay now.') }}</flux:callout.text>
        </flux:callout>
    @endif
@else
    @php($day = $this->visitDays[$visitDate] ?? null)

    <section aria-labelledby="summary-heading" aria-live="polite" class="grid gap-5 rounded-2xl bg-blue-50 p-5 text-base @3xl/page:grid-cols-2 @3xl/page:p-8 @3xl/page:text-xl">
        <div>
            <flux:heading id="summary-heading" level="2" class="font-display text-2xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-3xl!">
                {{ ($assisted ?? false) ? __('Proposed visit') : __('Your visit') }}
            </flux:heading>
            <p class="mt-3 flex items-center gap-3">
                <flux:icon.calendar-days class="size-6 shrink-0 text-royal" />
                {{ $day?->format('l j F Y') ?? __('Choose a date') }}
            </p>
            <p class="mt-2 flex items-center gap-3">
                <flux:icon.clock class="size-6 shrink-0 text-royal" />
                {{ $start ? $start->format('g:i a').' '.__('to').' '.$start->addMinutes($minutes)->format('g:i a') : __('Choose a start time') }}
            </p>
        </div>
        <dl class="grid content-center gap-3 border-t border-slate-300 pt-5 @3xl/page:border-t-0 @3xl/page:border-l @3xl/page:pt-0 @3xl/page:ps-7">
            @include('livewire.booking-costs')
        </dl>
        <div class="col-span-full text-pretty @3xl/page:text-lg">
            @if ($assisted ?? false)
                {{ __('Saving a draft won’t reserve this time.') }}
            @else
                @if ($outsideArea)
                    <p>{{ __('Your address is outside our standard travel area. We’ll review your booking request and contact you to confirm availability and travel costs.') }}</p>
                @elseif ($travelFee === null)
                    <p>{{ __('We’ll check your address and confirm any travel fee before you pay.') }}</p>
                @endif
                @if ($shortNotice)
                    <p>{{ __('This visit starts in less than 4 hours. We’ll need to confirm the time with you.') }}</p>
                @endif
                <p>{{ $reviewOnly ? __('No deposit is due now.') : __('Your $20 deposit goes towards the total.') }}</p>
            @endif
        </div>
    </section>
@endif
