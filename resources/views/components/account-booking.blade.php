@props(['booking', 'upcoming' => false])

@use('App\Actions\BookingBill')
@use('App\Actions\BookingDeposit')
@use('App\Models\BookingStage')

@php
    $stage = $booking->stage;
    $forBooking = __('for :reference', ['reference' => $booking->customerReference()]);
    $start = $booking->starts_at?->setTimezone('Australia/Melbourne');
    $deadline = $booking->payment_due_at?->setTimezone('Australia/Melbourne');
    $canPay = $stage === BookingStage::AwaitingDeposit && $deadline?->isFuture() && ! $booking->awaitingManualDeposit();
    $canConfirm = $booking->canConfirm();
    $job = $booking->job;
    $services = collect(['flatpack' => __('Flatpack assembly'), 'setup' => __('Product setup')])
        ->only($job['services'])->join(' '.__('and').' ');
@endphp

<article {{ $attributes->class(['grid min-w-0 grid-cols-1 gap-5 rounded-2xl p-5 @3xl/page:grid-cols-[1fr_auto] @3xl/page:items-center @3xl/page:p-7',
    'bg-blue-50' => $upcoming, 'border border-slate-300' => ! $upcoming]) }}>
    <div class="grid min-w-0 gap-2">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
            <span class="font-bold text-royal">{{ $booking->customerReference() }}</span>
            <flux:badge :color="$stage->badgeColour()">{{ $stage->label() }}</flux:badge>
        </div>
        <flux:heading level="3" class="font-display text-xl! font-extrabold! text-slate-950 @3xl/page:text-2xl!">
            {{ $services }}
        </flux:heading>
        @if ($canConfirm)
            <p class="whitespace-pre-line wrap-anywhere">{{ $job['description'] }}</p>
        @endif
        @if ($start)
            <p class="flex items-center gap-2">
                <flux:icon.calendar-days class="size-5 shrink-0 text-royal" />
                <span>
                    @if ($booking->status === 'requested') {{ __('Requested for') }} @endif
                    {{ $start->format('l j F Y') }}, {{ $booking->visitTimeLabel() }}
                    @if ($booking->extra_minutes)
                        <br>{{ $booking->visitDurationLabel() }}
                    @endif
                </span>
            </p>
        @elseif ($booking->customerRescheduling())
            <p>{{ __('No visit scheduled.') }}</p>
        @else
            <p>{{ __('Requested on :date.', ['date' => $booking->created_at->timezone('Australia/Melbourne')->format('j F Y')]) }}</p>
        @endif
        <p class="flex items-center gap-2">
            <flux:icon.map-pin class="size-5 shrink-0 text-royal" />
            <span>{{ $job['address'] }}</span>
        </p>
        <p class="flex items-center gap-2 text-pretty">
            <flux:icon.information-circle class="size-5 shrink-0 text-royal" />
            <span>{{ $booking->customerUpdate() }}</span>
        </p>
        @if ($bill = BookingBill::for($booking))
            <p>{{ __('Final total') }} <strong>{{ BookingBill::money($bill->totalCents) }}</strong></p>
            @if ($booking->final_paid_at)
                <p class="font-bold text-emerald-800">{{ __('Paid in full') }}</p>
            @else
                <p class="font-bold text-royal">{{ __('Balance due') }} {{ BookingBill::money($bill->balanceCents) }}</p>
            @endif
        @elseif ($stage !== BookingStage::NoShow)
            <p>
                {{ __('Estimated total') }}
                <strong>{{ match (true) {
                    $booking->labour === null => __('To confirm'),
                    $booking->travel_fee === null => __('$:amount plus travel', ['amount' => $booking->labour]),
                    default => '$'.($booking->labour + $booking->travel_fee),
                } }}</strong>
            </p>
            @if ($booking->status === 'paid')
                <p class="flex items-center gap-2 text-emerald-800">
                    <flux:icon.check-circle class="size-5 shrink-0" />
                    {{ __('$:amount deposit paid', ['amount' => $booking::DEPOSIT]) }}
                </p>
            @endif
        @endif
        @if ($refund = $booking->refundMessage())
            <p class="font-semibold">{{ $refund }}</p>
        @endif
        <flux:error :name="'confirmation.'.$booking->id" />
    </div>
    <div class="grid min-w-0 gap-3">
        @if ($bill)
            <flux:button :href="route('booking', ['reference' => $booking->reference])" variant="outline"
                class="min-h-12 rounded-xl! border-royal! text-base! font-semibold! text-royal! hover:bg-blue-50!">
                {{ match (true) {
                    (bool) BookingBill::receiptFor($booking) => __('View receipt'),
                    $bill->balanceCents > 0 && app(BookingDeposit::class)->stripeConfigured() => __('View final bill and pay'),
                    default => __('View final bill'),
                } }}
                <span class="sr-only">{{ $forBooking }}</span>
            </flux:button>
        @endif
        @if ($booking->replacement_at || $booking->response_type === 'information')
            <flux:button :href="route('booking', ['reference' => $booking->reference])" class="min-h-12 rounded-xl! bg-sunshine! text-base! font-bold! text-slate-950!">
                {{ $booking->replacement_at ? __('Review new time') : __('Reply to request') }}
                <span class="sr-only">{{ $forBooking }}</span>
            </flux:button>
        @elseif ($stage === BookingStage::RescheduleRequested)
            <flux:button :href="route('booking', ['reference' => $booking->reference])" class="min-h-12 rounded-xl! text-base! font-bold! text-royal!">
                {{ __('View rescheduling options') }} <span class="sr-only">{{ $forBooking }}</span>
            </flux:button>
        @elseif ($canConfirm)
            <flux:button wire:click="confirmBooking('{{ $booking->reference }}', '{{ $booking->offerVersion() }}')" variant="primary"
                class="min-h-12 cursor-pointer rounded-xl! bg-sunshine! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
                {{ __('Confirm booking') }} <span class="sr-only">{{ $booking->customerReference() }}</span>
            </flux:button>
        @elseif ($canPay)
            <flux:button :href="route('booking', ['reference' => $booking->reference])" variant="primary"
                class="min-h-12 rounded-xl! bg-sunshine! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
                {{ __('Pay deposit') }} <span class="sr-only">{{ $forBooking }}</span>
            </flux:button>
        @elseif ($booking->canBookAgain())
            <flux:button :href="route('booking', ['repeat' => $booking->reference])" variant="primary"
                class="min-h-12 rounded-xl! bg-royal! font-display text-base! font-extrabold! text-white! hover:bg-blue-800!">
                {{ __('Book again') }} <span class="sr-only">{{ $forBooking }}</span>
            </flux:button>
        @endif
        @foreach (['reschedule' => __('Request a reschedule'), 'cancel' => __('Request a cancellation')] as $change => $label)
            @if ($booking->canRequest($change))
                <flux:button :href="route('contact', ['booking' => $booking->reference, 'change' => $change])" variant="outline"
                    class="h-auto! min-h-12 rounded-xl! border-royal! py-2! text-base! font-semibold! text-balance whitespace-normal! text-royal! hover:bg-blue-50!">
                    {{ $label }} <span class="sr-only">{{ $forBooking }}</span>
                </flux:button>
            @endif
        @endforeach
        @unless ($upcoming)
            <flux:button :href="route('contact', ['booking' => $booking->reference])" variant="outline"
                class="min-h-12 rounded-xl! border-royal! text-base! font-semibold! text-royal! hover:bg-blue-50!">
                {{ __('Contact us') }} <span class="sr-only">{{ __('about :reference', ['reference' => $booking->customerReference()]) }}</span>
            </flux:button>
        @endunless
    </div>
</article>
