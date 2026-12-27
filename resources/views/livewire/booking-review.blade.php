<div>
    <flux:heading level="2" tabindex="-1" class="focus:outline-none font-display text-3xl! leading-tight font-extrabold! tracking-tight text-balance text-slate-950 @3xl/page:text-4xl! @5xl/page:text-5xl!">
        {{ $reviewOnly ? __('Review your request') : __('Review and pay') }}
    </flux:heading>
    @if ($holdId)
        <div class="mt-3">
            @include('livewire.booking-hold')
        </div>
    @endif
    @if ($reviewOnly)
        <p class="mt-2 text-lg @3xl/page:text-xl">{{ __('We’ll check your request and get in touch before confirming your visit.') }}</p>
    @endif
</div>

<div class="divide-y divide-slate-300 text-lg @3xl/page:text-xl">
    @foreach ([1 => __('Your job'), 2 => __('Date and time'), 3 => __('Your details')] as $number => $title)
        <section wire:key="review-{{ $number }}" aria-labelledby="review-{{ $number }}" class="grid gap-1 py-4 first:pt-0 last:pb-0">
            <div class="flex items-center justify-between gap-3">
                <flux:heading id="review-{{ $number }}" level="3" class="font-display text-2xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-3xl!">
                    {{ $title }}
                </flux:heading>
                <flux:link as="button" type="button" x-on:click="requestEdit({{ $number }})" :aria-label="__('Edit :section', ['section' => Str::lower($title)])"
                    class="min-h-11 min-w-11 cursor-pointer text-right font-bold text-royal!">{{ __('Edit') }}</flux:link>
            </div>

            @if ($number === 1)
                <p class="font-semibold">{{ collect(['flatpack' => __('Flatpack assembly'), 'setup' => __('Product setup')])->only($services)->join(' '.__('and').' ') }}</p>
                <p class="whitespace-pre-line">{{ $description }}</p>
                @foreach (array_filter($productLinks, 'filled') as $index => $link)
                    <flux:link wire:key="review-link-{{ $index }}" :href="$link" target="_blank" rel="noopener noreferrer" class="w-fit text-royal!">
                        {{ __('Product link :number', ['number' => $loop->iteration]) }} ({{ parse_url($link, PHP_URL_HOST) }})
                        <span class="sr-only">{{ __('(opens in a new tab)') }}</span>
                    </flux:link>
                @endforeach
                @if ($photos)
                    <p>{{ trans_choice('{1} 1 photo attached|[2,*] :count photos attached', count($photos)) }}</p>
                @endif
                <p class="mt-1 flex items-start gap-2">
                    <flux:icon.map-pin class="mt-0.5 size-6 shrink-0 text-royal" />
                    <span>{{ $this->visitAddress }}</span>
                </p>
                @if (filled($accessNotes))
                    <p class="mt-2 font-semibold">{{ __('Parking and access') }}</p>
                    <p class="whitespace-pre-line">{{ $accessNotes }}</p>
                @endif
            @elseif ($number === 2)
                @if ($needsHelp)
                    <p>{{ __('We’ll agree on a time and duration with you.') }}</p>
                @elseif ($start)
                    <p class="flex items-center gap-3">
                        <flux:icon.calendar-days class="size-6 shrink-0 text-royal" />
                        {{ $start->format('l j F Y') }}
                    </p>
                    <p class="flex items-center gap-3">
                        <flux:icon.clock class="size-6 shrink-0 text-royal" />
                        {{ $start->format('g:i a').' '.__('to').' '.$start->addMinutes($minutes)->format('g:i a') }}
                    </p>
                @else
                    <p role="alert">{{ __('Please choose a new start time.') }}</p>
                @endif
            @else
                <p>{{ $details->firstName }} {{ $details->lastName }}</p>
                <p>{{ $details->email }}</p>
                <p>{{ $details->mobile }}</p>
            @endif
        </section>
    @endforeach
</div>

@if ($needsHelp)
    @include('livewire.booking-summary')
@else
    <section aria-label="{{ __('Visit costs') }}" class="grid gap-5 rounded-2xl bg-blue-50 p-5 text-base @3xl/page:grid-cols-2 @3xl/page:p-8 @3xl/page:text-xl">
        <dl class="grid gap-3">
            @include('livewire.booking-costs')
        </dl>
        <div class="border-t border-slate-300 pt-5 @3xl/page:border-t-0 @3xl/page:border-l @3xl/page:pt-0 @3xl/page:ps-6">
            @if (! $reviewOnly)
                <dl class="grid gap-3">
                    <div class="flex flex-wrap justify-between gap-2 font-display font-extrabold">
                        <dt>{{ __('Deposit due today') }}</dt>
                        <dd class="text-royal">{{ '$'.\App\Models\BookingRequest::DEPOSIT }}</dd>
                    </div>
                    <div class="flex flex-wrap justify-between gap-2">
                        <dt>{{ __('Estimated balance') }}</dt>
                        <dd>{{ '$'.($this->labourPrice + $travelFee - \App\Models\BookingRequest::DEPOSIT) }}</dd>
                    </div>
                </dl>
            @else
                <p class="font-display font-extrabold">{{ __('No deposit is due now.') }}</p>
                <p class="mt-2 text-pretty">
                    @if ($this->requiresReview)
                        {{ __('We’ll check your request before confirming a time. Submitting this request releases any temporary hold.') }}
                    @elseif ($outsideArea)
                        {{ __('Your address is outside our standard travel area. We’ll review your booking request and contact you to confirm availability and travel costs.') }}
                    @elseif ($travelFee === null)
                        {{ __('We’ll check your address and confirm any travel fee before you pay.') }}
                    @else
                        {{ __('This visit starts in less than 4 hours. We’ll need to confirm the time with you.') }}
                    @endif
                </p>
            @endif
        </div>
        @if (! $reviewOnly)
            <p class="col-span-full @3xl/page:text-lg">{{ __('Your deposit goes towards your final bill.') }}</p>
        @endif
    </section>
@endif

@if (! $reviewOnly)
    <section aria-labelledby="deposit-heading">
        <flux:heading level="3" id="deposit-heading" class="font-display text-2xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-3xl!">
            {{ __('Pay your deposit') }}
        </flux:heading>
        <flux:error name="paymentMethod" />
        <div class="mt-3 flex flex-wrap items-baseline gap-x-3 gap-y-1 @3xl/page:text-lg">
            <div class="grid gap-2 text-pretty">
                <p>{{ __('Pay by card or use Apple Pay or Google Pay on a supported device.') }}</p>
                <p>{{ __('To pay with PayID, choose PayTo at checkout and approve the payment in your banking app.') }}</p>
            </div>
            <flux:link :href="route('pricing').'#deposits'" target="_blank" rel="noopener noreferrer" class="font-semibold text-royal!">
                {{ __('Deposits and cancellations') }}<span class="sr-only"> {{ __('(opens in a new tab)') }}</span>
            </flux:link>
        </div>
    </section>
@endif
