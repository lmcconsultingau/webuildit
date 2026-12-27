<?php

namespace App\Actions;

use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Notifications\BookingDecision;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Stripe\Charge;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;
use Stripe\Refund;
use Stripe\Service\RefundService;
use Throwable;

/** @phpstan-import-type RefundParts from BookingRequest */
class BookingRefund
{
    public static function canCheck(BookingRequest $booking): bool
    {
        return $booking->stage === BookingStage::Cancelled && $booking->status === 'paid'
            && in_array($booking->refund_status, ['failed', 'review'], true) && $booking->refund_requested_at
            && in_array($booking->payment_method, ['stripe', 'card'], true);
    }

    /** Returns the number of prior attempts only when a separate retry can be offered. */
    public function check(BookingRequest $booking, string $version, string $admin, ?int $retryAfter = null): ?int
    {
        if (! self::canCheck($booking) || $booking->managementVersion() !== $version) {
            throw ValidationException::withMessages(['management' => __('Refresh to check the latest refund status.')]);
        }

        $intent = $this->depositIntent($booking, includeCharge: true);
        if (! $intent) {
            throw ValidationException::withMessages(['management' => __('We couldn’t verify the original deposit with Stripe. Check the payment in Stripe before continuing.')]);
        }

        try {
            [$refund, $attempts] = $this->reviewRefunds($booking, $intent);
            if (! $refund && $retryAfter === null) {
                return $attempts;
            }
            if (! $refund && $retryAfter !== $attempts) {
                throw ValidationException::withMessages(['management' => __('The refund history has changed. Check the refund status again.')]);
            }

            BookingManagement::update($booking->id, $version, function (BookingRequest $current) use ($admin, $intent, $refund, $attempts): void {
                if (! $refund) {
                    $refund = $this->createRefund($current, $intent, $attempts);
                    if (! $this->matches($refund, $current, $intent)) {
                        throw ValidationException::withMessages(['management' => __('Stripe returned unexpected refund details. Check the refund status again.')]);
                    }
                    $current->recordActivity(__('Stripe refund retried'), $admin);
                }
                $this->apply($current, $refund, $admin);
            });
        } catch (ApiErrorException $error) {
            report($error);
            throw ValidationException::withMessages(['management' => __('We couldn’t confirm the refund with Stripe. Check the refund status again before retrying.')]);
        }

        return null;
    }

    /** @return array{Refund|RefundParts|null, int} */
    private function reviewRefunds(BookingRequest $booking, PaymentIntent $intent): array
    {
        $refunds = app(RefundService::class)->all(['payment_intent' => $intent->id, 'limit' => 100]);
        if ($refunds->has_more !== false) {
            throw ValidationException::withMessages(['management' => __('We couldn’t verify the full refund history. Review this payment in Stripe.')]);
        }

        $charge = $intent->latest_charge;
        if (! $charge instanceof Charge || $charge->payment_intent !== $intent->id
            || $charge->paid !== true || $charge->captured !== true
            || $charge->currency !== 'aud' || $charge->amount_captured !== BookingRequest::DEPOSIT * 100) {
            throw ValidationException::withMessages(['management' => __('We couldn’t verify the original deposit. Review this payment in Stripe.')]);
        }
        if ($charge->disputed !== false) {
            throw ValidationException::withMessages(['management' => __('This payment was disputed. Review the dispute in Stripe before taking any further action.')]);
        }

        $active = null;
        $seen = [];
        $returned = [];
        $pending = [];
        $approved = $booking->refund_amount * 100;
        foreach ($refunds->data as $refund) {
            if ($refund->payment_intent !== $intent->id || $refund->currency !== 'aud' || blank($refund->id)
                || isset($seen[$refund->id]) || $refund->amount <= 0 || $refund->amount > $approved
                || (isset($refund->charge) && $refund->charge !== $charge->id)) {
                throw ValidationException::withMessages(['management' => __('The refund details don’t match this booking. Review the amounts in Stripe.')]);
            }
            $seen[$refund->id] = true;
            if (($refund->failure_reason ?? null) === 'charge_for_pending_refund_disputed') {
                throw ValidationException::withMessages(['management' => __('This payment was disputed. Review the dispute in Stripe before taking any further action.')]);
            }
            if (in_array($refund->status, [Refund::STATUS_CANCELED, Refund::STATUS_FAILED], true)) {
                continue;
            }
            if ($refund->status === Refund::STATUS_SUCCEEDED) {
                $returned[$refund->id] = $refund->amount;
            } elseif ($refund->status === Refund::STATUS_PENDING) {
                $pending[$refund->id] = $refund->amount;
            } else {
                throw ValidationException::withMessages(['management' => __('This payment needs review in Stripe. No new refund has been requested.')]);
            }
            $active = $refund;
        }

        $confirmed = array_sum($returned);
        $total = $confirmed + array_sum($pending);
        $previous = $booking->refund_parts;
        if (($booking->refund_reference && ! isset($seen[$booking->refund_reference]))
            || ($previous && ($previous['intent'] !== $intent->id || array_diff_key($previous['returned'] + $previous['pending'], $seen)))
            || $total > $approved || (! $active && ($charge->amount_refunded !== 0 || $charge->refunded !== false))
            || ! in_array($charge->amount_refunded, [0, $confirmed, $total], true)) {
            throw ValidationException::withMessages(['management' => __('We couldn’t verify that it’s safe to issue a refund. Review the original payment and refunds in Stripe.')]);
        }

        if ($previous || ($active && $active->amount < $approved)) {
            if ($charge->amount_refunded < $confirmed) {
                throw ValidationException::withMessages(['management' => __('The refund totals don’t match. Check this payment in Stripe.')]);
            }
            ksort($returned);
            ksort($pending);

            return [['intent' => $intent->id, 'returned' => $returned, 'pending' => $pending], count($seen)];
        }

        return [$active, count($refunds->data)];
    }

    public static function complete(BookingRequest $booking): void
    {
        $booking->refund_status = 'refunded';
        BookingDecision::send($booking, __('Your refund has been processed'), __('We’ve refunded $:amount from your deposit.', [
            'amount' => $booking->refund_amount,
        ]), refundUpdate: true);
    }

    /** Return false when Stripe should retry delivery because we couldn't verify the deposit. */
    public function webhook(Refund $refund): bool
    {
        if ($refund->status !== Refund::STATUS_FAILED || blank($refund->id) || ! is_string($refund->payment_intent)) {
            return true;
        }

        $booking = BookingRequest::where('refund_parts->intent', $refund->payment_intent)
            ->whereIn('refund_status', ['review', 'refunded'])->first(['id']);
        if ($booking) {
            DB::transaction(function () use ($booking, $refund): void {
                $booking->refreshForUpdate();
                $parts = $booking->refund_parts;
                if (! $parts || $parts['intent'] !== $refund->payment_intent || $refund->currency !== 'aud'
                    || $booking->stage !== BookingStage::Cancelled || $booking->status !== 'paid'
                    || ! in_array($booking->payment_method, ['stripe', 'card'], true)) {
                    return;
                }
                $amount = $parts['returned'][$refund->id] ?? $parts['pending'][$refund->id] ?? null;
                if ($amount && $amount === $refund->amount) {
                    unset($parts['returned'][$refund->id], $parts['pending'][$refund->id]);
                    $this->applyParts($booking, $parts, 'system');
                    $booking->saveOrFail();
                }
            });

            return true;
        }

        $booking = BookingRequest::where('refund_reference', $refund->id)
            ->where('stage', BookingStage::Cancelled)->where('status', 'paid')
            ->whereIn('payment_method', ['stripe', 'card'])->whereNotNull('refund_requested_at')
            ->whereIn('refund_status', ['processing', 'refunded'])->first();
        if (! $booking || $booking->refund_reference !== $refund->id) {
            return true;
        }

        $intent = $this->depositIntent($booking);
        if (! $intent) {
            return false;
        }
        if ($this->matches($refund, $booking, $intent)) {
            $this->recordResult($booking, $refund);
        }

        return true;
    }

    public function __invoke(BookingRequest $booking): void
    {
        if ($booking->refund_parts && self::canCheck($booking)) {
            try {
                $this->check($booking, $booking->managementVersion(), 'system');
            } catch (ValidationException) {
                // Keep the last verified amounts under review until Stripe can confirm the full history.
            }

            return;
        }

        if ($booking->stage !== BookingStage::Cancelled || ! $booking->refund_requested_at
            || ! in_array($booking->refund_status, ['pending', 'processing'], true)
            || ! in_array($booking->payment_method, ['stripe', 'card'], true)) {
            return;
        }

        try {
            $refund = $this->stripeRefund($booking);
        } catch (ValidationException $error) {
            $this->recordResult($booking, null, $error->errors()['management'][0]);

            return;
        } catch (Throwable $error) {
            report($error);

            if ($booking->refund_status !== 'processing' && ($booking->refund_reference || $booking->refund_requested_at->gt(now()->subHour()))) {
                return;
            }
            $refund = null;
        }

        $this->recordResult($booking, $refund);
    }

    /** @param Refund|RefundParts|null $refund */
    private function recordResult(BookingRequest $booking, Refund|array|null $refund, ?string $reviewReason = null): void
    {
        DB::transaction(function () use ($booking, $refund, $reviewReason): void {
            $current = BookingRequest::lockForUpdate()->findOrFail($booking->id);
            if ($current->refund_reference !== $booking->refund_reference || $current->refund_amount !== $booking->refund_amount
                || $current->refund_parts != $booking->refund_parts
                || $current->checkout_id !== $booking->checkout_id || $current->stage !== BookingStage::Cancelled) {
                return;
            }
            // A bank failure still applies if the scheduled check just recorded success for this refund.
            if ($current->refund_status !== $booking->refund_status
                && ! ($current->refund_status === 'refunded' && $refund instanceof Refund && $refund->status === Refund::STATUS_FAILED)) {
                return;
            }
            if ($reviewReason !== null) {
                $current->refund_status = 'review';
                $current->recordActivity(__('Stripe refund needs review'), 'system', $reviewReason);
                BookingDecision::send($current, __('Check this refund in Stripe'), $reviewReason, owner: true, refundUpdate: true);
            } elseif ($refund || $current->refund_status !== 'processing') {
                $this->apply($current, $refund, 'system');
            }
            $this->alertIfOverdue($current);
            $current->saveOrFail();
        });
    }

    private function alertIfOverdue(BookingRequest $booking): void
    {
        $started = $booking->refund_processing_at ?? $booking->refund_requested_at;
        if ($booking->refund_status !== 'processing' || $booking->refund_alerted_at || ! $started
            || $started->gt(now()->subHours(BookingRequest::REFUND_REVIEW_HOURS))) {
            return;
        }

        $booking->refund_alerted_at = now();
        $booking->recordActivity(__('Stripe refund still processing after 24 hours'), 'system');
        BookingDecision::send($booking, __('Check your pending Stripe refund'),
            __('We’re still waiting for confirmation of the $:amount refund after 24 hours. Check its status in Stripe. We’ll keep checking automatically.', [
                'amount' => $booking->refund_amount,
            ]), owner: true, refundUpdate: true);
    }

    /** @param RefundParts $parts */
    private function applyParts(BookingRequest $booking, array $parts, string $actor): void
    {
        if ($booking->refund_parts == $parts) {
            return;
        }

        $previous = $booking->refund_parts;
        $booking->refund_parts = $parts;
        $returned = array_sum($parts['returned']);
        $due = $booking->refund_amount * 100 - $returned;
        if ($due === 0) {
            self::complete($booking);
            $booking->recordActivity(__('Stripe refunds confirmed in full'), $actor);

            return;
        }

        $booking->refund_status = 'review';
        $message = __('Stripe has returned :returned. The outstanding amount is :due. Check for pending refunds in Stripe before returning any more.', [
            'returned' => BookingBill::money($returned), 'due' => BookingBill::money($due),
        ]);
        $booking->recordActivity(__('Partial Stripe refund'), $actor, $message);
        $failed = $previous && array_diff_key($previous['returned'] + $previous['pending'], $parts['returned'] + $parts['pending']);
        if (! $previous || $failed) {
            BookingDecision::send($booking, __('Check this partial refund in Stripe'), $message, owner: true, refundUpdate: true);
        }
        if ($failed) {
            BookingDecision::send($booking, __('An update on your refund'), __('Part of your refund didn’t go through. We’re looking into it and will contact you to sort it out.'), refundUpdate: true);
        }
    }

    /** @param Refund|RefundParts|null $refund */
    private function apply(BookingRequest $booking, Refund|array|null $refund, string $actor): void
    {
        if (is_array($refund)) {
            $this->applyParts($booking, $refund, $actor);

            return;
        }

        $booking->refund_reference = $refund->id ?? $booking->refund_reference;
        if ($refund?->status === Refund::STATUS_SUCCEEDED) {
            self::complete($booking);
            $booking->recordActivity(__('Stripe refund processed'), $actor);
        } elseif ($refund?->status === Refund::STATUS_PENDING) {
            if ($booking->refund_status !== 'processing') {
                $booking->refund_processing_at = isset($refund->created) ? CarbonImmutable::createFromTimestampUTC($refund->created) : now();
                $booking->refund_alerted_at = null;
                $booking->recordActivity(__('Stripe refund pending'), $actor);
            }
            $booking->refund_status = 'processing';
        } else {
            $booking->refund_status = 'failed';
            if ($refund?->status === Refund::STATUS_FAILED) {
                $booking->recordActivity(__('Stripe refund failed'), $actor);
                BookingDecision::send($booking, __('Stripe refund failed'), __('Stripe reported that the $:amount refund failed. Check the original payment before trying again.', [
                    'amount' => $booking->refund_amount,
                ]), owner: true, refundUpdate: true);
                BookingDecision::send($booking, __('An update on your refund'), __('Your $:amount refund didn’t go through. We’re looking into it and will contact you to sort it out.', [
                    'amount' => $booking->refund_amount,
                ]), refundUpdate: true);
            } else {
                $booking->recordActivity(__('Check refund in Stripe'), $actor);
                BookingDecision::send($booking, __('Check this refund in Stripe'), __('We could not confirm this refund. Check Stripe before attempting another refund.'), owner: true, refundUpdate: true);
            }
        }
    }

    private function depositIntent(BookingRequest $booking, bool $includeCharge = false): ?PaymentIntent
    {
        $checkout = app(BookingDeposit::class)->retrieveCheckout($booking, $includeCharge);
        $intent = $checkout?->payment_intent;
        if ($checkout?->payment_status !== Session::PAYMENT_STATUS_PAID || ! $intent instanceof PaymentIntent
            || ! $intent->id || $booking->refund_amount < 1 || $booking->refund_amount > BookingRequest::DEPOSIT) {
            return null;
        }

        return $intent;
    }

    private function createRefund(BookingRequest $booking, PaymentIntent $intent, int $attempts = 0): Refund
    {
        // Reuse the original key after an uncertain response until Stripe shows a failed attempt.
        $key = 'booking-refund-'.$booking->reference.($attempts ? '-retry-'.$attempts : '');

        return app(RefundService::class)->create(['payment_intent' => $intent->id, 'amount' => $booking->refund_amount * 100],
            ['idempotency_key' => $key]);
    }

    /** @return Refund|RefundParts|null */
    private function stripeRefund(BookingRequest $booking): Refund|array|null
    {
        $intent = $this->depositIntent($booking, includeCharge: ! $booking->refund_reference);
        if (! $intent) {
            return null;
        }

        if ($booking->refund_reference) {
            $refund = app(RefundService::class)->retrieve($booking->refund_reference);
        } elseif ($booking->refund_status === 'pending' && $booking->refund_requested_at->gt(now()->subHours(23))) {
            try {
                [$existing, $attempts] = $this->reviewRefunds($booking, $intent);
            } catch (ApiErrorException $error) {
                report($error);
                throw ValidationException::withMessages(['management' => __('We couldn’t verify the full refund history. Review this payment in Stripe.')]);
            }
            if ($existing) {
                return $existing;
            }
            if ($attempts > 0) {
                throw ValidationException::withMessages(['management' => __('Stripe shows a previous refund attempt. Check the payment before trying again.')]);
            }

            $refund = $this->createRefund($booking, $intent);
        } else {
            return null;
        }

        return $this->matches($refund, $booking, $intent) ? $refund : null;
    }

    private function matches(Refund $refund, BookingRequest $booking, PaymentIntent $intent): bool
    {
        return $refund->payment_intent === $intent->id && $refund->amount === $booking->refund_amount * 100
            && $refund->currency === 'aud' && filled($refund->id);
    }
}
