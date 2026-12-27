<?php

namespace App\Actions;

use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\QuoteRequest;
use App\Notifications\BookingDecision;
use App\Notifications\BookingUpdate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentIntent;
use Stripe\Service\Checkout\SessionService;
use Throwable;

class BookingDeposit
{
    public const WINDOW_MINUTES = 30;

    private function hasStripeSecret(): bool
    {
        return str_starts_with((string) config('services.stripe.secret'), app()->isProduction() ? 'sk_live_' : 'sk_test_');
    }

    public function stripeConfigured(): bool
    {
        return $this->hasStripeSecret()
            && str_starts_with((string) config('services.stripe.key'), app()->isProduction() ? 'pk_live_' : 'pk_test_');
    }

    public static function canSendLink(BookingRequest $booking): bool
    {
        return $booking->stage === BookingStage::AwaitingDeposit && $booking->status === 'pending'
            && in_array($booking->payment_method, ['stripe', 'card'], true) && filled($booking->checkout_id)
            && $booking->starts_at !== null && $booking->payment_due_at?->isFuture()
            && filled($booking->details['email'] ?? null);
    }

    public function resendLink(BookingRequest $booking, string $version, string $admin): void
    {
        if (! $this->stripeConfigured() || ! self::canSendLink($booking) || $version !== $booking->managementVersion()) {
            throw ValidationException::withMessages(['depositLink' => __('Refresh to check the deposit status and payment deadline.')]);
        }

        $checkout = $this->refreshStripe($booking);
        if (! $checkout) {
            throw ValidationException::withMessages(['depositLink' => __('We couldn’t check the deposit with Stripe. No link was sent. Please try again.')]);
        }
        if (! $this->pendingCheckout($checkout)['canPay']) {
            throw ValidationException::withMessages(['depositLink' => match ($booking->stage) {
                BookingStage::Confirmed => __('The deposit has already been paid. No link was sent.'),
                BookingStage::PaymentProcessing => __('Stripe is processing the deposit. No link was sent.'),
                BookingStage::Expired => __('The deposit checkout has closed. No link was sent.'),
                default => __('No link was sent. Check Stripe before requesting another payment.'),
            }]);
        }

        BookingManagement::update($booking->id, $version, function (BookingRequest $current) use ($admin): void {
            if (! self::canSendLink($current)) {
                throw ValidationException::withMessages(['depositLink' => __('The payment deadline has passed. No link was sent.')]);
            }

            BookingDecision::requestDeposit($current);
            $current->recordActivity(__('Deposit link resend requested'), $admin);
        });
    }

    public function switchToManual(BookingRequest $booking, string $version, string $method, string $admin): void
    {
        if (! in_array($method, ['cash', 'payid'], true) || ! self::canSendLink($booking)
            || $version !== $booking->managementVersion() || ! $this->stripeConfigured()) {
            throw ValidationException::withMessages(['management' => __('Refresh to check the deposit status and payment deadline.')]);
        }

        $checkout = $this->refreshStripe($booking);
        if ($this->pendingCheckout($checkout)['canPay']) {
            // Keep Stripe’s expiry webhook from releasing the visit while the method changes.
            BookingManagement::update($booking->id, $version, function (BookingRequest $current) use ($method, $admin): void {
                if (! self::canSendLink($current)) {
                    return;
                }

                $session = $this->closeCheckout($current);
                if (! $session) {
                    return;
                }
                if ($session->status !== Session::STATUS_EXPIRED || $session->payment_status !== Session::PAYMENT_STATUS_UNPAID
                    || ! $current->payment_due_at->isFuture()) {
                    $this->applyCheckout($session);

                    return;
                }

                $current->checkout_id = null;
                $current->payment_method = $method;
                $current->recordActivity(__('Deposit payment method changed'), $admin, __('Stripe to :method', ['method' => BookingBill::METHODS[$method]]));
            });
            $booking->refresh();
            if ($booking->awaitingManualDeposit() && $booking->payment_method === $method) {
                return;
            }
        }

        throw ValidationException::withMessages(['management' => match ($booking->stage) {
            BookingStage::Confirmed => __('Stripe has already received the deposit. Don’t take another payment.'),
            BookingStage::PaymentProcessing => __('Stripe is processing the deposit. Wait for the result before taking payment.'),
            BookingStage::Expired => __('The deposit checkout has expired. The visit is no longer held.'),
            default => __('We couldn’t confirm the checkout is closed. Check Stripe before accepting another payment.'),
        }]);
    }

    private function closeCheckout(BookingRequest $booking): ?Session
    {
        try {
            $session = app(SessionService::class)->expire($booking->checkout_id);
        } catch (ApiErrorException $error) {
            report($error);

            return $this->retrieveCheckout($booking);
        }

        return $this->matchesDeposit($session, $booking) ? $session : null;
    }

    public static function confirmManual(BookingRequest $booking, string $admin): void
    {
        if (! $booking->awaitingManualDeposit() || ! $booking->payment_due_at?->isFuture()) {
            throw ValidationException::withMessages(['management' => __('This deposit is no longer awaiting payment. Refresh to check the booking.')]);
        }

        $booking->status = 'paid';
        $booking->stage = BookingStage::Confirmed;
        self::recordReceipt($booking, $admin, $booking->payment_method === 'cash' ? 'Cash' : 'PayID');
    }

    public function prepare(BookingRequest $booking): void
    {
        $checkout = $this->checkout($booking->reference, $booking->details['email']);

        $booking->fill([
            'status' => 'pending',
            'stage' => BookingStage::AwaitingDeposit,
            'payment_method' => 'stripe',
            'checkout_id' => $checkout->id,
            'payment_due_at' => CarbonImmutable::createFromTimestampUTC($checkout->expires_at),
        ]);
    }

    public function checkout(string $reference, string $email, ?int $balanceCents = null, ?string $attempt = null): Session
    {
        if (! $this->stripeConfigured()) {
            throw ValidationException::withMessages(['paymentMethod' => __('Online payments are unavailable. Please try again later.')]);
        }

        try {
            $checkout = $this->createCheckout($reference, $email, $balanceCents, $attempt ?? $reference);
        } catch (ApiConnectionException $error) {
            report($error);

            throw ValidationException::withMessages(['paymentMethod' => $balanceCents === null
                ? __('We couldn’t connect to Stripe. Please try again while your time is still held.')
                : __('We couldn’t connect to Stripe. Please check your connection and try again.')]);
        } catch (ApiErrorException $error) {
            report($error);
            $checkout = null;
        }

        if (empty($checkout->id) || empty($checkout->client_secret) || $checkout->livemode !== app()->isProduction()) {
            throw ValidationException::withMessages(['paymentMethod' => __('We couldn’t load the payment options. Please try again.')]);
        }

        return $checkout;
    }

    private function createCheckout(string $reference, string $email, ?int $balanceCents, string $attempt): Session
    {
        $key = 'booking:checkout:'.$attempt;
        $payload = decrypt(Cache::remember($key, now()->addMinutes(self::WINDOW_MINUTES), function () use ($reference, $email, $balanceCents): string {
            $configuration = config('services.stripe.payment_method_configuration');
            $paymentMethods = filled($configuration)
                ? ['payment_method_configuration' => $configuration]
                : ['allowed_payment_method_types' => ['card', 'payto']];

            return encrypt([
                'mode' => 'payment',
                'ui_mode' => Session::UI_MODE_ELEMENTS,
                'return_url' => route('booking', ['reference' => $reference]),
                'client_reference_id' => $reference,
                'customer_email' => $email,
                ...($balanceCents !== null ? ['metadata' => ['purpose' => 'balance']] : []),
                'phone_number_collection' => ['enabled' => false],
                'wallet_options' => ['link' => ['display' => 'never']],
                ...$paymentMethods,
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => 'aud',
                        'unit_amount' => $balanceCents ?? BookingRequest::DEPOSIT * 100,
                        'product_data' => ['name' => $balanceCents === null ? 'We Build It booking deposit' : 'We Build It final balance'],
                    ],
                ]],
                'expires_at' => now()->addMinutes(self::WINDOW_MINUTES)->getTimestamp(),
            ]);
        }));

        if ($payload['customer_email'] !== $email) {
            throw ValidationException::withMessages(['paymentMethod' => __('Your email address has changed. Please choose your visit time again to use the new email for payment.')]);
        }

        $stripe = app(SessionService::class);
        $options = ['idempotency_key' => $attempt];

        try {
            $checkout = $stripe->create($payload, $options);
        } catch (InvalidRequestException $error) {
            // An expiry rejected before creation can be corrected under the same key.
            $deadline = now()->addMinutes(self::WINDOW_MINUTES);
            if ($error->getHttpStatus() !== 400 || $error->getStripeParam() !== 'expires_at' || $payload['expires_at'] >= $deadline->timestamp) {
                throw $error;
            }

            $payload['expires_at'] = $deadline->timestamp;
            Cache::put($key, encrypt($payload), $deadline);
            $checkout = $stripe->create($payload, $options);
        }

        $checkout->expires_at ??= $payload['expires_at'];

        return $checkout;
    }

    /** @return array<string, string> */
    public static function paymentMessages(): array
    {
        $expiry = __('Check the expiry date on your card and try again.');
        $securityCode = __('Check the security code on your card and try again.');
        $number = __('Check your card number and try again.');
        $verification = __('Your bank couldn’t verify the payment. Try again or use another payment method.');

        return [
            'failed' => __('Your payment didn’t go through. Try another payment method or contact your bank.'),
            'card_declined' => __('The payment was declined. Use another payment method or contact your bank.'),
            'insufficient_funds' => __('There weren’t enough funds for this payment. Check your balance or use another payment method.'),
            'expired_card' => __('Your card has expired. Use a different card or payment method.'),
            'invalid_expiry_month' => $expiry,
            'invalid_expiry_year' => $expiry,
            'incorrect_cvc' => $securityCode,
            'invalid_cvc' => $securityCode,
            'incorrect_number' => $number,
            'invalid_number' => $number,
            'incorrect_zip' => __('Check that your billing postcode matches the one your bank has on file.'),
            'incorrect_address' => __('Check that your billing address matches the one your bank has on file.'),
            'card_not_supported' => __('This card doesn’t support this payment. Use a different card or payment method.'),
            'authentication_required' => __('Your bank needs you to approve the payment. Follow your bank’s instructions when you try again.'),
            'payment_intent_authentication_failure' => $verification,
            'authentication_failure' => $verification,
            'invalid_authorization' => __('The payment wasn’t authorised. Check your banking app or use another payment method.'),
            'payment_method_provider_timeout' => __('The payment approval timed out. Approve the next request in your banking app or use another payment method.'),
            'bank_account_declined' => __('This bank account can’t be used for this payment. Use another account or payment method.'),
            'duplicate_transaction' => __('A similar payment was made recently. Check your bank account and contact us before paying again.'),
            'issuer_not_available' => __('We couldn’t reach your bank. Try again later or use another payment method.'),
            'processing_error' => __('There was a problem processing the payment. Try again later or use another payment method.'),
        ];
    }

    private function isDeposit(Session $checkout): bool
    {
        return $checkout->livemode === app()->isProduction() && $checkout->mode === Session::MODE_PAYMENT
            && $checkout->currency === 'aud' && $checkout->amount_total === BookingRequest::DEPOSIT * 100
            && filled($checkout->id) && Str::isUuid($checkout->client_reference_id);
    }

    public function failureAdvice(PaymentIntent $intent): string
    {
        $error = $intent->last_payment_error ?? null;
        $messages = self::paymentMessages();
        $decline = $error->decline_code ?? null;
        if ($decline && $decline !== 'generic_decline') {
            return $messages[$decline] ?? $messages['card_declined'];
        }

        return $messages[$error->code ?? ''] ?? $messages[$decline ? 'card_declined' : 'failed'];
    }

    public function failureMessage(BookingRequest $booking): string
    {
        $key = 'booking:failure:'.$booking->reference;
        $message = Cache::get($key);
        if (is_string($message)) {
            return $message;
        }

        $checkout = $this->retrieveCheckout($booking);
        if ($checkout && $checkout->status === Session::STATUS_COMPLETE && $checkout->payment_status === Session::PAYMENT_STATUS_UNPAID
            && ($checkout->payment_intent ?? null) instanceof PaymentIntent) {
            $message = $this->failureAdvice($checkout->payment_intent);
            Cache::put($key, $message, now()->addDay());

            return $message;
        }

        return self::paymentMessages()['failed'];
    }

    public function applyCheckout(Session $checkout, bool $paymentFailed = false): void
    {
        if (! $this->isDeposit($checkout)) {
            return;
        }

        $status = match ([$checkout->status, $checkout->payment_status, $paymentFailed]) {
            [Session::STATUS_COMPLETE, Session::PAYMENT_STATUS_PAID, false] => 'paid',
            [Session::STATUS_COMPLETE, Session::PAYMENT_STATUS_UNPAID, true] => 'failed',
            [Session::STATUS_EXPIRED, Session::PAYMENT_STATUS_UNPAID, false] => 'expired',
            default => null,
        };

        DB::transaction(function () use ($checkout, $status, $paymentFailed): void {
            $booking = BookingRequest::where('reference', $checkout->client_reference_id)
                ->where('checkout_id', $checkout->id)
                ->whereIn('payment_method', ['stripe', 'card'])
                ->whereIn('status', ['pending', 'expired'])
                ->lockForUpdate()->first();
            if (! $booking) {
                return;
            }

            $closed = $booking->status === 'expired' || ! $booking->payment_due_at?->isFuture();
            if ($status === 'paid') {
                if ($closed) {
                    $this->recordLateDeposit($booking);

                    return;
                }

                $booking->status = 'paid';
                $booking->stage = BookingStage::Confirmed;
                self::recordReceipt($booking, 'system', 'Stripe');

                return;
            }

            if ($booking->status === 'expired' && ! $booking->deposit_check_pending) {
                return;
            }

            $intent = $checkout->payment_intent ?? null;
            if ($status !== null || $closed) {
                $booking->status = $status ?? 'expired';
                $booking->stage = BookingStage::Expired;
                $booking->deposit_check_pending = $status === null;
                if ($status === 'failed' && $intent instanceof PaymentIntent) {
                    Cache::put('booking:failure:'.$booking->reference, $this->failureAdvice($intent), now()->addDay());
                }
            } elseif ($checkout->payment_status === Session::PAYMENT_STATUS_UNPAID && ! $paymentFailed) {
                if ($checkout->status === Session::STATUS_COMPLETE || ($intent instanceof PaymentIntent && $intent->status === PaymentIntent::STATUS_PROCESSING)) {
                    $booking->stage = BookingStage::PaymentProcessing;
                } elseif ($checkout->status === Session::STATUS_OPEN && $intent instanceof PaymentIntent && $intent->status === PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD) {
                    $booking->stage = BookingStage::AwaitingDeposit;
                }
            }

            if ($booking->isDirty()) {
                $booking->saveOrFail();
            }
        });
    }

    private function recordLateDeposit(BookingRequest $booking): void
    {
        $booking->status = 'paid';
        $booking->stage = BookingStage::Cancelled;
        $booking->deposit_check_pending = false;
        $booking->remind_at = null;
        $booking->cancelled_by = 'system';
        $booking->cancellation_reason = __('Stripe confirmed the deposit after the payment window closed. The time was released.');
        $booking->customer_message = __('Your payment window closed before we could confirm your deposit. We’ve released your time and will contact you about your payment. Please don’t pay again.');
        $booking->refund_status = 'review';
        $booking->refund_amount = BookingRequest::DEPOSIT;
        $booking->refund_requested_at = now();
        $booking->recordActivity(__('Deposit confirmed after deadline'), 'system', 'Stripe · $'.BookingRequest::DEPOSIT);
        $booking->saveOrFail();

        QuoteRequest::where('booking_request_id', $booking->id)->update(['booking_request_id' => null]);
        BookingDecision::send($booking, __('Late deposit needs review'), $booking->cancellation_reason, owner: true, refundUpdate: true);
        BookingDecision::send($booking, __('Your deposit was confirmed after the payment window closed'), $booking->customer_message, refundUpdate: true);
    }

    private static function recordReceipt(BookingRequest $booking, string $actor, string $method): void
    {
        $booking->recordActivity(__('Deposit received'), $actor, $method.' · $'.BookingRequest::DEPOSIT);
        $booking->saveOrFail();
        if (isset($booking->job['quote'])) {
            QuoteRequest::where('booking_request_id', $booking->id)->update(['stage_changed_at' => now()]);
        }
        BookingUpdate::sendFor($booking);
    }

    public function reconcileOverdue(BookingRequest $booking): void
    {
        if ($booking->status !== 'pending' || ! $booking->checkout_id || ! $booking->payment_due_at?->lessThanOrEqualTo(now())) {
            return;
        }

        if (Cache::add('booking:stripe-recheck:'.$booking->id, true, 60)) {
            $this->check($booking);
        }
    }

    public function retrieveCheckout(BookingRequest $booking, bool $includeCharge = false): ?Session
    {
        if (! $booking->checkout_id || ! $this->hasStripeSecret()) {
            return null;
        }

        try {
            $checkout = app(SessionService::class)->retrieve($booking->checkout_id, [
                'expand' => [$includeCharge ? 'payment_intent.latest_charge' : 'payment_intent'],
            ]);
        } catch (ApiErrorException $error) {
            report($error);

            return null;
        }

        return $this->matchesDeposit($checkout, $booking) ? $checkout : null;
    }

    private function matchesDeposit(Session $checkout, BookingRequest $booking): bool
    {
        return $this->isDeposit($checkout) && $checkout->id === $booking->checkout_id && $checkout->client_reference_id === $booking->reference;
    }

    private function refreshStripe(BookingRequest $booking): ?Session
    {
        $checkout = $this->retrieveCheckout($booking);
        if ($checkout) {
            $intent = $checkout->payment_intent ?? null;
            try {
                $this->applyCheckout($checkout, paymentFailed: $checkout->status === Session::STATUS_COMPLETE
                    && $intent instanceof PaymentIntent
                    && in_array($intent->status, [PaymentIntent::STATUS_CANCELED, PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD], true));
            } catch (Throwable $error) {
                if ($checkout->payment_status !== Session::PAYMENT_STATUS_PAID) {
                    throw $error;
                }

                report($error);
            }
        }

        $booking->refresh();

        return $checkout;
    }

    /** @return array{canPay: bool, message: string|null} */
    public function pendingCheckout(?Session $checkout): array
    {
        if (! $checkout) {
            return ['canPay' => false, 'message' => __('We couldn’t check your payment with Stripe. We’ll check again automatically. Please don’t pay again yet.')];
        }

        $intent = $checkout->payment_intent ?? null;
        if ($checkout->status === Session::STATUS_OPEN && $checkout->payment_status === Session::PAYMENT_STATUS_UNPAID) {
            if ($intent === null) {
                return ['canPay' => true, 'message' => null];
            }

            if ($intent instanceof PaymentIntent && $intent->status === PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD) {
                $error = $intent->last_payment_error ?? null;

                return [
                    'canPay' => ($error->decline_code ?? $error->code ?? null) !== 'duplicate_transaction',
                    'message' => $error ? $this->failureAdvice($intent) : null,
                ];
            }

            if ($intent instanceof PaymentIntent && $intent->status === PaymentIntent::STATUS_REQUIRES_ACTION) {
                return ['canPay' => false, 'message' => __('Your bank needs you to approve the payment. Check your banking app or the original payment window.')];
            }
        }

        return ['canPay' => false, 'message' => __('Your payment is being processed. We’ll update this page automatically. Please don’t pay again.')];
    }

    /** @return array{canPay: bool, message: string|null, confirming?: bool}|null */
    public function check(BookingRequest $booking, bool $restorePaymentForm = false): ?array
    {
        if ($booking->status !== 'pending' && ! $booking->deposit_check_pending) {
            return null;
        }

        $this->expireIfDue($booking);
        $checkout = null;
        if ($booking->checkout_id && ($booking->status === 'pending' || $booking->deposit_check_pending)) {
            $checkout = $this->refreshStripe($booking);
            $this->expireIfDue($booking);
        }

        if ($booking->status !== 'pending') {
            return null;
        }

        if ($checkout?->payment_status === Session::PAYMENT_STATUS_PAID) {
            return [
                'canPay' => false,
                'confirming' => true,
                'message' => __('We’ve received your deposit and are confirming your visit. Please don’t pay again.'),
            ];
        }

        if (! $booking->alerted_at && $booking->payment_due_at?->lessThanOrEqualTo(now()->addMinutes(15))) {
            $this->alertOwner($booking);
        }

        $check = $booking->checkout_id ? $this->pendingCheckout($checkout) : null;
        if ($restorePaymentForm && ($check['canPay'] ?? false) && $booking->payment_due_at?->isFuture()
            && filled($checkout->client_secret ?? null)) {
            session()->cache()->put('booking.card.'.$booking->reference, $checkout->client_secret, $booking->payment_due_at);
        }

        return $check;
    }

    private function expireIfDue(BookingRequest $booking): void
    {
        if ($booking->status !== 'pending' || $booking->payment_due_at?->isFuture()) {
            return;
        }

        BookingRequest::whereKey($booking->id)->where('status', 'pending')
            ->where('payment_due_at', $booking->payment_due_at)
            ->where('checkout_id', $booking->checkout_id)
            ->update([
                'status' => 'expired',
                'stage' => BookingStage::Expired,
                'deposit_check_pending' => filled($booking->checkout_id),
            ]);
        $booking->refresh();
    }

    private function alertOwner(BookingRequest $booking): void
    {
        try {
            $queued = DB::transaction(function () use ($booking): bool {
                if (! BookingRequest::whereKey($booking->id)->whereNull('alerted_at')->where('status', 'pending')->update(['alerted_at' => now()])) {
                    return false;
                }

                BookingUpdate::sendFor($booking);

                return true;
            });
        } catch (Throwable $error) {
            report($error);

            return;
        }

        if ($queued) {
            Log::warning('Check the outstanding booking deposit.', ['reference' => $booking->reference, 'customer_reference' => $booking->customerReference(), 'method' => $booking->payment_method]);
        }
    }
}
