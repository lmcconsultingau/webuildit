@use('App\Actions\BookingBalance')
@use('App\Actions\BookingBill')
@use('App\Models\BookingStage')

@php
    $updated = $result->exists && ($result->stage === BookingStage::Expired && $result->status === 'requested' || ! in_array($result->stage, [
        BookingStage::Confirmed, BookingStage::AwaitingReview, BookingStage::AwaitingDeposit, BookingStage::PaymentProcessing, BookingStage::Expired,
    ], true));
    $paid = $result->status === 'paid';
    $pending = $result->status === 'pending';
    $expired = $result->status === 'expired';
    $failed = $result->status === 'failed';
    $retry = ($expired && ! $result->deposit_check_pending) || $failed;
    $start = $result->starts_at?->setTimezone('Australia/Melbourne');
    $due = $result->payment_due_at?->setTimezone('Australia/Melbourne');
    $customerReference = $result->exists ? $result->customerReference() : 'WBI-10482';
    $deposit = '$'.$result::DEPOSIT;
    $balance = BookingBalance::amount($result);
    $balanceOpen = $balance > 0 && $result->final_checkout_id;
    $waiting = ($pending || $balanceOpen) && $paymentCheck && ! $paymentCheck['canPay'];
    $online = $pending && $result->stage !== BookingStage::PaymentProcessing && ! $waiting && $due?->isFuture() && $result->exists && $result->checkout_id && $result->payment_method !== 'payid';
    $clientSecret = $online ? session()->cache()->get('booking.card.'.$result->reference) : null;
    if ($balanceOpen && ! $waiting) {
        $clientSecret = session()->cache()->get('booking.balance.'.$result->final_checkout_id);
    }
    $showPayment = $clientSecret && $stripeConfigured;
@endphp

@if ($receipt = BookingBill::receiptFor($result))
    <x-booking-receipt :booking="$result" :bill="$receipt" />
@endif

<section id="booking-result" wire:key="booking-result-{{ $result->status }}-{{ $balanceOpen ? $result->final_checkout_id : $result->stage?->value }}" aria-labelledby="result-heading"
    @if ($pending && $result->exists) wire:poll.30s="refreshDeposit" @elseif ($balanceOpen) wire:poll.15s="refreshBalance(true)" @endif
    @class([
        'mx-auto grid w-[90%] max-w-5xl gap-6 py-7 text-lg @3xl/page:gap-8 @3xl/page:py-10 @3xl/page:text-xl print:w-full print:gap-4 print:py-0 print:text-base!',
        '@4xl/page:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)] @4xl/page:items-start print:grid-cols-1!' => $showPayment,
    ])>
    <p class="hidden font-display text-2xl font-extrabold print:block">We Build It</p>
    <x-request-result-header :label="__('Booking reference')" :reference="$customerReference">
        <x-slot:title>
            {{ $updated ? $result->stage->label() : match ($result->status) {
                'paid' => __('Booking confirmed'),
                'pending' => $showPayment ? __('Pay your deposit') : __('Deposit pending'),
                'expired' => __('Payment window expired'),
                'failed' => __('Payment unsuccessful'),
                default => __('Request received'),
            } }}
        </x-slot:title>
        @if ($pending || $retry)
            <x-slot:icon>
                @if ($showPayment)
                    <flux:icon.lock-closed class="size-9! shrink-0 text-royal @3xl/page:size-12!" />
                @elseif ($pending)
                    <flux:icon.clock class="size-11! shrink-0 text-royal @3xl/page:size-16!" />
                @else
                    <flux:icon.exclamation-circle class="size-11! shrink-0 text-amber-700 @3xl/page:size-16!" />
                @endif
            </x-slot:icon>
        @endif
        @if ($updated)
            @if ($waiting)
                <p role="status">{{ $paymentCheck['message'] }}</p>
            @elseif ($balanceOpen)
                <p>{{ __('Pay :amount by :time Melbourne time. We’ve already deducted your deposit.', [
                    'amount' => BookingBill::money($balance), 'time' => $result->final_checkout_expires_at?->timezone('Australia/Melbourne')->format('g:i a'),
                ]) }}</p>
            @else
                <p>{{ $result->customerUpdate() }}</p>
            @endif
            @if ($refund = $result->refundMessage())
                <p>{{ $refund }}</p>
            @endif
            @if ($result->canConfirm() && auth()->id() === $result->user_id && auth()->check())
                <flux:link :href="route('dashboard')">{{ __('Review your booking in My account') }}</flux:link>
            @endif
        @elseif ($paid)
            <p>{{ __('Thanks, :name. We’ve received your :deposit deposit.', ['name' => $result->details['firstName'], 'deposit' => $deposit]) }}</p>
        @elseif ($failed)
            <p>{{ $paymentFailure }}</p>
            <p>{{ __('Your time is no longer held. Start a new booking to choose a time.') }}</p>
        @elseif ($result->deposit_check_pending)
            <p role="status">{{ $result->customerUpdate() }}</p>
        @elseif ($expired)
            <p>{{ __('Your time is no longer held. If you’ve already paid, contact us with your booking reference before booking again.') }}</p>
        @elseif ($result->awaitingManualDeposit())
            <p role="status">{{ $result->customerUpdate() }}</p>
        @elseif ($waiting)
            <p role="status">{{ $paymentCheck['message'] }}</p>
        @elseif ($showPayment)
            <p>{{ __('Pay :deposit by :time to confirm your visit. We’ll deduct it from your final bill.', ['deposit' => $deposit, 'time' => $due->format('g:i a')]) }}</p>
        @elseif ($result->stage === BookingStage::PaymentProcessing)
            <p role="status">{{ $result->customerUpdate() }}</p>
        @elseif ($pending)
            @if ($due?->isFuture())
                <p>{{ __('Your visit isn’t confirmed yet. Your :deposit deposit is due by :time.', ['deposit' => $deposit, 'time' => $due->format('g:i a \o\n j F')]) }}</p>
            @else
                <p>{{ __('We’re checking your payment. Please don’t pay again.') }}</p>
            @endif
        @else
            <p>{{ __('Thanks, :name. We’ll review your request and get in touch to confirm the details. No deposit is due now.', ['name' => $result->details['firstName']]) }}</p>
        @endif
        <x-slot:additional>
            @unless (app()->isProduction())
                <p class="rounded-xl bg-amber-50 px-4 py-2 text-base font-semibold text-amber-950">
                    @if ($paid && ! $balance) {{ __('Test payment received.') }} @endif
                    {{ __('Development only. No visit has been arranged. Do not send real money.') }}
                </p>
            @endunless
            @if (($online || ($balanceOpen && ! $waiting)) && ! $showPayment)
                <p role="status">{{ __('We can’t reopen this payment form. Please contact us with your booking reference before paying.') }}</p>
            @endif
        </x-slot:additional>
    </x-request-result-header>

    @if (session('booking.reply'))
        <flux:callout variant="success" :heading="session('booking.reply')" />
    @endif
    @if ($result->exists && ($result->stage === BookingStage::RescheduleRequested || $result->response_type === 'information') && \App\Actions\BookingAccess::allowed($result))
        <livewire:booking-response :booking="$result" :key="'booking-response-'.$result->id" />
    @elseif ($result->customer_message && in_array($result->stage, [BookingStage::Declined, BookingStage::Cancelled], true))
        <p class="whitespace-pre-line">{{ $result->customer_message }}</p>
    @endif

    @if ($showPayment)
        @include('livewire.booking-payment')
    @elseif ($balance && ! $balanceOpen && $stripeConfigured && filled($result->details['email'] ?? null))
        <div class="grid gap-3 print:hidden">
            <p>{{ __('We accept cash. You can also pay online by card, PayID through PayTo, Apple Pay or Google Pay on supported devices.') }}</p>
            @if ($paymentCheck && $paymentCheck['message'])
                <p role="status">{{ $paymentCheck['message'] }}</p>
            @endif
            <flux:error name="paymentMethod" />
            <flux:error name="management" />
            <flux:button wire:click="payBalance" wire:loading.attr="disabled" variant="primary" icon="lock-closed"
                class="min-h-12 cursor-pointer rounded-xl! bg-sunshine! text-base! font-bold! text-slate-950! hover:bg-yellow-300! @3xl/page:justify-self-start">
                {{ __('Pay :amount online', ['amount' => BookingBill::money($balance)]) }}
            </flux:button>
        </div>
    @endif

    <div @class([
        'grid min-w-0 gap-5 rounded-2xl bg-blue-50 p-5 text-base @3xl/page:gap-8 @3xl/page:p-8 print:grid-cols-2 print:border print:border-slate-300 print:p-4 print:text-base!',
        '@3xl/page:grid-cols-2 @3xl/page:text-xl' => ! $showPayment,
        '@3xl/page:text-lg' => $showPayment,
    ])>
        <div class="flex flex-col gap-3">
            <flux:heading level="3" class="font-display text-2xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-3xl!">
                {{ $paid || $showPayment ? __('Your visit') : ($expired ? __('Expired visit') : __('Requested visit')) }}
            </flux:heading>
            @if ($start)
                <p class="flex items-start gap-3">
                    <flux:icon.calendar-days class="size-6 shrink-0 text-royal" />
                    {{ $start->format('l j F Y') }}
                </p>
                <p class="flex items-start gap-3">
                    <flux:icon.clock class="size-6 shrink-0 text-royal" />
                    <span>
                        {{ $result->visitTimeLabel() }}
                        @if ($result->extra_minutes)
                            <br>{{ $result->visitDurationLabel() }}
                        @endif
                    </span>
                </p>
            @elseif ($updated)
                <p>{{ __('No visit scheduled.') }}</p>
            @else
                <p>{{ __('We’ll agree on a time and duration with you.') }}</p>
            @endif
            <p class="flex items-start gap-3">
                <flux:icon.map-pin class="size-6 shrink-0 text-royal" />
                {{ $result->job['address'] }}
            </p>
        </div>
        <div @class([
            'border-slate-300 print:border-t-0 print:border-l print:pt-0 print:ps-4',
            'border-t pt-5' => $showPayment,
            '@max-3xl/page:border-t @max-3xl/page:pt-5 @3xl/page:border-l @3xl/page:ps-8' => ! $showPayment,
        ])>
            <flux:heading level="3" class="font-display text-2xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-3xl!">
                {{ $receipt ? __('Payment receipt') : __('Cost summary') }}
            </flux:heading>
            @if ($bill = BookingBill::for($result))
                <x-booking-bill :booking="$result" :$bill class="mt-3" />
            @elseif ($result->stage === BookingStage::NoShow)
                <p class="mt-3 flex justify-between gap-3">{{ __('Deposit retained') }} <strong>{{ $deposit }}</strong></p>
                <p class="mt-2">{{ $result->paymentLabel() }}</p>
            @elseif ($result->labour !== null)
                <dl class="mt-3 grid gap-2">
                    @include('livewire.booking-costs', ['labour' => $result->labour, 'travelFee' => $result->travel_fee])
                    @if ($showPayment)
                        <div class="flex justify-between gap-3 font-semibold">
                            <dt>{{ __('Due today') }}</dt>
                            <dd>{{ $deposit }}</dd>
                        </div>
                        <div class="flex flex-wrap justify-between gap-2">
                            <dt>{{ __('Estimated balance after deposit') }}</dt>
                            <dd>{{ '$'.($result->labour + $result->travel_fee - $result::DEPOSIT) }}</dd>
                        </div>
                    @elseif ($paid)
                        <div class="flex justify-between gap-3">
                            <dt>{{ __('Deposit paid') }}</dt>
                            <dd class="font-bold text-emerald-700">{{ $deposit }}</dd>
                        </div>
                        @unless (in_array($result->stage, [BookingStage::Completed, BookingStage::Cancelled, BookingStage::AwaitingFinalPayment], true))
                            <div class="flex flex-wrap justify-between gap-2 border-t border-slate-300 pt-3 font-display font-extrabold">
                                <dt>{{ __('Estimated balance') }}</dt>
                                <dd class="text-royal">{{ '$'.($result->labour + $result->travel_fee - $result::DEPOSIT) }}</dd>
                            </div>
                        @endunless
                    @endif
                </dl>
            @else
                <p class="mt-3">{{ __('We’ll confirm the cost with you before you book.') }}</p>
            @endif
        </div>
    </div>

    <div class="col-span-full min-w-0 wrap-anywhere">
        <flux:heading level="3" class="mb-1 font-display text-2xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-3xl!">
            {{ __('Your job') }}
        </flux:heading>
        <p>{{ collect(['flatpack' => __('Flatpack assembly'), 'setup' => __('Product setup')])->only($result->job['services'])->join(' '.__('and').' ') }}</p>
        <p class="whitespace-pre-line">{{ $result->job['description'] }}</p>
    </div>

    @if ($paid && ! $updated)
        <div class="border-t border-slate-300 pt-5">
            <flux:heading level="3" class="mb-1 font-display text-2xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-3xl!">
                {{ __('On the day') }}
            </flux:heading>
            <p>{{ __('Please have your items ready and leave enough space for us to work.') }}</p>
            <p>{{ __('We accept cash when we finish. If you’d like to pay online, we can email you a link.') }}</p>
            <flux:link :href="route('pricing').'#deposits'" target="_blank" rel="noopener noreferrer" class="mt-3 inline-block font-semibold text-royal! print:hidden!">
                {{ __('Rescheduling and cancellations') }}<span class="sr-only"> {{ __('(opens in a new tab)') }}</span>
            </flux:link>
        </div>
    @endif

    @if ($privateReference)
        <div class="col-span-full flex flex-wrap gap-3 print:hidden">
            @if ($result->canConfirm())
                <flux:button wire:click="confirmVisit('{{ $result->offerVersion() }}')" variant="primary"
                    class="min-h-12 cursor-pointer rounded-xl! bg-sunshine! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
                    {{ __('Confirm booking') }}
                </flux:button>
            @endif
            @foreach (['reschedule' => __('Request a reschedule'), 'cancel' => __('Request a cancellation')] as $change => $label)
                @if ($result->canRequest($change))
                    <flux:button :href="route('contact', ['booking' => $result->reference, 'change' => $change])" variant="outline"
                        class="min-h-12 rounded-xl! border-royal! text-base! font-semibold! text-royal! hover:bg-blue-50!">
                        {{ $label }}
                    </flux:button>
                @endif
            @endforeach
            <flux:button :href="route('contact', ['booking' => $result->reference])" variant="outline"
                class="min-h-12 rounded-xl! border-royal! text-base! font-semibold! text-royal! hover:bg-blue-50!">
                {{ __('Contact us') }}
            </flux:button>
            <flux:error name="confirmation" />
        </div>
    @endif

    <div class="col-span-full grid gap-4 @min-[40rem]/page:grid-cols-2 print:hidden">
        <flux:button type="button" x-on:click="window.print()" icon="printer"
            class="min-h-14 cursor-pointer rounded-xl! border-2! border-royal! font-display text-base! font-extrabold! text-royal! hover:bg-blue-50! @3xl/page:text-xl!">
            {{ $receipt ? __('Print receipt') : ($paid && ! $updated ? __('Print confirmation') : __('Print details')) }}
        </flux:button>
        <flux:button :href="$retry ? route('booking') : route('home')" :variant="$showPayment ? 'outline' : 'primary'" icon:trailing="arrow-right"
            @class([
                'min-h-14 rounded-xl! font-display text-lg! font-extrabold! @3xl/page:text-xl!',
                'bg-sunshine! text-slate-950! hover:bg-yellow-300!' => ! $showPayment,
                'border-2! border-royal! text-royal! hover:bg-blue-50!' => $showPayment,
            ])>
            {{ $retry ? __('Start a new booking') : __('Back to home') }}
        </flux:button>
        @if (! $result->exists)
            <flux:link as="button" type="button" wire:click="$refresh" class="col-span-full min-h-11 cursor-pointer font-semibold text-royal!">
                {{ __('Back to review') }}
            </flux:link>
        @endif
    </div>
</section>
