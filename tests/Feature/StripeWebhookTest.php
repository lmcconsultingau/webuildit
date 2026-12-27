<?php

use App\Actions\BookingHolds;
use App\Actions\BookingRefund;
use App\Actions\MaintainBookings;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use App\Notifications\BookingDecision;
use App\Notifications\BookingUpdate;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Stripe\Checkout\Session;
use Stripe\Service\Checkout\SessionService;
use Stripe\Service\RefundService;
use Stripe\WebhookSignature;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    config([
        'services.stripe.webhook_secret' => 'whsec_example',
        'app.owner.email' => 'owner@example.com',
        'app.owner.mobile' => null,
    ]);
});

function pendingStripeBooking(): BookingRequest
{
    return BookingRequest::factory()->create([
        'status' => 'pending',
        'payment_method' => 'stripe',
        'checkout_id' => 'cs_test_booking',
        'payment_due_at' => now()->addMinutes(30),
    ]);
}

/** @param array<string, mixed> $overrides */
function deliverStripeEvent(BookingRequest $booking, array $overrides = [], string $secret = 'whsec_example'): TestResponse
{
    $event = array_replace_recursive([
        'object' => 'event',
        'type' => 'checkout.session.completed',
        'livemode' => false,
        'data' => ['object' => [
            'object' => 'checkout.session',
            'id' => $booking->checkout_id,
            'client_reference_id' => $booking->reference,
            'livemode' => false,
            'mode' => 'payment',
            'status' => 'complete',
            'payment_status' => 'paid',
            'amount_total' => 2000,
            'currency' => 'aud',
        ]],
    ], $overrides);

    return deliverSignedStripeEvent($event, $secret);
}

/** @param array<string, mixed> $event */
function deliverSignedStripeEvent(array $event, string $secret = 'whsec_example'): TestResponse
{
    return test()->postJson(route('stripe.webhook'), $event, [
        'Stripe-Signature' => WebhookSignature::generateSignatureHeader(json_encode($event, JSON_THROW_ON_ERROR), $secret),
    ]);
}

function refundedStripeBooking(): BookingRequest
{
    config(['services.stripe.secret' => 'sk_test_example']);
    $booking = BookingRequest::factory()->create([
        'stage' => BookingStage::Cancelled, 'status' => 'paid', 'payment_method' => 'stripe',
        'checkout_id' => 'cs_test_deposit', 'refund_status' => 'refunded', 'refund_amount' => 10,
        'refund_reference' => 're_returned', 'refund_requested_at' => now()->subDays(10),
    ]);
    test()->mock(RefundService::class)->shouldNotReceive('create');
    test()->mock(SessionService::class)->shouldReceive('retrieve')
        ->with('cs_test_deposit', ['expand' => ['payment_intent']])->andReturn(Session::constructFrom([
            'id' => 'cs_test_deposit', 'client_reference_id' => $booking->reference, 'livemode' => false, 'mode' => 'payment',
            'payment_status' => 'paid', 'status' => 'complete', 'currency' => 'aud', 'amount_total' => 2000,
            'payment_intent' => ['id' => 'pi_deposit', 'object' => 'payment_intent'],
        ]));

    return $booking;
}

/** @return array<string, mixed> */
function stripeRefundFailureEvent(): array
{
    return [
        'object' => 'event', 'type' => 'refund.failed', 'livemode' => false,
        'data' => ['object' => [
            'object' => 'refund', 'id' => 're_returned', 'status' => 'failed', 'payment_intent' => 'pi_deposit',
            'currency' => 'aud', 'amount' => 1000, 'failure_reason' => 'closed_account',
        ]],
    ];
}

test('a returned Stripe refund reopens payment review and alerts both recipients only once', function (string $type) {
    Notification::fake();
    $booking = refundedStripeBooking();
    $event = stripeRefundFailureEvent();
    $event['type'] = $type;

    deliverSignedStripeEvent($event)->assertNoContent();
    deliverSignedStripeEvent(stripeRefundFailureEvent())->assertNoContent();
    $event['type'] = 'refund.updated';
    $event['data']['object']['status'] = 'succeeded';
    deliverSignedStripeEvent($event)->assertNoContent();
    app(MaintainBookings::class)();

    expect(BookingRequest::needsAttention('payments')->sole()->is($booking))->toBeTrue()
        ->and($booking->refresh()->refund_status)->toBe('failed')
        ->and($booking->refund_reference)->toBe('re_returned')
        ->and($booking->activity)->toHaveCount(1)
        ->and(BookingRefund::canCheck($booking))->toBeTrue();
    Notification::assertSentOnDemandTimes(BookingDecision::class, 2);
    Notification::assertSentOnDemand(BookingDecision::class, fn (BookingDecision $notice, array $channels, object $recipient): bool => $notice->forOwner
        && $recipient->routes['mail'] === 'owner@example.com'
        && $notice->toMail($recipient)->actionUrl === route('administration.bookings.show', $booking));
    Notification::assertSentOnDemand(BookingDecision::class, fn (BookingDecision $notice, array $channels, object $recipient): bool => ! $notice->forOwner
        && $recipient->routes['mail'] === $booking->details['email']
        && str_contains($notice->message, '$10') && ! str_contains($notice->message, 'closed_account')
        && $notice->toMail($recipient)->actionUrl === route('contact'));
})->with(['refund.failed', 'refund.updated']);

test('a late failure of one part reopens only the outstanding amount once', function () {
    Notification::fake();
    $booking = refundedStripeBooking();
    $booking->forceFill(['refund_amount' => 20, 'refund_reference' => null, 'refund_parts' => [
        'intent' => 'pi_deposit', 'returned' => ['re_returned' => 1000, 're_other' => 1000], 'pending' => [],
    ]])->save();

    deliverSignedStripeEvent(stripeRefundFailureEvent())->assertNoContent();
    deliverSignedStripeEvent(stripeRefundFailureEvent())->assertNoContent();
    expect(BookingRequest::needsAttention('payments')->sole()->refund_status)->toBe('review')
        ->and($booking->refresh()->refund_parts['returned'])->toBe(['re_other' => 1000]);
    Notification::assertSentOnDemandTimes(BookingDecision::class, 2);
    Notification::assertSentOnDemand(BookingDecision::class, fn (BookingDecision $notice): bool => $notice->forOwner && str_contains($notice->message, 'outstanding amount is $10'));
});

test('a refund failure waits for a verified deposit and suppresses the queued success email', function () {
    config(['queue.default' => 'database']);
    $booking = refundedStripeBooking();
    BookingRefund::complete($booking);
    config(['services.stripe.secret' => null]);
    deliverSignedStripeEvent(stripeRefundFailureEvent())->assertServiceUnavailable();
    expect($booking->refresh()->refund_status)->toBe('refunded');

    config(['services.stripe.secret' => 'sk_test_example']);
    deliverSignedStripeEvent(stripeRefundFailureEvent())->assertNoContent();
    $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 512])->assertSuccessful();
    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($messages)->toHaveCount(2);
    foreach ($messages as $message) {
        expect($message->getOriginalMessage()->getSubject())->not->toContain('Your refund has been processed');
    }
});

test('unrelated or inconsistent refund events leave a completed refund alone', function (array $overrides) {
    Notification::fake();
    $booking = refundedStripeBooking();
    deliverSignedStripeEvent(array_replace_recursive(stripeRefundFailureEvent(), $overrides))->assertNoContent();
    expect($booking->refresh()->refund_status)->toBe('refunded');
    Notification::assertNothingSent();
})->with([
    'live mode' => [['livemode' => true]],
    'earlier refund' => [['data' => ['object' => ['id' => 're_previous']]]],
    'different payment' => [['data' => ['object' => ['payment_intent' => 'pi_other']]]],
    'different currency' => [['data' => ['object' => ['currency' => 'usd']]]],
    'different amount' => [['data' => ['object' => ['amount' => 2000]]]],
]);

test('a signed test payment confirms the visit without a browser return and stays paid on duplicate or late events', function () {
    Notification::fake();
    $booking = pendingStripeBooking();

    deliverStripeEvent($booking)->assertNoContent();
    $this->assertDatabaseHas('booking_requests', ['id' => $booking->id, 'status' => 'paid']);

    deliverStripeEvent($booking)->assertNoContent();
    deliverStripeEvent($booking, [
        'type' => 'checkout.session.expired',
        'data' => ['object' => ['status' => 'expired', 'payment_status' => 'unpaid']],
    ])->assertNoContent();

    $this->assertDatabaseHas('booking_requests', ['id' => $booking->id, 'status' => 'paid']);
    expect($booking->refresh()->activity)->toHaveCount(1)
        ->and($booking->activity[0]['event'])->toBe('Deposit received');
    Notification::assertSentOnDemandTimes(BookingUpdate::class, 2);
});

test('a deposit confirmed one second before the deadline still books the visit', function () {
    Notification::fake();
    $booking = pendingStripeBooking();
    $this->travelTo($booking->payment_due_at->subSecond());

    deliverStripeEvent($booking)->assertNoContent();
    expect($booking->refresh()->stage)->toBe(BookingStage::Confirmed);
});

test('a late deposit is flagged once and cannot reclaim a released time', function (bool $runScheduler) {
    Notification::fake();
    config(['services.stripe.secret' => null]);
    $booking = pendingStripeBooking();
    $booking->update(['starts_at' => now()->addDays(3), 'minutes' => 60]);
    $quote = QuoteRequest::factory()->create(['stage' => QuoteStage::Accepted, 'booking_request_id' => $booking->id]);
    $this->travelTo($booking->payment_due_at->subSecond());
    deliverStripeEvent($booking, ['data' => ['object' => ['payment_status' => 'unpaid']]])->assertNoContent();
    $calendar = app(BookingHolds::class);
    expect($calendar->reservations($booking->starts_at))->toHaveCount(1);

    $this->travelTo($booking->payment_due_at);
    expect($calendar->reservations($booking->starts_at))->toBeEmpty();
    if ($runScheduler) {
        $this->artisan('schedule:run')->assertSuccessful();
        expect($booking->refresh()->status)->toBe('expired')->and($booking->deposit_check_pending)->toBeTrue();
        $this->travel(1)->hour();
    }
    $replacement = BookingRequest::factory()->create(['status' => 'paid', 'starts_at' => $booking->starts_at, 'minutes' => 60]);
    deliverStripeEvent($booking, ['type' => 'checkout.session.async_payment_succeeded'])->assertNoContent();
    deliverStripeEvent($booking, ['type' => 'checkout.session.async_payment_succeeded'])->assertNoContent();

    $reservations = $calendar->reservations($booking->starts_at);
    expect($booking->refresh()->stage)->toBe(BookingStage::Cancelled)
        ->and($booking->remind_at)->toBeNull()
        ->and($booking->deposit_check_pending)->toBeFalse()
        ->and($booking->refund_status)->toBe('review')
        ->and(BookingRefund::canCheck($booking))->toBeTrue()
        ->and(BookingRequest::needsAttention('payments')->whereKey($booking)->exists())->toBeTrue()
        ->and($quote->refresh()->booking_request_id)->toBeNull()
        ->and($reservations)->toHaveCount(1)
        ->and($reservations[0]['booking']->id)->toBe($replacement->id);
    Notification::assertSentOnDemandTimes(BookingDecision::class, 2);
    Notification::assertSentOnDemandTimes(BookingUpdate::class, 0);
})->with(['exactly at the deadline before the scheduler runs' => false, 'after the scheduler releases the time' => true]);

test('payment records the quote closure time once even when Stripe retries', function () {
    $this->freezeSecond();
    Notification::fake();
    $booking = pendingStripeBooking();
    $quote = QuoteRequest::factory()->create(['stage' => QuoteStage::Accepted, 'booking_request_id' => $booking->id,
        'stage_changed_at' => now()->subDay()]);
    $booking->update(['job' => [...$booking->job, 'quote' => $quote->customerReference()]]);

    $closed = now();
    deliverStripeEvent($booking)->assertNoContent();
    $this->travel(5)->seconds();
    deliverStripeEvent($booking)->assertNoContent();

    expect($quote->refresh()->stage_changed_at->equalTo($closed))->toBeTrue();
});

test('production requires both a live event and a live session to confirm a deposit', function () {
    Notification::fake();
    $booking = pendingStripeBooking();
    $booking->update(['checkout_id' => 'cs_live_booking']);
    app()->detectEnvironment(fn (): string => 'production');
    $liveSession = ['data' => ['object' => ['livemode' => true]]];

    deliverStripeEvent($booking)->assertNoContent();
    deliverStripeEvent($booking, ['livemode' => true])->assertNoContent();
    deliverStripeEvent($booking, $liveSession)->assertNoContent();
    expect($booking->refresh()->status)->toBe('pending');
    Notification::assertNothingSent();

    deliverStripeEvent($booking, ['livemode' => true, ...$liveSession])->assertNoContent();
    expect($booking->refresh()->status)->toBe('paid');
    Notification::assertSentOnDemandTimes(BookingUpdate::class, 2);
});

test('a failed confirmation queue write returns 500 and a repeated webhook confirms the same visit once', function () {
    config(['queue.default' => 'database']);
    $booking = pendingStripeBooking();
    Exceptions::fake();
    $attempts = 0;
    Event::listen(JobQueueing::class, function () use (&$attempts): void {
        if (++$attempts === 2) {
            throw new RuntimeException('Temporary queue failure');
        }
    });

    deliverStripeEvent($booking)->assertStatus(500);
    Exceptions::assertReported(RuntimeException::class);
    expect($booking->refresh()->status)->toBe('pending');
    $this->assertDatabaseCount('jobs', 0);

    deliverStripeEvent($booking)->assertNoContent();
    deliverStripeEvent($booking)->assertNoContent();
    expect(BookingRequest::sole()->status)->toBe('paid');
    $this->assertDatabaseCount('jobs', 2);
});

test('Stripe can release an expired unpaid visit', function () {
    $booking = pendingStripeBooking();

    deliverStripeEvent($booking, [
        'type' => 'checkout.session.expired',
        'data' => ['object' => ['status' => 'expired', 'payment_status' => 'unpaid']],
    ])->assertNoContent();

    $this->assertDatabaseHas('booking_requests', ['id' => $booking->id, 'status' => 'expired']);
});

test('payment before the queue runs suppresses the pending alert and delivers both confirmations', function () {
    config(['queue.default' => 'database', 'services.stripe.secret' => null]);
    $booking = pendingStripeBooking();
    $this->travel(15)->minutes();
    $this->artisan('schedule:run')->assertSuccessful();
    $this->assertDatabaseCount('jobs', 1);

    deliverStripeEvent($booking)->assertNoContent();
    $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 512])->assertSuccessful();
    $this->assertDatabaseCount('jobs', 0);
    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($messages)->toHaveCount(2);
    expect($messages[0]->getOriginalMessage()->getSubject())->toContain('Your booking is confirmed');
    expect($messages[1]->getOriginalMessage()->getSubject())->toContain('New confirmed booking');
});

test('a delayed bank payment keeps the visit pending until Stripe reports the outcome', function (string $event, string $payment, string $status) {
    Notification::fake();
    $booking = pendingStripeBooking();

    deliverStripeEvent($booking, ['data' => ['object' => ['payment_status' => 'unpaid']]])->assertNoContent();
    $this->assertDatabaseHas('booking_requests', ['id' => $booking->id, 'status' => 'pending', 'stage' => 'payment_processing']);
    Notification::assertNothingSent();

    deliverStripeEvent($booking, [
        'type' => $event,
        'data' => ['object' => ['payment_status' => $payment]],
    ])->assertNoContent();

    $this->assertDatabaseHas('booking_requests', ['id' => $booking->id, 'status' => $status]);
    expect($booking->refresh()->stage->value)->toBe(match ($status) {
        'paid' => 'confirmed',
        'pending' => 'payment_processing',
        'failed' => 'expired',
    });
    Notification::assertCount($status === 'paid' ? 2 : 0);
})->with([
    'approved' => ['checkout.session.async_payment_succeeded', 'paid', 'paid'],
    'declined' => ['checkout.session.async_payment_failed', 'unpaid', 'failed'],
    'success notification without payment' => ['checkout.session.async_payment_succeeded', 'unpaid', 'pending'],
]);

test('an invalid webhook signature returns 400 and leaves the deposit pending', function () {
    $booking = pendingStripeBooking();

    deliverStripeEvent($booking, secret: 'whsec_wrong')->assertBadRequest();

    $this->assertDatabaseHas('booking_requests', ['id' => $booking->id, 'status' => 'pending']);
});

test('a failed deposit shows only safe advice in the original booking browser', function (string $reason, string $advice) {
    $booking = pendingStripeBooking();
    $url = route('booking', ['reference' => $booking->reference]);
    $checkout = [
        'id' => $booking->checkout_id, 'client_reference_id' => $booking->reference, 'mode' => 'payment',
        'status' => 'complete', 'payment_status' => 'unpaid', 'livemode' => false, 'currency' => 'aud', 'amount_total' => 2000,
        'payment_intent' => [
            'object' => 'payment_intent', 'id' => 'pi_test', 'status' => 'requires_payment_method',
            'last_payment_error' => ['code' => 'card_declined', 'decline_code' => $reason, 'message' => 'Internal risk details'],
        ],
    ];
    config(['services.stripe.secret' => 'sk_test_example']);
    $this->mock(SessionService::class)->shouldReceive('retrieve')->once()
        ->with('cs_test_booking', ['expand' => ['payment_intent']])->andReturn(Session::constructFrom($checkout));

    deliverStripeEvent($booking, [
        'type' => 'checkout.session.async_payment_failed',
        'data' => ['object' => ['payment_status' => 'unpaid', 'payment_intent' => 'pi_test']],
    ])->assertNoContent();

    $this->get($url)->assertDontSeeText('Payment unsuccessful');
    $this->withSession(['booking.result.'.$booking->reference => true])->get($url)
        ->assertSeeText('Payment unsuccessful')->assertSeeText($advice)
        ->assertDontSee('Internal risk details')->assertDontSee($reason);
    $this->get($url)->assertSeeText($advice);
    expect($booking->refresh()->status)->toBe('failed');
})->with([
    ['insufficient_funds', 'There weren’t enough funds'],
    ['incorrect_cvc', 'Check the security code'],
    ['expired_card', 'Your card has expired'],
    ['fraudulent', 'The payment was declined'],
    ['stolen_card', 'The payment was declined'],
    ['lost_card', 'The payment was declined'],
    ['unknown_reason', 'The payment was declined'],
]);

test('an unconfigured webhook returns 503 and leaves the deposit pending', function () {
    $booking = pendingStripeBooking();
    config(['services.stripe.webhook_secret' => null]);

    deliverStripeEvent($booking)->assertServiceUnavailable();

    $this->assertDatabaseHas('booking_requests', ['id' => $booking->id, 'status' => 'pending']);
});

test('a delayed failure uses the verified bank reason without displaying Stripe details', function (bool $matching) {
    $booking = pendingStripeBooking();
    config(['services.stripe.secret' => 'sk_test_example']);
    $this->mock(SessionService::class)->shouldReceive('retrieve')->once()
        ->with('cs_test_booking', ['expand' => ['payment_intent']])
        ->andReturn(Session::constructFrom([
            'id' => $booking->checkout_id, 'client_reference_id' => $matching ? $booking->reference : fake()->uuid(),
            'mode' => 'payment', 'status' => 'complete', 'payment_status' => 'unpaid',
            'livemode' => false, 'currency' => 'aud', 'amount_total' => 2000,
            'payment_intent' => [
                'object' => 'payment_intent', 'status' => 'requires_payment_method',
                'last_payment_error' => ['code' => 'payment_method_provider_timeout', 'decline_code' => 'generic_decline'],
            ],
        ]));
    deliverStripeEvent($booking, [
        'type' => 'checkout.session.async_payment_failed',
        'data' => ['object' => ['payment_status' => 'unpaid', 'payment_intent' => 'pi_test']],
    ])->assertNoContent();

    $this->withSession(['booking.result.'.$booking->reference => true])
        ->get(route('booking', ['reference' => $booking->reference]))
        ->assertSeeText($matching ? 'The payment approval timed out' : 'Your payment didn’t go through')
        ->assertDontSee('payment_method_provider_timeout');
})->with([true, false]);

test('irrelevant or mismatched events leave the deposit pending', function (array $overrides) {
    $booking = pendingStripeBooking();

    deliverStripeEvent($booking, $overrides)->assertNoContent();

    $this->assertDatabaseHas('booking_requests', ['id' => $booking->id, 'status' => 'pending']);
})->with([
    'live event' => [['livemode' => true]],
    'unrelated event' => [['type' => 'customer.created']],
    'inconsistent checkout status' => [['type' => 'checkout.session.expired']],
    'live session' => [['data' => ['object' => ['livemode' => true]]]],
    'different checkout' => [['data' => ['object' => ['id' => 'cs_test_other']]]],
    'another booking' => [['data' => ['object' => ['client_reference_id' => '11111111-2222-4333-8444-555555555555']]]],
    'wrong amount' => [['data' => ['object' => ['amount_total' => 1999]]]],
    'wrong currency' => [['data' => ['object' => ['currency' => 'usd']]]],
    'unpaid' => [['data' => ['object' => ['payment_status' => 'unpaid']]]],
]);
