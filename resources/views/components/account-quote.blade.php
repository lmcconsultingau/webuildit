@props(['quote', 'detail' => false])
@use('App\Actions\BookingAccess')
@use('App\Models\QuoteStage')
@php
    $stage = $quote->currentStage();
    $job = $quote->job;
    $colour = match ($stage) {
        QuoteStage::Accepted, QuoteStage::Booked => 'green',
        QuoteStage::Provided, QuoteStage::Processing => 'blue',
        QuoteStage::Expired, QuoteStage::Withdrawn, QuoteStage::Declined, QuoteStage::Unable => 'zinc',
        default => 'amber',
    };
    $booking = $quote->booking;
    $showBooking = in_array($stage, [QuoteStage::AwaitingDeposit, QuoteStage::Processing, QuoteStage::Booked], true)
        && $booking && ! BookingAccess::requiresNewLink($booking);
@endphp
<article {{ $attributes->class(['grid min-w-0 grid-cols-1 gap-5 rounded-2xl p-5 @3xl/page:grid-cols-[1fr_auto] @3xl/page:items-center @3xl/page:p-7',
    'bg-blue-50' => $detail, 'border border-slate-300' => ! $detail]) }}>
    <div class="grid min-w-0 gap-2 wrap-anywhere">
        <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
            <span class="font-bold text-royal">{{ $quote->customerReference() }}</span>
            <flux:badge :color="$colour">{{ $stage->label() }}</flux:badge>
        </div>
        <flux:heading :level="$detail ? 2 : 3" class="font-display text-xl! font-extrabold! text-slate-950 @3xl/page:text-2xl!">
            {{ $quote->serviceNames() }}
        </flux:heading>
        <p class="flex items-center gap-2"><flux:icon.calendar-days class="size-5 shrink-0 text-royal" />{{ __('Requested :date', ['date' => $quote->created_at->timezone('Australia/Melbourne')->format('j F Y')]) }}</p>
        <p class="flex items-center gap-2"><flux:icon.map-pin class="size-5 shrink-0 text-royal" />{{ $job['address'] }}</p>
        <p class="flex items-center gap-2 text-pretty"><flux:icon.information-circle class="size-5 shrink-0 text-royal" />{{ $stage->guidance() }}</p>
        @unless ($detail)
            <p class="line-clamp-2 text-slate-700">{{ $job['description'] }}</p>
        @endunless
        @if ($quote->total() !== null)
            <p>{{ __('Estimated total') }} <strong>{{ '$'.$quote->total() }}</strong></p>
        @endif
        @if (in_array($stage, [QuoteStage::Provided, QuoteStage::Accepted, QuoteStage::Response], true))
            <p>{{ $stage === QuoteStage::Response ? __('Reply by') : __('Valid until') }} {{ $quote->expires_at?->timezone('Australia/Melbourne')->format('j F Y, g:i a') }}</p>
        @elseif ($showBooking && $stage === QuoteStage::AwaitingDeposit)
            <p>{{ __('Deposit due by') }} {{ $booking->payment_due_at?->timezone('Australia/Melbourne')->format('j F Y, g:i a') }}</p>
        @elseif ($showBooking && $stage === QuoteStage::Booked)
            <p>{{ __('Booking reference') }} <strong>{{ $booking->customerReference() }}</strong></p>
        @endif
    </div>
    @if (! $detail || ($stage === QuoteStage::AwaitingVisitApproval && $quote->user_id) || $stage === QuoteStage::Accepted || $showBooking)
        <div class="grid min-w-0 gap-3">
            @if ($stage === QuoteStage::Accepted)
                <flux:button :href="route('booking', ['quote' => $quote->reference])" variant="primary"
                    class="min-h-12 rounded-xl! bg-sunshine! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
                    {{ __('Continue booking') }} <span class="sr-only">{{ __('for :reference', ['reference' => $quote->customerReference()]) }}</span>
                </flux:button>
            @elseif ($stage === QuoteStage::AwaitingVisitApproval && $quote->user_id)
                <flux:button :href="route('dashboard')" variant="primary" class="min-h-12 rounded-xl! bg-royal! text-white!">
                    {{ __('Review visit in My account') }} <span class="sr-only">{{ __('for :reference', ['reference' => $quote->customerReference()]) }}</span>
                </flux:button>
            @elseif ($showBooking)
                <flux:button :href="route('booking', ['reference' => $booking->reference])" variant="primary"
                    class="min-h-12 rounded-xl! bg-royal! font-display text-base! font-extrabold! text-white! hover:bg-blue-800!">
                    {{ $stage === QuoteStage::AwaitingDeposit && $booking->payment_due_at?->isFuture() && ! $booking->awaitingManualDeposit() ? __('Pay deposit') : __('View booking') }}
                    <span class="sr-only">{{ $booking->customerReference() }}</span>
                </flux:button>
            @endif
            @unless ($detail)
                <flux:button :href="route('quotes.show', $quote->reference)" variant="outline"
                    class="min-h-12 rounded-xl! border-royal! text-base! font-semibold! text-royal! hover:bg-blue-50!">
                    {{ $stage === QuoteStage::Response ? __('View and reply') : ($stage === QuoteStage::Provided ? __('Review quote') : __('View details')) }}
                    <span class="sr-only">{{ __('for :reference', ['reference' => $quote->customerReference()]) }}</span>
                </flux:button>
            @endunless
        </div>
    @endif
</article>
