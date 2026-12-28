@use('App\Actions\BookingBill')
@use('App\Actions\BookingDeposit')
@use('App\Models\BookingRequest')
@use('App\Models\BookingStage')
@use('Illuminate\Support\Str')

@php
    $reference = $booking->customerReference();
    $services = collect(['flatpack' => __('Flatpack assembly'), 'setup' => __('Product setup')])
        ->only($job['services'])->join(' '.__('and').' ');
    $paidDeposit = $booking->status === 'paid';
    $unpaidDeposit = ! $paidDeposit && ! $booking->final_paid_at && $booking->stage !== BookingStage::PaymentProcessing
        && ! in_array($booking->stage, BookingStage::HISTORY, true);
    $depositMethod = match ($booking->payment_method) {
        'stripe' => 'Stripe',
        'cash' => __('Cash'),
        'card' => __('Card'),
        'payid' => 'PayID',
        default => null,
    };
@endphp

<div class="grid grid-cols-1 gap-6 [--color-accent:var(--color-royal)] [--color-accent-content:var(--color-royal)]"
    x-on:work-updated="$nextTick(() => ($el.querySelector('#confirmed-bill') ?? $el.querySelector('#work-timer') ?? $refs.bookingStatus).focus())">
    @if ($receipt = BookingBill::receiptFor($booking))
        <x-booking-receipt :$booking :bill="$receipt" />
    @endif
    <header>
        <flux:link :href="route('administration.bookings')" variant="subtle" class="inline-flex min-h-11 items-center gap-2 font-bold text-royal!">
            <flux:icon.arrow-left class="size-5" /> {{ __('Back to bookings') }}
        </flux:link>
        <flux:heading level="1" class="font-display text-3xl! font-extrabold! tracking-tight text-slate-950 @md/page:text-4xl! @3xl/page:text-5xl!">
            {{ __('Booking') }} <span class="text-royal">{{ $reference }}</span>
        </flux:heading>
    </header>

    <x-success-message :message="session('booking.managed')" />
    <div class="grid grid-cols-1 items-start gap-5 @3xl/page:grid-cols-[minmax(0,3fr)_minmax(18rem,2fr)] @3xl/page:gap-6 [&_[data-flux-card]]:rounded-2xl [&_[data-flux-card]]:p-5 @3xl/page:[&_[data-flux-card]]:p-6 [&_h2]:font-display [&_h2]:text-2xl! [&_h2]:font-extrabold! [&_h2]:tracking-tight [&_h2]:text-slate-950">
        <div class="contents @3xl/page:col-start-2 @3xl/page:row-start-1 @3xl/page:grid @3xl/page:grid-cols-1 @3xl/page:gap-6">
            <flux:card class="grid gap-3 border-blue-200! bg-blue-50!">
                <flux:heading level="2" id="booking-status-heading">{{ __('Booking status') }}</flux:heading>
                <div x-ref="bookingStatus" role="group" tabindex="-1" aria-labelledby="booking-status-heading booking-stage" class="flex flex-wrap items-center gap-2">
                    <flux:badge id="booking-stage" :color="$booking->stage->badgeColour()">{{ $booking->stage->label() }}</flux:badge>
                    @if ($unpaidDeposit)
                        <flux:badge :color="$booking->status === 'pending' ? 'amber' : 'zinc'">{{ __('Deposit unpaid') }}</flux:badge>
                    @endif
                </div>
                <p class="text-sm text-slate-700">{{ __('Received :date', ['date' => $booking->created_at->timezone('Australia/Melbourne')->format('j M Y, g:i a')]) }}</p>
                @if ($booking->stage === BookingStage::AwaitingReview && ! empty($job['reviewReasons']))
                    <div class="border-t border-blue-200 pt-3">
                        <h3 class="font-bold">{{ __('Why this needs review') }}</h3>
                        <ul class="mt-1 grid list-disc gap-1 pl-5">
                            @foreach ($job['reviewReasons'] as $reason)
                                <li wire:key="reason-{{ $loop->index }}">{{ $reason }}</li>
                            @endforeach
                        </ul>
                    </div>
                @elseif ($booking->stage === BookingStage::Cancelled && filled($booking->cancellation_reason))
                    <p class="whitespace-pre-line">{{ $booking->cancellation_reason }}</p>
                @elseif ($booking->change_requested_at && in_array($booking->stage, [BookingStage::CancellationRequested, BookingStage::RescheduleRequested], true))
                    <p>{{ __('Change requested :date', ['date' => $booking->change_requested_at->timezone('Australia/Melbourne')->format('j M Y, g:i a')]) }}</p>
                @endif
                @include('livewire.booking-management')
            </flux:card>

            <flux:card @class(['grid gap-4', 'order-last' => $booking->stage !== BookingStage::AwaitingFinalPayment])
                x-init="$watch('$wire.editingPaymentEmail', editing => $nextTick(() => (editing ? $refs.paymentEmail : $refs.editPaymentEmail)?.focus()))">
                <flux:heading level="2" id="pricing-heading">{{ __('Pricing and payment') }}</flux:heading>
                @if ($bill)
                    <div id="confirmed-bill" role="group" tabindex="-1" aria-labelledby="pricing-heading" aria-describedby="final-bill">
                        <x-booking-bill :$booking :$bill id="final-bill" />
                    </div>
                @elseif ($booking->stage === BookingStage::NoShow)
                    <p class="flex justify-between gap-3">{{ __('Deposit retained') }} <strong>{{ '$'.BookingRequest::DEPOSIT }}</strong></p>
                    <p>{{ $booking->paymentLabel() }}</p>
                @else
                    <dl class="grid gap-3 tabular-nums [&>div]:flex [&>div]:justify-between [&>div]:gap-3 [&_dd]:text-right [&_dd]:font-semibold">
                        <div>
                            <dt>{{ __('Labour') }}</dt>
                            <dd>{{ $booking->labour === null ? __('To confirm') : '$'.$booking->labour }}</dd>
                        </div>
                        <div>
                            <dt>{{ __('Travel') }}</dt>
                            <dd>{{ match ($booking->travel_fee) { null => __('To confirm'), 0 => __('Free'), default => '$'.$booking->travel_fee } }}</dd>
                        </div>
                        <div class="border-t border-slate-200 pt-3 font-bold">
                            <dt>{{ __('Estimated total') }}</dt>
                            <dd class="text-royal">{{ $total === null ? __('To confirm') : '$'.$total }}</dd>
                        </div>
                        @if ($paidDeposit)
                            <div>
                                <dt>{{ __('Deposit paid') }}</dt>
                                <dd>{{ '$'.BookingRequest::DEPOSIT }}</dd>
                            </div>
                        @elseif ($booking->status === 'pending')
                            <div>
                                <dt>{{ __('Deposit requested') }}</dt>
                                <dd>{{ '$'.BookingRequest::DEPOSIT }}</dd>
                            </div>
                        @endif
                        @if ($booking->refund_amount !== null)
                            <div>
                                <dt>{{ __('Deposit refund') }}</dt>
                                <dd>{{ '$'.$booking->refund_amount }}</dd>
                            </div>
                            @if ($booking->refund_parts && $booking->refund_status === 'review')
                                @php
                                    $returned = array_sum($booking->refund_parts['returned']);
                                    $pending = array_sum($booking->refund_parts['pending']);
                                @endphp
                                <div>
                                    <dt>{{ __('Already refunded') }}</dt>
                                    <dd>{{ BookingBill::money($returned) }}</dd>
                                </div>
                                <div class="font-bold">
                                    <dt>{{ __('Refund outstanding') }}</dt>
                                    <dd>{{ BookingBill::money($booking->refund_amount * 100 - $returned) }}</dd>
                                </div>
                                @if ($pending)
                                    <div>
                                        <dt>{{ __('Of this, processing in Stripe') }}</dt>
                                        <dd>{{ BookingBill::money($pending) }}</dd>
                                    </div>
                                @endif
                            @endif
                        @elseif ($paidDeposit && $total !== null && ! $booking->final_paid_at && $booking->stage !== BookingStage::AwaitingFinalPayment && ! in_array($booking->stage, BookingStage::HISTORY, true))
                            <div class="font-bold">
                                <dt>{{ __('Estimated balance') }}</dt>
                                <dd>{{ '$'.max(0, $total - BookingRequest::DEPOSIT) }}</dd>
                            </div>
                        @endif
                    </dl>
                @endif
                <dl class="grid gap-3 border-t border-slate-200 pt-4 [&>div]:flex [&>div]:flex-wrap [&>div]:justify-between [&>div]:gap-x-3 [&_dd]:font-semibold">
                    @if (! $paidDeposit || $booking->refund_status || $booking->final_paid_at || $booking->stage === BookingStage::AwaitingFinalPayment)
                        <div>
                            <dt>{{ __('Payment status') }}</dt>
                            <dd>{{ $booking->paymentLabel() }}</dd>
                        </div>
                    @endif
                    @if ($paidDeposit || $depositMethod)
                        <div>
                            <dt>{{ __('Deposit method') }}</dt>
                            <dd>{{ $depositMethod ?? __('Not recorded') }}</dd>
                        </div>
                    @endif
                    @if ($booking->status === 'pending' && $booking->payment_due_at)
                        <div wire:poll.15s="refreshDepositStatus">
                            <dt>{{ __('Payment deadline') }}</dt>
                            <dd>{{ $booking->payment_due_at->timezone('Australia/Melbourne')->format('j M Y, g:i a') }}</dd>
                        </div>
                    @endif
                    @if ($booking->final_paid_at)
                        <div>
                            <dt>{{ __('Final payment received') }}</dt>
                            <dd>{{ $booking->final_paid_at->timezone('Australia/Melbourne')->format('j M Y, g:i a') }}</dd>
                        </div>
                    @endif
                </dl>
                @if ($action !== 'switchDeposit' && $stripeConfigured && BookingDeposit::canSendLink($booking))
                    <div class="grid min-w-0 gap-3">
                        <p class="text-sm wrap-anywhere">{{ __('Send another link to :email. The payment deadline stays the same.', ['email' => $details['email']]) }}</p>
                        <flux:button type="button" wire:click="resendDepositLink" wire:loading.attr="disabled" icon="envelope"
                            class="min-h-12 cursor-pointer rounded-xl! border-royal! font-bold! text-royal! hover:bg-blue-50!">
                            {{ __('Resend deposit link') }}
                        </flux:button>
                    </div>
                @endif
                <flux:error name="depositLink" />
                @if ($receipt)
                    <flux:button type="button" x-on:click="window.print()" icon="printer" class="min-h-11 cursor-pointer rounded-xl! border-royal! font-bold! text-royal! hover:bg-blue-50!">
                        {{ __('Print receipt') }}
                    </flux:button>
                    @if (filled($details['email'] ?? null))
                        <flux:button type="button" wire:click="resendReceipt" wire:loading.attr="disabled" icon="envelope" class="min-h-11 cursor-pointer rounded-xl! border-royal! font-bold! text-royal! hover:bg-blue-50!">
                            {{ __('Resend receipt') }}
                        </flux:button>
                    @endif
                @endif
                <flux:error name="receipt" />
                @if (BookingBill::pending($booking))
                    @include('livewire.booking-final-payment')
                @elseif ($booking->stage === BookingStage::AwaitingFinalPayment)
                    <flux:callout variant="warning" :heading="__('Check the deposit and travel fee before recording payment.')" />
                @endif
            </flux:card>
        </div>

        <div class="contents @3xl/page:col-start-1 @3xl/page:row-start-1 @3xl/page:grid @3xl/page:grid-cols-1 @3xl/page:gap-6">
            <x-administration-customer :$details :subject="__('We Build It booking :reference', ['reference' => $reference])" />

            <flux:card class="grid gap-4">
                <flux:heading level="2">{{ $booking->status === 'requested' ? __('Requested appointment') : __('Appointment') }}</flux:heading>
                @if ($start)
                    <div class="flex items-start gap-3">
                        <flux:icon.calendar-days class="mt-0.5 size-5 shrink-0 text-royal" />
                        <div>
                            <p class="font-bold">{{ $start->format('l j F Y') }}</p>
                            <p>{{ $booking->visitTimeLabel() }}</p>
                        </div>
                    </div>
                @else
                    <p class="font-semibold">{{ __('Not scheduled') }}</p>
                @endif
                @if ($booking->minutes)
                    <p class="flex items-center gap-3">
                        <flux:icon.clock class="size-5 shrink-0 text-royal" />
                        {{ $booking->visitDurationLabel() }}
                    </p>
                @endif
                <p class="flex items-start gap-3">
                    <flux:icon.map-pin class="mt-0.5 size-5 shrink-0 text-royal" />
                    {{ $job['address'] }}
                </p>
                @if (filled($job['accessNotes'] ?? null))
                    <div>
                        <h3 class="font-bold">{{ __('Parking and access') }}</h3>
                        <p class="mt-1 whitespace-pre-line">{{ $job['accessNotes'] }}</p>
                    </div>
                @endif
                <flux:button :href="'https://www.google.com/maps/dir/?api=1&destination='.rawurlencode($job['address'])" target="_blank" rel="noopener noreferrer" icon="map"
                    class="min-h-12 rounded-xl! border-royal! text-base! font-bold! text-royal! hover:bg-blue-50! @md/page:justify-self-start">
                    {{ __('Get directions') }}<span class="sr-only">{{ __('(opens in a new tab)') }}</span>
                </flux:button>
            </flux:card>

            <flux:card class="grid grid-cols-1 gap-4">
                <flux:heading level="2">{{ __('Job details') }}</flux:heading>
                <div>
                    <p class="font-bold">{{ $services }}</p>
                    <p class="mt-1 whitespace-pre-line">{{ $job['description'] }}</p>
                </div>
                @foreach ($job['productLinks'] ?? [] as $link)
                    @if (Str::startsWith(Str::lower($link), ['https://', 'http://']))
                        <flux:link wire:key="product-{{ $loop->index }}" :href="$link" external rel="noopener noreferrer" class="w-fit text-royal!">
                            {{ __('Product link :number', ['number' => $loop->iteration]) }} ({{ parse_url($link, PHP_URL_HOST) }})
                            <span class="sr-only">{{ __('(opens in a new tab)') }}</span>
                        </flux:link>
                    @endif
                @endforeach
                <x-administration-job-photos :$job :directory="'bookings/'.$booking->reference" />
            </flux:card>

            <x-booking-activity :$booking :expanded="$showAllActivity" />
        </div>
    </div>
</div>

@include('partials.form-error-focus')
@include('partials.return-action-focus', ['cancelMethod' => 'begin'])
