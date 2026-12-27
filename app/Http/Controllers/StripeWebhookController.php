<?php

namespace App\Http\Controllers;

use App\Actions\BookingBalance;
use App\Actions\BookingDeposit;
use App\Actions\BookingRefund;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Stripe\Checkout\Session;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Exception\UnexpectedValueException;
use Stripe\Refund;
use Stripe\Webhook;

class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, BookingDeposit $deposits, BookingBalance $balances, BookingRefund $refunds): Response
    {
        $secret = config('services.stripe.webhook_secret');

        if (blank($secret)) {
            return response()->noContent(503);
        }

        try {
            $event = Webhook::constructEvent($request->getContent(), $request->header('Stripe-Signature', ''), $secret);
        } catch (SignatureVerificationException|UnexpectedValueException) {
            return response()->noContent(400);
        }

        if ($event->livemode !== app()->isProduction()) {
            return response()->noContent();
        }

        $object = $event->data->object ?? null;
        if ($object instanceof Refund && in_array($event->type, [Event::REFUND_FAILED, Event::REFUND_UPDATED], true)) {
            return response()->noContent($refunds->webhook($object) ? 204 : 503);
        }

        $expectedStatus = match ($event->type) {
            Event::CHECKOUT_SESSION_COMPLETED,
            Event::CHECKOUT_SESSION_ASYNC_PAYMENT_SUCCEEDED,
            Event::CHECKOUT_SESSION_ASYNC_PAYMENT_FAILED => Session::STATUS_COMPLETE,
            Event::CHECKOUT_SESSION_EXPIRED => Session::STATUS_EXPIRED,
            default => null,
        };

        if ($object instanceof Session && $expectedStatus !== null && $object->status === $expectedStatus) {
            $failed = $event->type === Event::CHECKOUT_SESSION_ASYNC_PAYMENT_FAILED;
            if (($object->metadata->purpose ?? null) === 'balance') {
                $balances->webhook($object, $failed);
            } else {
                $deposits->applyCheckout($object, paymentFailed: $failed);
            }
        }

        return response()->noContent();
    }
}
