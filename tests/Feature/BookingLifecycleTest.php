<?php

use App\Actions\BookingDeposit;
use App\Actions\BookingHolds;
use App\Actions\MaintainBookings;
use App\Livewire\Contact;
use App\Livewire\Dashboard;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\Enquiry;
use App\Models\User;
use App\Notifications\VisitReminder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Stripe\Checkout\Session;
use Stripe\Service\Checkout\SessionService;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-20 00:00:00 UTC');
    Notification::fake();
    Http::preventStrayRequests();
    config(['services.turnstile.site_key' => 'example', 'services.turnstile.secret_key' => 'example']);
    Http::fake(['challenges.cloudflare.com/*' => Http::response([
        'success' => true, 'action' => 'contact', 'hostname' => parse_url(config('app.url'), PHP_URL_HOST),
    ])]);
    $this->customer = User::factory()->create(['first_name' => 'Alex', 'last_name' => 'Taylor']);
    $this->actingAs($this->customer);
    $this->visit = BookingRequest::factory()->create([
        'user_id' => $this->customer->id, 'status' => 'paid', 'starts_at' => now()->addDays(3),
        'minutes' => 90, 'labour' => 85, 'travel_fee' => 0,
    ]);
});

test('a confirmed visit gets one reminder 24 hours before the appointment in Melbourne time', function () {
    $this->travel(47)->hours();
    $this->travel(59)->minutes();
    app(MaintainBookings::class)();
    Notification::assertNothingSent();

    $this->travel(1)->minute();
    app(MaintainBookings::class)();
    app(MaintainBookings::class)();

    Notification::assertSentOnDemandOnce(VisitReminder::class);
    Notification::assertSentOnDemand(VisitReminder::class, function (VisitReminder $reminder, array $channels, object $recipient): bool {
        $mail = $reminder->toMail($recipient);
        expect($mail->actionUrl)->toBe(route('dashboard'));
        expect((string) $mail->render())->toContain($this->visit->customerReference(), '23 December 2026', '11:00 am',
            'Melbourne time', $this->visit->job['address'], route('contact'));

        return $channels === ['mail'] && $recipient->routes['mail'] === $this->visit->details['email']
            && $reminder->shouldSend($recipient, 'mail');
    });
});

test('a Stripe confirmation schedules a private reminder for a guest', function () {
    $visit = $this->visit;
    $visit->update(['user_id' => null, 'status' => 'pending', 'payment_method' => 'stripe', 'checkout_id' => 'cs_test_reminder', 'payment_due_at' => now()->addMinutes(30)]);
    app(BookingDeposit::class)->applyCheckout(Session::constructFrom([
        'id' => $visit->checkout_id, 'mode' => 'payment', 'client_reference_id' => $visit->reference,
        'currency' => 'aud', 'amount_total' => 2000, 'livemode' => false, 'payment_status' => 'paid', 'status' => 'complete',
    ]));
    $this->travel(2)->days();
    app(MaintainBookings::class)();

    Notification::assertSentOnDemand(VisitReminder::class, fn (VisitReminder $mail, array $channels, object $recipient): bool => $mail->toMail($recipient)->actionUrl === $visit->accessUrl());
});

test('an appointment reminder is skipped for an ineligible visit', function (string $reason) {
    $visit = $this->visit;
    match ($reason) {
        'cancellation' => $visit->confirmCancellation('business', 'Unavailable'),
        'waiting for a new time' => $visit->requestChange('reschedule'),
        'unpaid' => $visit->update(['status' => 'pending']),
        'no email' => $visit->update(['details' => [...$visit->details, 'email' => '']]),
        'short notice' => $visit->update(['starts_at' => now()->addHours(12)]),
        'exactly 24 hours' => $visit->update(['starts_at' => now()->addHours(24)]),
        'past visit' => $this->travel(4)->days(),
    };

    app(MaintainBookings::class)();
    $this->travel(2)->days();
    app(MaintainBookings::class)();

    Notification::assertNothingSent();
})->with(['cancellation', 'waiting for a new time', 'unpaid', 'no email', 'short notice', 'exactly 24 hours', 'past visit']);

test('a reminder already queued is withheld after a change of recipient, time or status', function () {
    $this->travel(2)->days();
    app(MaintainBookings::class)();

    Notification::assertSentOnDemand(VisitReminder::class, function (VisitReminder $reminder, array $channels, object $recipient): bool {
        $visit = $reminder->booking;
        $details = $visit->details;
        $visit->details = [...$details, 'email' => 'corrected@example.test'];
        expect($reminder->shouldSend($recipient, 'mail'))->toBeFalse();
        $visit->details = $details;
        $visit->starts_at = $visit->starts_at->addDay();
        expect($reminder->shouldSend($recipient, 'mail'))->toBeFalse();
        $visit->starts_at = $visit->starts_at->subDay();
        $visit->stage = BookingStage::Cancelled;

        return ! $reminder->shouldSend($recipient, 'mail');
    });
});

test('a past appointment stays active until the work and final payment are recorded', function () {
    $this->travel(4)->days();
    $this->get(route('dashboard'))->assertSeeTextInOrder(['Active bookings', 'Confirmed'])
        ->assertDontSeeText('Upcoming visits')->assertDontSeeText('Book again');

    $this->visit->update(['stage' => BookingStage::AwaitingFinalPayment]);
    $this->get(route('dashboard'))->assertSeeText('Awaiting final payment')->assertDontSeeText('Booking history');
    expect(fn () => $this->visit->update(['stage' => BookingStage::Completed]))->toThrow(LogicException::class);
    $this->visit->refresh()->update(['stage' => BookingStage::Completed, 'final_paid_at' => now()]);
    $this->get(route('dashboard'))->assertSeeTextInOrder(['Booking history', 'Completed', 'Book again']);
});

test('a verified change request survives a reload and only releases the appointment for rescheduling', function (string $change, string $subject, BookingStage $stage) {
    $visit = $this->visit;
    $form = Livewire::withQueryParams(['booking' => $visit->reference, 'change' => $change])->test(Contact::class)
        ->assertSet('subject', $subject)->assertSet('relatedReference', $visit->customerReference())
        ->set('message', 'Please help with this visit.');
    $draft = Livewire::withQueryParams(['draft' => $form->get('reference')])->test(Contact::class)
        ->assertSet('change', $change)->assertSet('bookingReference', $visit->reference);
    $draft->call('submit', '')->assertHasErrors('verification');
    expect($visit->fresh()->stage)->toBe(BookingStage::Confirmed);

    $draft->call('submit', 'test-token')->assertHasNoErrors();
    $changed = $visit->fresh();
    expect($changed->activity)->toHaveCount(1)
        ->and($changed->activity[0]['actor'])->toBe('customer')
        ->and($changed->activity[0]['event'])->toBe($stage->label());
    expect($changed->stage)->toBe($stage)
        ->and($changed->change_requested_at->equalTo(now()))->toBeTrue()
        ->and(($changed->released_start_at ?? $changed->starts_at)->equalTo($visit->starts_at))->toBeTrue()
        ->and($changed->starts_at === null)->toBe($change === 'reschedule')
        ->and($changed->status)->toBe('paid')
        ->and($changed->refund_amount)->toBeNull()
        ->and(Enquiry::sole()->subject)->toBe($subject)
        ->and(Enquiry::sole()->related_reference)->toBe($visit->customerReference());
    $this->get(route('dashboard'))->assertSeeTextInOrder(['Active bookings', $stage->label()])
        ->assertDontSeeText('Upcoming visits')->assertDontSee(route('contact', ['booking' => $visit->reference, 'change' => 'cancel']));
    $this->get(route('booking', ['reference' => $visit->reference]))->assertSeeText($stage->label())->assertDontSeeText('Booking confirmed');
})->with([
    ['cancel', 'Request a cancellation', BookingStage::CancellationRequested],
    ['reschedule', 'Request a reschedule', BookingStage::RescheduleRequested],
]);

test('a customer can request cancellation while we are on the way without releasing the visit', function () {
    $visit = $this->visit;
    $visit->update(['stage' => BookingStage::OnTheWay, 'starts_at' => now()->addMinutes(20)]);
    $query = ['booking' => $visit->reference, 'change' => 'cancel'];
    $this->get(route('dashboard'))->assertSee(route('contact', $query))->assertDontSeeText('Request a reschedule');

    Livewire::withQueryParams($query)->test(Contact::class)
        ->set('message', 'Please cancel today.')->call('submit', 'test-token')->assertHasNoErrors();
    expect($visit->refresh()->stage)->toBe(BookingStage::CancellationRequested)
        ->and($visit->change_requested_at->equalTo(now()))->toBeTrue()
        ->and($visit->refund_amount)->toBeNull()
        ->and(Enquiry::sole()->pending_change_id)->toBe($visit->id);
    $visit->declineChange();
    expect($visit->stage)->toBe(BookingStage::OnTheWay);
});

test('a guest can request cancellation from their private link during travel', function () {
    auth()->logout();
    $visit = $this->visit;
    $visit->update(['user_id' => null, 'stage' => BookingStage::OnTheWay, 'starts_at' => now()->addMinutes(20)]);
    $query = ['booking' => $visit->reference, 'change' => 'cancel'];
    $this->get($visit->accessUrl())->assertRedirect(route('bookings.show', $visit->reference));
    $this->get(route('bookings.show', $visit->reference))->assertSee(route('contact', $query));
    $this->get(route('contact', $query))->assertOk()->assertSeeText('Request a cancellation');
});

test('a cancellation form opened during travel cannot be submitted once the visit is due or work starts', function (bool $started) {
    $visit = $this->visit;
    $visit->update(['stage' => BookingStage::OnTheWay, 'starts_at' => now()->addMinutes(10)]);
    $query = ['booking' => $visit->reference, 'change' => 'cancel'];
    $form = Livewire::withQueryParams($query)->test(Contact::class)->set('message', 'Please cancel.');
    if ($started) {
        $visit->update(['stage' => BookingStage::WorkInProgress]);
    } else {
        $this->travel(10)->minutes();
    }

    $form->call('submit', 'test-token')->assertHasErrors('submission');
    $this->get(route('contact', $query))->assertNotFound();
    $this->get(route('dashboard'))->assertDontSeeText('Request a cancellation');
    expect($visit->refresh()->change_requested_at)->toBeNull();
    $this->assertDatabaseCount('enquiries', 0);
})->with(['early start' => true, 'scheduled start' => false]);

test('a normal enquiry cannot change a booking even if the subject and reference match', function () {
    Livewire::test(Contact::class)->set('relatedReference', $this->visit->customerReference())
        ->set('subject', 'Request a cancellation')->set('message', 'What is your policy?')
        ->call('submit', 'test-token')->assertHasNoErrors();
    expect($this->visit->fresh()->stage)->toBe(BookingStage::Confirmed);
});

test('a stale or altered form cannot change the booking or create an enquiry', function () {
    $query = ['booking' => $this->visit->reference, 'change' => 'reschedule'];
    $form = Livewire::withQueryParams($query)->test(Contact::class)->set('message', 'Any Friday please.');
    $form->set('relatedReference', 'WBI-99999')->call('submit', 'test-token')->assertHasErrors('submission');
    $this->travel(48)->hours();
    $form->set('relatedReference', $this->visit->customerReference())->call('submit', 'test-token')->assertHasErrors('submission');
    $this->get(route('dashboard'))->assertDontSeeText('Request a reschedule')->assertSeeText('Request a cancellation');
    $this->get(route('contact', $query))->assertNotFound();
    expect($this->visit->fresh()->stage)->toBe(BookingStage::Confirmed);
    $this->assertDatabaseCount('enquiries', 0);
});

test('two requests cannot replace each other or reset the original notice time', function () {
    $form = Livewire::withQueryParams(['booking' => $this->visit->reference, 'change' => 'reschedule'])->test(Contact::class);
    $this->visit->requestChange('cancel');
    $this->travel(1)->hour();
    $form->set('message', 'Friday please.')->call('submit', 'test-token')->assertHasErrors('submission');
    expect($this->visit->refresh()->stage)->toBe(BookingStage::CancellationRequested)
        ->and($this->visit->change_requested_at->equalTo(now()->subHour()))->toBeTrue();
    $this->assertDatabaseCount('enquiries', 0);
});

test('refunds use the original request time and remain separate from cancellation', function (int $seconds, string $by, int $refund) {
    $this->visit->update(['starts_at' => now()->addSeconds($seconds)]);
    if ($by === 'customer') {
        $this->visit->requestChange('cancel');
        $this->travel(2)->days();
    }
    $this->visit->confirmCancellation($by, 'Private reason');
    expect($this->visit->refresh()->refund_amount)->toBe($refund)
        ->and($this->visit->refund_status)->toBe($refund ? 'pending' : null)
        ->and($this->visit->cancelled_by)->toBe($by)
        ->and($this->visit->status)->toBe('paid');
    $this->get(route('dashboard'))->assertSeeTextInOrder(['Booking history', 'Cancelled', $this->visit->refundMessage()])
        ->assertDontSee('Private reason')->assertDontSeeText('Upcoming visits');
    Notification::assertNothingSent();
})->with([
    [86401, 'customer', 20], [86400, 'customer', 10], [14400, 'customer', 10],
    [14399, 'customer', 0], [600, 'business', 20],
]);

test('a reschedule frees the old time and keeps the deposit while checking a replacement', function () {
    $visit = $this->visit;
    $original = CarbonImmutable::instance($visit->starts_at)->setTimezone('Australia/Melbourne');
    $new = $original->addDay();
    $holds = app(BookingHolds::class);
    $visit->requestChange('reschedule');
    $other = BookingRequest::factory()->create(['status' => 'paid', 'starts_at' => $new->utc(), 'minutes' => 60]);
    expect($holds->confirmReschedule($visit, $new))->toBeFalse()
        ->and($holds->available(['original' => $original], 60, 'Geelong', false))->not->toBeEmpty();
    $other->confirmCancellation('business', 'Unavailable');
    expect($holds->confirmReschedule($visit, $new))->toBeTrue()
        ->and($holds->available(['original' => $original], 60, 'Geelong', false))->not->toBeEmpty()
        ->and($visit->fresh()->starts_at->equalTo($new))->toBeTrue()
        ->and($visit->fresh()->reference)->toBe($visit->reference)
        ->and($visit->fresh()->status)->toBe('paid')
        ->and($visit->fresh()->stage)->toBe(BookingStage::Confirmed);

    $this->travel(2)->days();
    app(MaintainBookings::class)();
    Notification::assertNothingSent();
    $this->travel(1)->day();
    app(MaintainBookings::class)();
    Notification::assertSentOnDemandOnce(VisitReminder::class);
});

test('approval alone makes no reservation and customer confirmation starts one deposit window', function () {
    $visit = $this->visit;
    $visit->update(['status' => 'requested', 'stage' => BookingStage::AwaitingCustomerResponse, 'approved_at' => now()]);
    $time = $visit->starts_at->setTimezone('Australia/Melbourne');
    $holds = app(BookingHolds::class);
    expect($holds->available(['visit' => $time], 90, 'Geelong', false))->not->toBeEmpty();
    config(['services.stripe.secret' => 'sk_test_example', 'services.stripe.key' => 'pk_test_example']);
    $this->mock(SessionService::class)->shouldReceive('create')->once()->andReturn(Session::constructFrom([
        'id' => 'cs_test_approved', 'client_secret' => 'example', 'livemode' => false,
    ]));
    $dashboard = Livewire::test(Dashboard::class)->assertSeeText('Confirm booking');
    $dashboard->call('confirmBooking', $visit->reference, $visit->offerVersion())->assertHasNoErrors()
        ->assertRedirect(route('booking', ['reference' => $visit->reference]));
    expect($visit->refresh()->stage)->toBe(BookingStage::AwaitingDeposit)
        ->and($visit->payment_due_at->equalTo(now()->addMinutes(30)))->toBeTrue()
        ->and($holds->available(['visit' => $time], 90, 'Geelong', false))->toBeEmpty();
    $this->travel(10)->minutes();
    Livewire::test(Dashboard::class)->call('confirmBooking', $visit->reference, $visit->offerVersion())
        ->assertHasErrors('confirmation.'.$visit->id);
    expect($visit->refresh()->payment_due_at->equalTo(now()->addMinutes(20)))->toBeTrue();
});

test('another customer, changed terms and a taken time cannot start a deposit', function () {
    $visit = $this->visit;
    $visit->update(['status' => 'requested', 'stage' => BookingStage::AwaitingCustomerResponse, 'approved_at' => now()]);
    $version = $visit->offerVersion();
    $visit->update(['labour' => 110]);
    $this->mock(SessionService::class)->shouldNotReceive('create');
    Livewire::test(Dashboard::class)->call('confirmBooking', $visit->reference, $version)->assertHasErrors('confirmation.'.$visit->id);
    BookingRequest::factory()->create(['status' => 'paid', 'starts_at' => $visit->starts_at, 'minutes' => 60]);
    Livewire::test(Dashboard::class)->call('confirmBooking', $visit->reference, $visit->offerVersion())->assertHasErrors('confirmation.'.$visit->id);
    Livewire::actingAs(User::factory()->create())->test(Dashboard::class)
        ->call('confirmBooking', $visit->reference, $visit->offerVersion())->assertStatus(404);
    expect($visit->refresh()->payment_due_at)->toBeNull()->and($visit->stage)->toBe(BookingStage::AwaitingCustomerResponse);
});

test('a cancellation form for an earlier visit time cannot cancel its replacement', function () {
    $form = Livewire::withQueryParams(['booking' => $this->visit->reference, 'change' => 'cancel'])->test(Contact::class)
        ->assertSeeText('23 December 2026 at 11:00 am');
    $this->visit->requestChange('reschedule');
    expect(app(BookingHolds::class)->confirmReschedule($this->visit, $this->visit->released_start_at->addDay()))->toBeTrue();
    $form->set('message', 'Please cancel.')->call('submit', 'test-token')->assertHasErrors('submission');
    expect($this->visit->refresh()->stage)->toBe(BookingStage::Confirmed);
    $this->assertDatabaseCount('enquiries', 0);
});

test('an open checkout can retry after processing without resetting the payment window', function () {
    $visit = $this->visit;
    $deadline = now()->addMinutes(30);
    $visit->update(['status' => 'pending', 'payment_method' => 'stripe', 'checkout_id' => 'cs_test_retry', 'payment_due_at' => $deadline]);
    $checkout = [
        'id' => $visit->checkout_id, 'mode' => 'payment', 'client_reference_id' => $visit->reference,
        'currency' => 'aud', 'amount_total' => 2000, 'livemode' => false, 'payment_status' => 'unpaid', 'status' => 'open',
    ];
    $deposits = app(BookingDeposit::class);
    $deposits->applyCheckout(Session::constructFrom($checkout + ['payment_intent' => ['object' => 'payment_intent', 'status' => 'processing']]));
    $this->get(route('dashboard'))->assertSeeText('Payment processing')->assertDontSeeText('Pay deposit');
    $this->travel(10)->minutes();
    $deposits->applyCheckout(Session::constructFrom($checkout + ['payment_intent' => ['object' => 'payment_intent', 'status' => 'requires_payment_method']]));
    $this->get(route('dashboard'))->assertSeeText('Awaiting deposit')->assertSeeText('Pay deposit');
    expect($visit->refresh()->payment_due_at->equalTo($deadline))->toBeTrue();
});

test('a return visit after paused work needs uninterrupted preparation outside blocked time', function () {
    config(['services.google.routes_key' => null]);
    $visit = $this->visit;
    $visit->update(['stage' => BookingStage::OnHold]);
    DB::table('calendar_blocks')->insert([
        'first_date' => '2026-12-20', 'weekly' => false, 'start_minute' => 670, 'end_minute' => 690,
    ]);
    $holds = app(BookingHolds::class);
    $start = CarbonImmutable::now()->addHours(2);

    expect($holds->confirmReschedule($visit, $start->subMinute()))->toBeFalse()
        ->and($visit->refresh()->stage)->toBe(BookingStage::OnHold)
        ->and($holds->confirmReschedule($visit, $start))->toBeTrue()
        ->and($visit->refresh()->rescheduled_at->equalTo(now()))->toBeTrue()
        ->and($visit->status)->toBe('paid');
});

test('the deposit and reference carry over when paused work needs another visit', function () {
    $visit = $this->visit;
    $visit->update(['stage' => BookingStage::OnHold]);
    $this->get(route('dashboard'))->assertSeeTextInOrder(['Active bookings', 'On hold']);
    expect(app(BookingHolds::class)->confirmReschedule($visit, $visit->starts_at->addDay()))->toBeTrue()
        ->and($visit->fresh()->reference)->toBe($visit->reference)
        ->and($visit->fresh()->status)->toBe('paid')
        ->and($visit->fresh()->stage)->toBe(BookingStage::Confirmed);
});
