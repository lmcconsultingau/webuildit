<?php

namespace App\Actions;

use App\Models\BookingRequest;
use App\Notifications\BookingDecision;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;
use Stripe\Service\Checkout\SessionService;

class BookingBalance
{
    public function __construct(private BookingDeposit $payments) {}

    public static function amount(BookingRequest $booking): int
    {
        return BookingBill::pending($booking) ? max(0, BookingBill::for($booking)->balanceCents ?? 0) : 0;
    }

    public function start(BookingRequest $booking): void
    {
        $amount = self::amount($booking);
        $email = $booking->details['email'] ?? null;
        if (! $amount || blank($email) || $booking->final_checkout_id) {
            throw ValidationException::withMessages(['paymentMethod' => __('Refresh to check the latest balance before paying.')]);
        }

        $version = $booking->managementVersion();
        $session = $this->payments->checkout($booking->reference, $email, $amount, 'balance-'.$booking->reference.'-'.$version);
        if (! $this->matches($booking, $session) || $session->status !== Session::STATUS_OPEN
            || $session->payment_status !== Session::PAYMENT_STATUS_UNPAID || $session->expires_at <= now()->getTimestamp()) {
            throw ValidationException::withMessages(['paymentMethod' => __('Please refresh to check your payment before trying again.')]);
        }

        BookingManagement::update($booking->id, $version, function (BookingRequest $current) use ($session): void {
            $current->final_checkout_id = $session->id;
            $current->final_checkout_expires_at = CarbonImmutable::createFromTimestampUTC($session->expires_at);
            $current->final_alerted_at = null;
        });
        $booking->refresh();
        Cache::forget('booking:balance-failure:'.$booking->reference);
        session()->cache()->put('booking.balance.'.$session->id, $session->client_secret, $booking->final_checkout_expires_at);
    }

    private function matches(BookingRequest $booking, Session $session): bool
    {
        return filled($session->id) && ($session->metadata->purpose ?? null) === 'balance'
            && $session->livemode === app()->isProduction() && $session->mode === Session::MODE_PAYMENT
            && $session->client_reference_id === $booking->reference && $session->currency === 'aud'
            && $session->amount_total > 0 && $session->amount_total === self::amount($booking);
    }

    private function retrieve(BookingRequest $booking): ?Session
    {
        if (! $booking->final_checkout_id || ! $this->payments->stripeConfigured()) {
            return null;
        }

        try {
            $session = app(SessionService::class)->retrieve($booking->final_checkout_id, ['expand' => ['payment_intent.latest_charge']]);
        } catch (ApiErrorException $error) {
            report($error);

            return null;
        }

        return $session->id === $booking->final_checkout_id && $this->matches($booking, $session) ? $session : null;
    }

    public function webhook(Session $session, bool $failed): void
    {
        if (! filled($session->id) || ! Str::isUuid($session->client_reference_id)) {
            return;
        }
        $booking = BookingRequest::where('final_checkout_id', $session->id)->first();
        if (! $booking || ! $this->matches($booking, $session)) {
            return;
        }

        if (($failed && is_string($session->payment_intent ?? null)) || $session->payment_status === Session::PAYMENT_STATUS_PAID) {
            $expanded = $this->retrieve($booking);
            if ($expanded?->status === Session::STATUS_COMPLETE && ($failed || $expanded->payment_status === Session::PAYMENT_STATUS_PAID)) {
                $session = $expanded;
                $failed = $session->payment_status === Session::PAYMENT_STATUS_UNPAID;
            }
        }
        $this->apply($booking, $session, $failed);
    }

    private function apply(BookingRequest $booking, Session $session, bool $failed = false): void
    {
        $paid = $session->status === Session::STATUS_COMPLETE && $session->payment_status === Session::PAYMENT_STATUS_PAID && ! $failed;
        $expired = $session->status === Session::STATUS_EXPIRED;
        $failed = $session->status === Session::STATUS_COMPLETE && ($failed || in_array($session->payment_intent->status ?? null,
            [PaymentIntent::STATUS_CANCELED, PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD], true));
        if (! $paid && ! (($expired || $failed) && $session->payment_status === Session::PAYMENT_STATUS_UNPAID)) {
            return;
        }

        DB::transaction(function () use ($booking, $session, $paid, $expired): void {
            $current = BookingRequest::whereKey($booking->id)->where('final_checkout_id', $session->id)->lockForUpdate()->first();
            if (! $current || ! $this->matches($current, $session)) {
                return;
            }

            if ($paid) {
                $details = $session->payment_intent->latest_charge->payment_method_details ?? null;
                $method = match ($details->type ?? null) {
                    'card' => match ($details->card->wallet->type ?? null) {
                        'apple_pay' => 'apple_pay',
                        'google_pay' => 'google_pay',
                        default => 'card',
                    },
                    'payto' => 'payto',
                    default => 'stripe',
                };
                BookingBill::record($current, $method, 'system', $session->id);
            } else {
                $current->final_checkout_id = null;
                $current->recordActivity($expired ? __('Online checkout closed') : __('Online balance payment failed'), 'system');
            }
            $current->final_checkout_expires_at = null;
            $current->saveOrFail();

            if (! $paid && ! $expired) {
                $intent = $session->payment_intent ?? null;
                Cache::put('booking:balance-failure:'.$current->reference, $intent instanceof PaymentIntent
                    ? $this->payments->failureAdvice($intent) : BookingDeposit::paymentMessages()['failed'], now()->addDay());
            }
        });
    }

    public function failureMessage(BookingRequest $booking): ?string
    {
        return Cache::get('booking:balance-failure:'.$booking->reference);
    }

    /** @return array{canPay: bool, message: string|null}|null */
    public function check(BookingRequest $booking, bool $restore = false): ?array
    {
        $session = $this->retrieve($booking);
        if ($session) {
            $this->apply($booking, $session);
        }
        $booking->refresh();
        if (! self::amount($booking)) {
            return null;
        }
        if (! $booking->final_checkout_id) {
            if ($session?->status === Session::STATUS_EXPIRED) {
                return ['canPay' => true, 'message' => __('The checkout has closed. You can start a new payment.')];
            }

            return ['canPay' => true, 'message' => $this->failureMessage($booking)];
        }
        if ($session?->id !== $booking->final_checkout_id) {
            return $this->payments->pendingCheckout(null);
        }
        $check = $this->payments->pendingCheckout($session);
        if ($check['canPay'] && (! $booking->final_checkout_expires_at?->isFuture() || blank($session->client_secret))) {
            return ['canPay' => false, 'message' => __('We’re checking the payment status. Please don’t pay again.')];
        }
        if ($restore && $check['canPay']) {
            session()->cache()->put('booking.balance.'.$session->id, $session->client_secret, $booking->final_checkout_expires_at);
        }

        return $check;
    }

    public function close(BookingRequest $booking): void
    {
        $session = $this->retrieve($booking);
        if ($session && $this->payments->pendingCheckout($session)['canPay']) {
            try {
                $session = app(SessionService::class)->expire($session->id);
            } catch (ApiErrorException $error) {
                report($error);
                $session = $this->retrieve($booking);
            }
        }
        if ($session && $session->id === $booking->final_checkout_id) {
            $this->apply($booking, $session);
        }
        if ($booking->refresh()->final_checkout_id && ! $booking->final_paid_at) {
            throw ValidationException::withMessages(['management' => __('We couldn’t confirm the checkout is closed. Check Stripe before accepting another payment.')]);
        }
    }

    public function reconcile(BookingRequest $booking): void
    {
        $checkoutId = $booking->final_checkout_id;
        $this->check($booking);
        if ($booking->final_checkout_id !== $checkoutId || $booking->final_paid_at || $booking->final_alerted_at) {
            return;
        }

        DB::transaction(function () use ($booking, $checkoutId): void {
            $current = BookingRequest::whereKey($booking->id)->where('final_checkout_id', $checkoutId)
                ->whereNull('final_alerted_at')->whereNull('final_paid_at')->lockForUpdate()->first();
            if ($current && self::amount($current)) {
                $current->final_alerted_at = now();
                $current->saveOrFail();
                BookingDecision::send($current, __('Check the outstanding balance'),
                    __('The final payment is still pending. Check Stripe before accepting another payment.'),
                    owner: true, pendingCheckoutId: $checkoutId);
            }
        });
    }
}
