<?php

use App\Actions\BookingHolds;
use App\Actions\VerifyTurnstile;
use App\Livewire\AdministrationBookingDetails;
use App\Livewire\Booking;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\User;
use App\Notifications\BookingUpdate;
use Carbon\CarbonImmutable;
use Database\Seeders\AdministrationSeeder;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Service\Checkout\SessionService;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::yesterday('Australia/Melbourne')->setTime(8, 0));
    Http::preventStrayRequests();
    config([
        'services.google.places_key' => null,
        'services.google.routes_key' => null,
        'services.stripe.key' => 'pk_test_example',
        'services.stripe.secret' => null,
        'app.owner.email' => 'owner@example.com',
        'app.owner.mobile' => null,
    ]);
});

function reviewVisit(?int $metres = 15000, ?string $time = '13:00', bool $photo = false): Testable
{
    test()->partialMock(VerifyTurnstile::class)->shouldReceive('__invoke')->andReturnNull();

    if ($metres !== null) {
        config(['services.google.routes_key' => 'test', 'services.google.booking_base' => 'Private origin']);
        Http::fake(['https://routes.googleapis.com/directions/v2:computeRoutes' => Http::response([
            'geocodingResults' => [
                'origin' => ['type' => ['street_address']],
                'destination' => ['type' => ['premise']],
            ],
            'routes' => [['distanceMeters' => $metres]],
        ])]);
    }

    $visit = Livewire::test(Booking::class)
        ->set('services', ['flatpack', 'setup'])
        ->set('description', 'Table and computer')
        ->set('manualAddress', true)
        ->set('address', '1 Example Street')
        ->set('suburb', 'Geelong')
        ->set('postcode', '3220')
        ->set('accessNotes', '<b>Side gate</b>')
        ->set('productLinks.0', 'https://example.com/table');

    if ($photo) {
        $visit->set('photos', [UploadedFile::fake()->image('table.jpg')]);
    }

    $visit->call('continueToDateAndTime')
        ->call('adjustDuration', 30)
        ->call('adjustDuration', 30)
        ->set('needsHelp', $time === null)
        ->set('startTime', $time)
        ->call('continueToDetails')
        ->set('details.firstName', 'Alex')
        ->set('details.lastName', 'Taylor')
        ->set('details.email', 'alex@example.com')
        ->set('details.mobile', '0491 570 006');

    return $visit->call('continueToReview')->assertHasNoErrors();
}

test('repeat missed visits require manual approval before Stripe by account or both contact details', function (bool $account) {
    Notification::fake();
    $this->mock(SessionService::class)->shouldNotReceive('create');
    $user = $account ? User::factory()->create() : null;
    if ($user) {
        $this->actingAs($user);
    }

    foreach ([1, 11] as $months) {
        BookingRequest::factory()->create([
            'stage' => BookingStage::NoShow, 'status' => 'paid', 'user_id' => $user?->id,
            'starts_at' => now()->subMonthsNoOverflow($months),
            'details' => $user ? ['email' => 'other@example.com', 'mobile' => '0491 570 007']
                : ['email' => 'Alex@Example.com', 'mobile' => '+61491570006'],
        ]);
    }

    reviewVisit()->assertSeeText('Submit request')->assertDontSeeText('Continue to payment')
        ->assertDontSeeText('missed appointments')->call('submitBooking')->assertHasNoErrors()
        ->assertSeeText('No deposit is due now.')->assertDontSeeText('missed appointments');

    $booking = BookingRequest::needsAttention('approvals')->sole();
    expect($booking->status)->toBe('requested')->and($booking->payment_due_at)->toBeNull()
        ->and($booking->checkout_id)->toBeNull()->and($booking->job['reviewReasons'][0])->toContain('missed appointments')
        ->and(app(BookingHolds::class)->owns($booking->reference, $booking->starts_at, $booking->minutes))->toBeFalse();
    Notification::assertSentOnDemandTimes(BookingUpdate::class, 2);
})->with(['account' => true, 'guest' => false]);

test('one match, old no shows and partial matches still allow payment', function () {
    $this->fakeStripeCheckout();
    foreach ([
        [1, 'alex@example.com', '+61491570006'],
        [2, 'different@example.com', '+61491570006'],
        [3, 'alex@example.com', '+61491570007'],
        [13, 'alex@example.com', '+61491570006'],
    ] as [$months, $email, $mobile]) {
        BookingRequest::factory()->create([
            'stage' => BookingStage::NoShow, 'status' => 'paid',
            'starts_at' => now()->subMonthsNoOverflow($months), 'details' => compact('email', 'mobile'),
        ]);
    }
    reviewVisit()->assertSeeText('Continue to payment')->call('submitBooking')->assertHasNoErrors();
    expect(BookingRequest::where('status', 'pending')->sole()->checkout_id)->not->toBeNull();
});

test('local travel scenarios reach the correct review screen without Google', function (string $scenario, string $time, ?int $fee, string $action) {
    $this->partialMock(VerifyTurnstile::class)->shouldReceive('__invoke')->andReturnNull();
    app()->detectEnvironment(fn (): string => 'local');
    config([
        'services.google.places_key' => 'test',
        'services.google.routes_key' => 'test',
        'services.google.booking_base' => 'Private origin',
    ]);

    Livewire::test(Booking::class)
        ->assertSeeText('Travel test (local only)')
        ->assertSet('travelScenario', 'automatic')
        ->set('travelScenario', $scenario)
        ->set('services', ['flatpack'])
        ->set('description', 'A table')
        ->set('address', '1 Example Street, Geelong')
        ->call('continueToDateAndTime')
        ->assertSet('travelFee', $fee)
        ->set('startTime', $time)
        ->call('continueToDetails')
        ->set('details.firstName', 'Alex')
        ->set('details.lastName', 'Taylor')
        ->set('details.email', 'alex@example.com')
        ->set('details.mobile', '0491 570 006')
        ->call('continueToReview')
        ->assertHasNoErrors()
        ->assertSet('step', 4)
        ->assertSeeText($action)
        ->call('editBooking', 1)
        ->assertSet('travelScenario', $scenario);

    Http::assertNothingSent();
})->with([
    'free travel' => ['free', '13:00', 0, 'Continue to payment'],
    'paid travel' => ['paid', '13:00', 15, 'Continue to payment'],
    'outside the service area' => ['review', '13:00', null, 'Submit request'],
    'short notice still requires review' => ['free', '10:00', 0, 'Submit request'],
]);

test('travel simulations are hidden and cannot be selected outside local development', function () {
    Livewire::test(Booking::class)
        ->assertDontSeeText('Travel test (local only)')
        ->set('travelScenario', 'free')
        ->assertForbidden();
});

test('the review includes the job, contact details, travel and balance after the deposit', function (int $metres, string $travel, string $total, string $balance) {
    reviewVisit($metres)
        ->assertSeeTextInOrder(['Flatpack assembly and Product setup', 'Table and computer', 'Product link 1', '1 Example Street, Geelong VIC 3220'])
        ->assertSee('&lt;b&gt;Side gate&lt;/b&gt;', false)
        ->assertDontSee('<b>Side gate</b>', false)
        ->assertSeeTextInOrder(['1:00 pm to 3:00 pm', 'Alex Taylor', 'alex@example.com', '0491 570 006'])
        ->assertDontSeeText('Verified')
        ->assertSeeTextInOrder(['2 hours', '$110', 'Travel', $travel, 'Estimated total', $total, 'Deposit due today', '$20', 'Estimated balance', $balance])
        ->assertSee(route('pricing').'#deposits')
        ->assertSeeText('Continue to payment')
        ->assertDontSeeText('Submit request')
        ->assertSeeText('To pay with PayID, choose PayTo')->assertDontSeeText('PayID transfer')
        ->assertDontSee('wire:model.live="paymentMethod"', false)
        ->call('submitBooking')->assertDispatched('modal-show', name: 'booking-preview');

    $this->assertDatabaseCount('booking_requests', 0);
})->with([
    'free travel' => [10000, 'Free', '$110', '$90'],
    'paid travel' => [15000, '$15', '$125', '$105'],
]);

test('manual review submits one request without a deposit or an appointment hold', function (?int $metres, ?string $time, string $message) {
    $visit = reviewVisit($metres, $time)
        ->assertSeeText($message)
        ->assertSet('holdId', null)
        ->assertDontSeeText('Release your reserved time?')
        ->assertDontSeeText('Pay your deposit')
        ->assertSeeText('Submit request');

    $visit->call('submitBooking')->assertSeeText('Request received')->assertDontSeeText('Deposit paid')->call('submitBooking');

    $request = BookingRequest::sole();
    $this->get(route('booking', ['reference' => $request->reference]))
        ->assertSeeText('Request received')->assertSeeText('Table and computer')
        ->assertSeeText($time ? '2 hours' : 'We’ll agree on a time and duration with you.');

    $this->assertDatabaseCount('booking_requests', 1);
    $this->assertDatabaseHas('booking_requests', [
        'status' => 'requested',
        'payment_method' => null,
        'payment_due_at' => null,
        'minutes' => $time ? 120 : null,
    ]);
})->with([
    'unverified' => [null, '13:00', 'We’ll check your address'],
    'out of range' => [20001, '13:00', 'outside our standard travel area'],
    'short notice' => [10000, '10:30', 'less than 4 hours'],
    'needs help' => [10000, null, 'We’ll agree on a time'],
]);

test('manual approval reasons are saved and shown only in the owner email', function (?int $metres, ?string $time, array $reasons) {
    reviewVisit($metres, $time)->call('submitBooking')->assertSeeText('Request received');

    expect(BookingRequest::sole()->job['reviewReasons'])->toBe($reasons);
    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    $customer = $messages->first()->getOriginalMessage();
    $owner = $messages->last()->getOriginalMessage();
    expect($owner->getTo()[0]->getAddress())->toBe('owner@example.com');
    expect($owner->getTextBody())->toContain('Why this booking needs approval', ...$reasons);
    expect($owner->getHtmlBody())->toContain('Why this booking needs approval', ...$reasons);
    expect($customer->getTextBody().$customer->getHtmlBody())->not->toContain('Why this booking needs approval', ...$reasons);
})->with([
    'outside the area at exactly four hours notice' => [20001, '12:00', [
        'The address is outside our standard service area.',
    ]],
    'unverified distance and short notice' => [null, '10:30', [
        'We couldn’t verify the travel distance.',
        'The customer requested a visit with less than 4 hours notice.',
    ]],
    'outside the area and needs help with duration' => [25000, null, [
        'The address is outside our standard service area.',
        'The customer is unsure how long the job will take or needs more than 4 hours.',
    ]],
]);

test('an urgent time that becomes too soon during review sends the customer back with their details intact', function () {
    Notification::fake();
    $form = reviewVisit(time: '10:30');
    $this->travel(30)->minutes();

    $form->call('submitBooking')->assertSet('step', 2)->assertSet('startTime', null)
        ->assertSet('details.firstName', 'Alex')->assertSet('description', 'Table and computer')
        ->assertSeeText('We’ve kept your details.')->assertDontSee('value="10:30"', false);
    $this->assertDatabaseCount('booking_requests', 0);
    Notification::assertNothingSent();
});

test('a submitted request preserves uploaded photos privately with the job', function () {
    config(['filesystems.default' => 'job-photos', 'filesystems.disks.job-photos.driver' => 's3']);
    $disk = Storage::fake('job-photos');
    $local = Storage::fake('local');
    expect(config('livewire.temporary_file_upload.disk'))->toBe('local');
    reviewVisit(null, photo: true)->assertSeeText('1 photo attached')->call('submitBooking');

    $booking = BookingRequest::sole();
    expect($booking->job['description'])->toBe('Table and computer');
    expect($booking->details['mobile'])->toBe('+61491570006');
    $disk->assertExists($booking->job['photos'][0]);
    $local->assertMissing($booking->job['photos'][0]);
});

test('a busy booking submission keeps the review available and can be retried', function () {
    $visit = reviewVisit(null, null);
    Cache::lock('booking:submit:'.$visit->get('reference'), 60)->get(function () use ($visit): void {
        $visit->call('submitBooking')->assertSet('step', 4)
            ->assertHasErrors('submission')
            ->assertSeeText('Your request is still being sent. Please wait a moment and try again.');
        $this->assertDatabaseCount('booking_requests', 0);
        expect(Mail::mailer('array')->getSymfonyTransport()->messages())->toBeEmpty();
    });

    $visit->call('submitBooking')->assertHasNoErrors()->assertSeeText('Request received');
    $this->assertDatabaseCount('booking_requests', 1);
});

test('retrying from an open review tab returns the original deposit request after the hold was used', function () {
    $this->fakeStripeCheckout();
    $visit = reviewVisit();
    $retry = Livewire::withQueryParams(['draft' => $visit->get('reference')])->test(Booking::class)
        ->assertSet('step', 4);

    $visit->call('submitBooking')->assertSeeText('Pay your deposit');
    $booking = BookingRequest::sole();
    $this->travel(2)->minutes();
    $retry->call('submitBooking')->assertHasNoErrors()
        ->assertSeeText('Pay your deposit')->assertSeeText($booking->customerReference())
        ->assertDontSeeText('Your time is no longer held.');

    expect(BookingRequest::sole()->payment_due_at->equalTo($booking->payment_due_at))->toBeTrue();
    $this->get(route('booking', ['reference' => $booking->reference]))->assertOk()
        ->assertSeeText($booking->customerReference());
});

function interruptBookingAlertsOnce(): void
{
    config(['queue.default' => 'database', 'app.owner.mobile' => '0491 570 007']);
    $attempts = 0;
    Event::listen(JobQueueing::class, function () use (&$attempts): void {
        if (++$attempts === 2) {
            throw new RuntimeException('Temporary queue failure');
        }
    });
}

test('a booking request keeps the draft and photos when an alert cannot be queued', function () {
    $disk = Storage::fake('local');
    $visit = reviewVisit(null, null, photo: true);
    $reference = $visit->get('reference');
    Exceptions::fake();
    interruptBookingAlertsOnce();

    $visit->call('submitBooking', 'token')->assertHasErrors('submission')
        ->assertSeeText('We couldn’t send your booking request. Your details are still here. Please try again.')
        ->assertSet('submitted', null)->assertSet('step', 4);
    Exceptions::assertReported(RuntimeException::class);
    $this->assertDatabaseCount('booking_requests', 0);
    $this->assertDatabaseCount('jobs', 0);
    expect($disk->allFiles('bookings'))->toBeEmpty();

    Livewire::withQueryParams(['draft' => $reference])->test(Booking::class)
        ->assertSet('details.email', 'alex@example.com')
        ->call('submitBooking', 'new-token')->assertHasNoErrors()->assertSeeText('Request received')
        ->call('submitBooking', 'new-token');
    $booking = BookingRequest::sole();
    expect($booking->reference)->toBe($reference);
    $disk->assertExists($booking->job['photos'][0]);
    $this->assertDatabaseCount('jobs', 3);
});

test('a failed 15 minute reminder is retried once without duplicating the email', function () {
    $this->fakeStripeCheckout();
    reviewVisit()->call('submitBooking');
    $booking = BookingRequest::sole();
    $this->travel(15)->minutes();
    Exceptions::fake();
    interruptBookingAlertsOnce();

    $this->artisan('schedule:run')->assertSuccessful();
    Exceptions::assertReported(RuntimeException::class);
    expect($booking->refresh()->alerted_at)->toBeNull();
    $this->assertDatabaseCount('jobs', 0);

    $this->travel(1)->minute();
    $this->artisan('schedule:run')->assertSuccessful();
    $this->artisan('schedule:run')->assertSuccessful();
    expect($booking->refresh()->alerted_at)->not->toBeNull();
    $this->assertDatabaseCount('jobs', 2);
});

test('a paid deposit stays protected while the confirmation alerts are retried', function () {
    config(['services.stripe.secret' => 'sk_test_example']);
    $booking = BookingRequest::factory()->create([
        'status' => 'pending', 'payment_method' => 'stripe', 'checkout_id' => 'cs_test_retry',
        'payment_due_at' => now()->addMinutes(16),
    ]);
    $session = [
        'id' => $booking->checkout_id, 'client_reference_id' => $booking->reference,
        'mode' => 'payment', 'livemode' => false, 'currency' => 'aud', 'amount_total' => 2000,
    ];
    $paid = Session::constructFrom([...$session, 'status' => 'complete', 'payment_status' => 'paid']);
    $stripe = $this->mock(SessionService::class);
    $stripe->shouldNotReceive('create');
    $stripe->shouldReceive('retrieve')->times(3)->with('cs_test_retry', ['expand' => ['payment_intent']])
        ->andReturn(Session::constructFrom([...$session, 'status' => 'open', 'payment_status' => 'unpaid']), $paid, $paid);
    $this->withSession(['booking.result.'.$booking->reference => true]);
    session()->cache()->put('booking.card.'.$booking->reference, 'cs_test_retry_secret', now()->addMinutes(16));
    $visit = Livewire::withQueryParams(['reference' => $booking->reference])->test(Booking::class)
        ->assertSeeText('Pay your deposit');
    $this->travel(1)->minute();
    Exceptions::fake();
    interruptBookingAlertsOnce();

    $visit->call('refreshDeposit')->assertSeeText('We’ve received your deposit and are confirming your visit.')
        ->assertDontSee('id="booking-card"', false)->assertDontSeeText('Pay your deposit');
    Exceptions::assertReported(RuntimeException::class);
    expect($booking->refresh()->alerted_at)->toBeNull();
    $this->assertDatabaseCount('jobs', 0);

    $visit->call('refreshDeposit')->assertSeeText('Booking confirmed')->call('refreshDeposit');
    expect(BookingRequest::sole()->status)->toBe('paid');
    $this->assertDatabaseCount('jobs', 3);
});

test('a request sends one acknowledgement and one private review email even after resubmission', function () {
    config(['mail.from.address' => 'bookings@webuildit.au']);
    reviewVisit(null, null)->call('submitBooking')->call('submitBooking')->assertSeeText('Request received');

    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($messages)->toHaveCount(2);
    $customer = $messages[0]->getOriginalMessage();
    $owner = $messages[1]->getOriginalMessage();
    expect($customer->getTo()[0]->getAddress())->toBe('alex@example.com');
    expect($customer->getFrom()[0]->getAddress())->toBe('bookings@webuildit.au');
    expect($customer->getReplyTo()[0]->getAddress())->toBe('owner@example.com');
    expect($customer->getTextBody())->toContain('We’ve received your request', 'nothing to pay now', BookingRequest::sole()->customerReference())
        ->not->toContain('Your booking is confirmed', 'Deposit paid', 'owner@example.com');
    expect($owner->getTo()[0]->getAddress())->toBe('owner@example.com');
    expect($owner->getReplyTo())->toBeEmpty();
    expect($owner->getHtmlBody())->toContain('Booking request to review', 'Table and computer', 'alex@example.com', '+61491570006');
});

test('resubmitting an old checkout cannot show a booking after its email changes', function () {
    $tab = reviewVisit(null, null);
    $booking = BookingRequest::factory()->create(['reference' => $tab->get('reference')]);
    $booking->update(['job' => [...$booking->job, 'linkRevision' => fake()->uuid(), 'description' => 'Updated private job details']]);

    $tab->call('submitBooking')->assertSet('submitted', null)->assertSeeText('Need a new link?')
        ->assertDontSeeText('Updated private job details');
    $this->assertDatabaseCount('booking_requests', 1);
});

test('editing contact details preserves the hold and editing the job or time releases it', function () {
    $visit = reviewVisit()->assertSeeText('Release your reserved time?')
        ->assertSeeText('Keep my time')->assertSeeText('Continue editing');
    $expires = $visit->get('holdUntil');
    $this->travel(2)->minutes();
    $visit->call('editBooking', 3)->assertSeeText('Release your reserved time?')
        ->set('details.firstName', 'Pat')->call('continueToReview')
        ->assertSeeText('Pat Taylor')->assertSet('holdUntil', $expires)
        ->call('editBooking', 2)->assertSet('holdUntil', null)
        ->assertDontSeeText('Release your reserved time?')
        ->call('adjustDuration', -30)->call('continueToDetails')->call('continueToReview')
        ->assertSeeText('1 hour 30 minutes')->assertSeeText('$100')
        ->call('editBooking', 1)->assertSet('holdUntil', null)
        ->assertSet('description', 'Table and computer')
        ->assertSeeText('What do you need help with?');
});

test('a delay during the hold returns the customer to available times before opening Stripe', function () {
    Storage::fake('local');
    config(['services.stripe.secret' => 'sk_test_example']);
    $this->mock(SessionService::class)->shouldNotReceive('create');
    $earlier = BookingRequest::factory()->create([
        'starts_at' => now(), 'minutes' => 240, 'status' => 'paid', 'stage' => BookingStage::WorkInProgress,
        'work_running_since' => now(), 'job' => ['address' => '2 Earlier Street, Geelong VIC'],
    ]);
    $visit = reviewVisit(photo: true);
    $hold = $visit->get('holdId');
    $this->travel(1)->minute();
    $earlier->forceFill(['stage' => BookingStage::OnHold, 'worked_seconds' => 60, 'work_running_since' => null])->save();
    $this->travel(5)->minutes();

    $visit->call('submitBooking')->assertSet('step', 2)->assertHasErrors('startTime')
        ->assertSeeText('Our schedule has changed')->assertDontSee('value="13:00"', false)
        ->assertSee('value="13:30"', false)->assertSet('startTime', null)
        ->assertSet('holdId', null)->assertSet('holdUntil', null)->assertSet('submitted', null);
    expect(Cache::get('booking:holds'))->not->toHaveKey($hold);
    $this->assertDatabaseCount('booking_requests', 1);

    $this->fakeStripeCheckout();
    $visit->set('startTime', '13:30')->call('continueToDetails')->assertSet('details.email', 'alex@example.com')
        ->call('continueToReview')->assertSeeText('1 photo attached')->assertSeeText('Table and computer')
        ->call('submitBooking')->assertHasNoErrors()->assertSeeText('Pay your deposit');
    expect(BookingRequest::where('reference', $visit->get('holdId'))->sole()->starts_at
        ->timezone('Australia/Melbourne')->format('H:i'))->toBe('13:30');
});

test('a clash arising while Stripe responds cannot become a pending booking', function () {
    config(['services.stripe.secret' => 'sk_test_example']);
    $visit = reviewVisit();
    $this->mock(SessionService::class)->shouldReceive('create')->once()->andReturnUsing(function (): Session {
        BookingRequest::factory()->create([
            'starts_at' => CarbonImmutable::now('Australia/Melbourne')->setTime(14, 0)->utc(),
            'minutes' => 60, 'status' => 'paid',
        ]);

        return Session::constructFrom([
            'id' => 'cs_test_conflict', 'client_secret' => 'cs_test_conflict_secret', 'livemode' => false,
            'expires_at' => now()->addMinutes(30)->timestamp,
        ]);
    });

    $visit->call('submitBooking')->assertSet('step', 2)->assertHasErrors('startTime')
        ->assertSeeText('Our schedule has changed')->assertDontSee('cs_test_conflict_secret')
        ->assertSet('holdId', null)->assertSet('submitted', null);
    $this->assertDatabaseMissing('booking_requests', ['checkout_id' => 'cs_test_conflict']);
});

test('the review prevents changing the payment method and submitting an expired time', function () {
    $visit = reviewVisit();
    Livewire::withQueryParams(['draft' => $visit->get('reference')])->test(Booking::class)
        ->set('paymentMethod', 'payid')->assertForbidden();
    $this->travel(15)->minutes();
    $visit->call('submitBooking')
        ->assertHasErrors('startTime')->assertSet('step', 2)->assertNotDispatched('modal-show');

    $this->assertDatabaseCount('booking_requests', 0);
});

test('production skips deposit reminders and expiry while the booking page is unavailable', function () {
    Notification::fake();
    $booking = BookingRequest::factory()->create([
        'status' => 'pending', 'payment_method' => 'payid', 'payment_due_at' => now()->addMinutes(15),
    ]);
    app()->detectEnvironment(fn (): string => 'production');
    Route::setRoutes(new RouteCollection);

    $this->artisan('schedule:run')->assertSuccessful();
    $this->travel(15)->minutes();
    $this->artisan('schedule:run')->assertSuccessful();

    expect($booking->refresh()->alerted_at)->toBeNull()
        ->and($booking->status)->toBe('pending');
    Notification::assertNothingSent();
});

test('after launch the production scheduler alerts the owner once and verifies expiry with Stripe', function () {
    Notification::fake();
    config(['services.stripe.secret' => 'sk_live_example']);
    $booking = BookingRequest::factory()->create([
        'status' => 'pending', 'payment_method' => 'stripe', 'checkout_id' => 'cs_live_booking',
        'payment_due_at' => now()->addMinutes(30),
    ]);
    $session = [
        'id' => $booking->checkout_id, 'client_reference_id' => $booking->reference,
        'mode' => 'payment', 'livemode' => true, 'currency' => 'aud', 'amount_total' => 2000,
        'payment_status' => 'unpaid',
    ];
    $this->mock(SessionService::class)->shouldReceive('retrieve')->twice()
        ->with('cs_live_booking', ['expand' => ['payment_intent']])
        ->andReturn(
            Session::constructFrom([...$session, 'status' => 'open']),
            Session::constructFrom([...$session, 'status' => 'expired']),
        );
    app()->detectEnvironment(fn (): string => 'production');

    $this->travel(14)->minutes();
    $this->artisan('schedule:run')->assertSuccessful();
    Notification::assertNothingSent();

    $this->travel(1)->minute();
    $this->artisan('schedule:run')->assertSuccessful();
    Notification::assertSentOnDemand(BookingUpdate::class, fn (BookingUpdate $alert) => $alert->forOwner && $alert->booking->is($booking));
    $this->travel(14)->minutes();
    $this->artisan('schedule:run')->assertSuccessful();
    expect($booking->refresh()->status)->toBe('pending');

    $this->travel(1)->minute();
    $this->artisan('schedule:run')->assertSuccessful();
    expect($booking->refresh()->status)->toBe('expired');
    Notification::assertSentOnDemandTimes(BookingUpdate::class, 1);
});

test('a PayID payment recorded by an administrator still confirms the booking without showing transfer instructions', function () {
    $booking = BookingRequest::factory()->pendingPayId()->create()->refresh();
    $this->get($booking->accessUrl());
    $page = Livewire::test(Booking::class, ['reference' => $booking->reference])->assertSeeText('Deposit pending')
        ->assertDontSeeText('Use your booking reference as the payment description')->assertDontSeeText('PayID transfer');
    $this->seed(AdministrationSeeder::class);
    $this->actingAs(User::factory()->create()->assignRole('administrator'));
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $booking])
        ->call('begin', 'confirmPayId')->set('depositVerified', true)->call('save')->assertHasNoErrors();
    auth()->logout();

    $page->call('refreshDeposit')->assertSeeText('Booking confirmed')->assertDontSeeText('Deposit pending');
    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($messages)->toHaveCount(2);
    expect($messages[0]->getOriginalMessage()->getTo()[0]->getAddress())->toBe($booking->details['email'])
        ->and($messages[0]->getOriginalMessage()->getSubject())->toContain('Your booking is confirmed');
});

test('a PayID deposit is pending for 30 minutes with a single check at 15 minutes', function () {
    config([
        'app.owner.email' => null,
        'mail.from.address' => 'sender@example.com',
    ]);
    $booking = BookingRequest::factory()->pendingPayId()->create();
    expect($booking->payment_due_at->equalTo(now()->addMinutes(30)))->toBeTrue();
    Log::spy();
    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    $this->travel(14)->minutes();
    $this->artisan('schedule:run')->assertSuccessful();
    expect($messages)->toBeEmpty();
    $this->travel(1)->minute();
    $this->artisan('schedule:run')->assertSuccessful();
    $this->artisan('schedule:run')->assertSuccessful();
    Log::shouldHaveReceived('warning')->once();
    $alert = $messages->sole()->getOriginalMessage();
    expect($alert->getTo()[0]->getAddress())->toBe('sender@example.com');
    expect($alert->getTextBody())->toContain('Check the outstanding deposit', 'your bank account', $booking->customerReference(), '8:30 am');
    $this->travel(15)->minutes();
    $this->artisan('schedule:run')->assertSuccessful();
    $this->assertDatabaseHas('booking_requests', ['status' => 'expired']);
});

test('the payment element uses the selected methods and only confirms the $20 deposit after Stripe verifies payment', function (?string $configuration) {
    config([
        'services.stripe.secret' => 'sk_test_example',
        'services.stripe.payment_method_configuration' => $configuration,
    ]);
    $visit = reviewVisit()->assertSeeText('Continue to payment')->assertSeeText('Apple Pay')->assertSeeText('Google Pay')
        ->assertSeeText('PayTo')->assertDontSeeText('Use PayID in your banking app');
    $reference = $visit->get('holdId');
    $draft = $visit->get('reference');
    $visit = Livewire::withQueryParams(['draft' => $draft])->test(Booking::class)
        ->assertSet('holdId', $reference)->assertSet('step', 4);
    $checkout = $this->mock(SessionService::class);
    $checkout->shouldReceive('create')->once()->withArgs(fn (array $data, array $options) => $data['line_items'][0]['price_data']['unit_amount'] === 2000
        && $data['line_items'][0]['price_data']['currency'] === 'aud'
        && ($data['ui_mode'] ?? null) === 'elements'
        && ($data['return_url'] ?? null) === route('booking', ['reference' => $reference])
        && ! array_intersect(['success_url', 'cancel_url', 'redirect_on_completion'], array_keys($data))
        && ($data['customer_email'] ?? null) === 'alex@example.com'
        && ($data['phone_number_collection']['enabled'] ?? null) === false
        && ($data['wallet_options']['link']['display'] ?? null) === 'never'
        && ($data['payment_method_configuration'] ?? null) === $configuration
        && ($data['allowed_payment_method_types'] ?? null) === ($configuration ? null : ['card', 'payto'])
        && ! array_key_exists('payment_method_types', $data)
        && $data['expires_at'] === now()->addMinutes(30)->timestamp
        && $options['idempotency_key'] === $reference
    )->andReturn(Session::constructFrom(['id' => 'cs_test_visit', 'client_secret' => 'cs_test_visit_secret_example', 'livemode' => false]));
    $checkout->shouldReceive('retrieve')->with('cs_test_visit', ['expand' => ['payment_intent']])->once()->andReturn(Session::constructFrom([
        'id' => 'cs_test_visit', 'mode' => 'payment', 'status' => 'complete',
        'payment_status' => 'paid', 'client_reference_id' => $reference, 'livemode' => false, 'currency' => 'aud', 'amount_total' => 2000,
    ]));

    $visit->call('submitBooking')->assertNoRedirect()
        ->assertSee('id="booking-card"', false)->assertSee('pk_test_example')
        ->assertSeeText('Name on bank account')->assertSee('value="Alex Taylor"', false)
        ->assertDontSee("phone: 'never'", false)
        ->assertSeeText('Payment method')->assertSeeText('Due today')
        ->assertSeeText('Estimated balance after deposit')
        ->assertSee('cs_test_visit_secret_example')->assertDontSee('sk_test_example')
        ->assertDontSeeText('Booking confirmed');
    $this->assertDatabaseHas('booking_requests', ['status' => 'pending', 'payment_method' => 'stripe', 'checkout_id' => 'cs_test_visit']);
    Livewire::withQueryParams(['draft' => $draft])->test(Booking::class)
        ->assertSet('step', 1)->assertSet('details.email', '')->assertDontSee('cs_test_visit_secret_example');
    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($messages)->toBeEmpty();
    $visit->call('refreshDeposit')->assertNoRedirect()->assertSeeText('Booking confirmed')
        ->assertDontSee('cs_test_visit_secret_example')->assertDontSee('id="booking-card"', false);
    $result = $this->get(route('booking', ['reference' => $reference]))
        ->assertSeeText('Booking confirmed')->assertSeeText('Test payment received')
        ->assertSeeText('Thanks, Alex.')->assertSeeText(BookingRequest::sole()->customerReference())
        ->assertSeeText('1:00 pm to 3:00 pm')->assertSeeText('1 Example Street, Geelong VIC 3220')
        ->assertSeeTextInOrder(['2 hours', '$110', 'Travel', '$15', 'Estimated total', '$125', 'Deposit paid', '$20', 'Estimated balance', '$105'])
        ->assertSeeText('Flatpack assembly and Product setup')->assertSeeText('Table and computer')
        ->assertSeeText('Print confirmation');
    $page = HTMLDocument::createFromString($result->content());
    $bookNow = $page->querySelector('header a[data-book-now]');
    expect($bookNow?->getAttribute('href'))->toBe(route('booking'));
    $this->get($bookNow->getAttribute('href'))->assertOk()
        ->assertSee('id="your-job"', false)->assertDontSeeText('Table and computer');
    $this->assertDatabaseHas('booking_requests', ['status' => 'paid']);
    expect($messages)->toHaveCount(2);
    $confirmation = $messages[0]->getOriginalMessage();
    expect($confirmation->getTo()[0]->getAddress())->toBe('alex@example.com');
    expect($confirmation->getReplyTo()[0]->getAddress())->toBe('owner@example.com');
    expect($confirmation->getTextBody())->toContain('Your booking is confirmed', '1:00 pm to 3:00 pm', '$20', '$125', '$105', '1 Example Street')
        ->not->toContain('owner@example.com', 'cs_test_visit', 'Side gate');
    expect($messages[1]->getOriginalMessage()->getSubject())->toContain('New confirmed booking');
})->with([
    'dedicated Stripe configuration' => ['pmc_example'],
    'explicit payment methods when no configuration is set' => [null],
]);

test('Stripe failure leaves the customer on review with their time still held', function () {
    config(['services.stripe.secret' => 'sk_test_example']);
    $this->mock(SessionService::class)->shouldReceive('create')->once()->andThrow(new ApiConnectionException('Offline'));

    reviewVisit()->call('submitBooking')->assertSeeText('We couldn’t connect to Stripe')
        ->assertDontSeeText('Offline')->assertSet('step', 4);
    $this->assertDatabaseCount('booking_requests', 0);
});

test('a failed booking save keeps the draft, photos and original Stripe checkout for retry', function () {
    config(['services.stripe.secret' => 'sk_test_example']);
    $disk = Storage::fake('local');
    $visit = reviewVisit(photo: true);
    $reference = $visit->get('holdId');
    $checkout = Session::constructFrom([
        'id' => 'cs_test_save', 'client_secret' => 'cs_test_save_secret_example', 'livemode' => false,
    ]);
    $this->mock(SessionService::class)->shouldReceive('create')->twice()
        ->withArgs(fn (array $data, array $options) => $options['idempotency_key'] === $reference)
        ->andReturn($checkout);
    Exceptions::fake();
    $attempts = 0;
    BookingRequest::creating(function () use (&$attempts): void {
        if (++$attempts === 1) {
            throw new RuntimeException('Private database error');
        }
    });

    $visit->call('submitBooking')->assertHasErrors('submission')
        ->assertSeeText('Your details are still here. Please try again.')
        ->assertDontSee('Private database error')->assertDontSee('cs_test_save_secret_example')
        ->assertSet('submitted', null)->assertSet('step', 4);
    Exceptions::assertReported(RuntimeException::class);
    $this->assertDatabaseCount('booking_requests', 0);
    expect($disk->allFiles('bookings'))->toBeEmpty();

    Livewire::withQueryParams(['draft' => $visit->get('reference')])->test(Booking::class)
        ->assertSet('holdId', $reference)->assertSet('details.email', 'alex@example.com')
        ->assertSeeText('1 photo attached')->call('submitBooking')->assertHasNoErrors()
        ->assertSee('cs_test_save_secret_example')->call('submitBooking');
    $booking = BookingRequest::sole();
    expect($booking->checkout_id)->toBe('cs_test_save');
    $disk->assertExists($booking->job['photos'][0]);
});

test('an interruption after saving a booking preserves its photos and resumes the same payment', function () {
    config(['services.stripe.secret' => 'sk_test_example']);
    $disk = Storage::fake('local');
    $visit = reviewVisit(photo: true);
    $reference = $visit->get('holdId');
    $holds = app(BookingHolds::class);
    $this->instance(BookingHolds::class, Mockery::mock($holds))->shouldReceive('submit')->once()
        ->andReturnUsing(function (BookingRequest $booking) use ($holds): void {
            $holds->submit($booking);
            throw new RuntimeException('Hold cleanup failed');
        });
    $stripe = $this->mock(SessionService::class);
    $stripe->shouldReceive('create')->once()->andReturn(Session::constructFrom([
        'id' => 'cs_test_saved', 'client_secret' => 'cs_test_saved_secret_example', 'livemode' => false,
    ]));
    $stripe->shouldReceive('retrieve')->once()->andReturn(Session::constructFrom([
        'id' => 'cs_test_saved', 'client_secret' => 'cs_test_saved_secret_example', 'livemode' => false,
        'mode' => 'payment', 'currency' => 'aud', 'amount_total' => 2000, 'client_reference_id' => $reference,
        'status' => 'open', 'payment_status' => 'unpaid',
    ]));
    Exceptions::fake();

    $visit->call('submitBooking')->assertDontSee('Hold cleanup failed')->assertSee('cs_test_saved_secret_example');
    Exceptions::assertReported(RuntimeException::class);
    $booking = BookingRequest::sole();
    $disk->assertExists($booking->job['photos'][0]);
    expect($booking->reference)->toBe($reference);
});

test('retrying after a lost Stripe response recovers the same checkout and its original payment and alert times', function () {
    config(['services.stripe.secret' => 'sk_test_example']);
    $visit = reviewVisit();
    $reference = $visit->get('holdId');
    $deadline = now()->addMinutes(30);
    $requests = [];
    $stripe = $this->mock(SessionService::class);
    $stripe->shouldReceive('create')->twice()->andReturnUsing(function (array $data, array $options) use (&$requests, $deadline): Session {
        $requests[] = [$data, $options];
        if (count($requests) === 1) {
            throw new ApiConnectionException('Lost response');
        }

        return Session::constructFrom([
            'id' => 'cs_test_recovered', 'client_secret' => 'cs_test_recovered_secret_example',
            'livemode' => false,
            'expires_at' => $deadline->timestamp,
        ]);
    });

    $visit->call('submitBooking')->assertHasErrors('paymentMethod');
    $this->assertDatabaseCount('booking_requests', 0);
    $this->travel(5)->minutes();
    $retry = Livewire::withQueryParams(['draft' => $visit->get('reference')])->test(Booking::class);
    $retry->call('submitBooking')->assertHasNoErrors()->assertSee('cs_test_recovered_secret_example')
        ->assertSeeText('Pay $20 by 8:30 am')->call('submitBooking');

    expect($requests[1])->toBe($requests[0]);
    expect($requests[0][1]['idempotency_key'])->toBe($reference);
    $booking = BookingRequest::sole();
    expect($booking->checkout_id)->toBe('cs_test_recovered');
    expect($booking->payment_due_at->timestamp)->toBe($deadline->timestamp);
    $stripe->shouldReceive('retrieve')->once()->andReturn(Session::constructFrom([
        'id' => 'cs_test_recovered', 'mode' => 'payment', 'status' => 'open', 'payment_status' => 'unpaid',
        'client_reference_id' => $reference, 'livemode' => false, 'currency' => 'aud', 'amount_total' => 2000,
    ]));
    $this->travel(9)->minutes();
    $this->artisan('schedule:run')->assertSuccessful();
    expect($booking->refresh()->alerted_at)->toBeNull();
    $this->travel(1)->minute();
    $this->artisan('schedule:run')->assertSuccessful();
    expect($booking->refresh()->alerted_at)->not->toBeNull();
});

test('a missed checkout request gets a fresh deadline only after Stripe rejects the stale expiry', function () {
    config(['services.stripe.secret' => 'sk_test_example']);
    $visit = reviewVisit();
    $requests = [];
    $this->mock(SessionService::class)->shouldReceive('create')->times(4)
        ->andReturnUsing(function (array $data, array $options) use (&$requests): Session {
            $requests[] = [$data, $options];

            return match (count($requests)) {
                1 => throw new ApiConnectionException('Offline'),
                2 => throw InvalidRequestException::factory('Too soon', 400, stripeParam: 'expires_at'),
                3 => throw new ApiConnectionException('Lost response'),
                4 => Session::constructFrom([
                    'id' => 'cs_test_new', 'client_secret' => 'cs_test_new_secret_example',
                    'livemode' => false,
                    'expires_at' => $data['expires_at'],
                ]),
            };
        });

    $visit->call('submitBooking')->assertHasErrors('paymentMethod');
    $this->travel(2)->minutes();
    $visit->call('submitBooking')->assertHasErrors('paymentMethod');
    $this->assertDatabaseCount('booking_requests', 0);
    $this->travel(1)->minute();
    $visit->call('submitBooking')->assertHasNoErrors()->assertSeeText('Pay $20 by 8:32 am');

    expect($requests[1])->toBe($requests[0]);
    expect($requests[2][1])->toBe($requests[0][1]);
    expect($requests[3])->toBe($requests[2]);
    expect(BookingRequest::sole()->payment_due_at->timestamp)->toBe(now()->addMinutes(29)->timestamp);
});

test('unrelated Stripe errors do not trigger a replacement checkout', function () {
    config(['services.stripe.secret' => 'sk_test_example']);
    $this->mock(SessionService::class)->shouldReceive('create')->twice()
        ->andThrowExceptions([
            new ApiConnectionException('Offline'),
            InvalidRequestException::factory('Bad configuration', 400, stripeParam: 'payment_method_configuration'),
        ]);

    $visit = reviewVisit()->call('submitBooking')->assertHasErrors('paymentMethod');
    $this->travel(1)->minute();
    $visit->call('submitBooking')->assertHasErrors('paymentMethod')->assertSet('step', 4)
        ->assertDontSeeText('Bad configuration');

    $this->assertDatabaseCount('booking_requests', 0);
});

test('an interrupted checkout cannot send a corrected booking to the original email', function () {
    config(['services.stripe.secret' => 'sk_test_example']);
    $this->mock(SessionService::class)->shouldReceive('create')->once()->andThrow(new ApiConnectionException('Offline'));

    reviewVisit()->call('submitBooking')->assertHasErrors('paymentMethod')
        ->call('editBooking', 3)->set('details.email', 'corrected@example.com')
        ->call('continueToReview')->call('submitBooking')->assertHasErrors('paymentMethod')
        ->assertSeeText('Your email address has changed.');

    $this->assertDatabaseCount('booking_requests', 0);
});

test('a Stripe response without an embedded client secret keeps the booking on review', function () {
    config(['services.stripe.secret' => 'sk_test_example']);
    $this->mock(SessionService::class)->shouldReceive('create')->once()
        ->andReturn(Session::constructFrom(['id' => 'cs_test_missing_secret']));

    reviewVisit()->call('submitBooking')->assertNoRedirect()
        ->assertHasErrors('paymentMethod')->assertSet('step', 4)->assertSet('submitted', null);

    $this->assertDatabaseCount('booking_requests', 0);
});

test('a missing publishable key keeps card payments in preview', function () {
    config(['services.stripe.secret' => 'sk_test_example', 'services.stripe.key' => null]);
    $this->mock(SessionService::class)->shouldNotReceive('create');

    reviewVisit()->call('submitBooking')->assertDispatched('modal-show', name: 'booking-preview');

    $this->assertDatabaseCount('booking_requests', 0);
});

test('live Stripe keys cannot start a real payment during development', function () {
    config(['services.stripe.secret' => 'sk_live_example']);
    $this->mock(SessionService::class)->shouldNotReceive('create');

    reviewVisit()->call('submitBooking')->assertDispatched('modal-show', name: 'booking-preview');
    $this->assertDatabaseCount('booking_requests', 0);
});

test('production opens a live deposit and confirms only a matching live Stripe payment', function () {
    Notification::fake();
    config(['services.stripe.key' => 'pk_live_example', 'services.stripe.secret' => 'sk_live_example']);
    $stripe = $this->mock(SessionService::class);
    $visit = reviewVisit();
    app()->detectEnvironment(fn (): string => 'production');
    $deposit = [
        'id' => 'cs_live_visit', 'client_reference_id' => $visit->get('holdId'),
        'mode' => 'payment', 'currency' => 'aud', 'amount_total' => 2000,
    ];
    $stripe->shouldReceive('create')->once()->andReturn(Session::constructFrom([
        ...$deposit, 'livemode' => true, 'client_secret' => 'cs_live_visit_secret_example',
    ]));
    $paid = [...$deposit, 'status' => 'complete', 'payment_status' => 'paid'];
    $stripe->shouldReceive('retrieve')->twice()->andReturn(
        Session::constructFrom([...$paid, 'livemode' => false]),
        Session::constructFrom([...$paid, 'livemode' => true]),
    );

    $visit->call('submitBooking')->assertHasNoErrors()->assertSee('id="booking-card"', false)
        ->assertSee('pk_live_example')->assertSee('cs_live_visit_secret_example')
        ->assertDontSee('sk_live_example')->assertDontSeeText('Development only');
    $visit->call('refreshDeposit', true)->assertDontSeeText('Booking confirmed');
    $this->assertDatabaseHas('booking_requests', ['checkout_id' => 'cs_live_visit', 'status' => 'pending']);
    Notification::assertNothingSent();

    $visit->call('refreshDeposit')->assertSeeText('Booking confirmed')->assertDontSeeText('Test payment received')
        ->assertDontSeeText('Development only');
    $this->assertDatabaseHas('booking_requests', ['checkout_id' => 'cs_live_visit', 'status' => 'paid']);
});

test('production keeps the review open without a preview when Stripe keys are unsuitable', function (?string $key, ?string $secret) {
    config(['services.stripe.key' => $key, 'services.stripe.secret' => $secret]);
    $this->mock(SessionService::class)->shouldNotReceive('create');
    $visit = reviewVisit();
    app()->detectEnvironment(fn (): string => 'production');

    $visit->call('submitBooking')->assertSet('step', 4)->assertHasErrors('paymentMethod')
        ->assertSeeText('Online payments are unavailable')->assertDontSeeText('Booking preview')
        ->assertDontSeeText('PayID transfer')->assertDontSee('id="booking-card"', false);
    $this->assertDatabaseCount('booking_requests', 0);
})->with([
    'missing keys' => [null, null],
    'sandbox keys' => ['pk_test_example', 'sk_test_example'],
    'sandbox publishable key' => ['pk_test_example', 'sk_live_example'],
    'sandbox secret' => ['pk_live_example', 'sk_test_example'],
]);

test('development blocks a matching pair of live Stripe keys', function () {
    app()->detectEnvironment(fn (): string => 'local');
    config(['services.stripe.key' => 'pk_live_example', 'services.stripe.secret' => 'sk_live_example']);
    $this->mock(SessionService::class)->shouldNotReceive('create');

    reviewVisit()->call('submitBooking')->assertDispatched('modal-show', name: 'booking-preview')
        ->assertDontSee('pk_live_example');
    $this->assertDatabaseCount('booking_requests', 0);
});

test('a checkout returned in the wrong mode cannot be opened', function () {
    config(['services.stripe.secret' => 'sk_test_example']);
    $this->mock(SessionService::class)->shouldReceive('create')->once()->andReturn(Session::constructFrom([
        'id' => 'cs_live_wrong', 'client_secret' => 'cs_live_wrong_secret', 'livemode' => true,
    ]));

    reviewVisit()->call('submitBooking')->assertHasErrors('paymentMethod')->assertDontSee('cs_live_wrong_secret');
    $this->assertDatabaseCount('booking_requests', 0);
});

test('only the original browser can resume an unpaid embedded card session', function () {
    config(['services.stripe.secret' => 'sk_test_example']);
    $booking = BookingRequest::factory()->create([
        'status' => 'pending',
        'details' => ['firstName' => 'Alex', 'lastName' => 'O’Neil "Junior"'],
        'payment_method' => 'card',
        'payment_due_at' => now()->addMinutes(30),
        'checkout_id' => 'cs_test_unpaid',
    ]);
    $checkout = $this->mock(SessionService::class);
    $checkout->shouldReceive('retrieve')->with('cs_test_unpaid', ['expand' => ['payment_intent']])->once()->andReturn(Session::constructFrom([
        'id' => 'cs_test_unpaid', 'mode' => 'payment', 'client_reference_id' => $booking->reference, 'livemode' => false, 'currency' => 'aud', 'amount_total' => 2000,
        'payment_status' => 'unpaid', 'status' => 'open',
    ]));
    $url = route('booking', ['reference' => $booking->reference]);

    $this->get($url)->assertDontSeeText('Pay your deposit')->assertDontSee('id="booking-card"', false)
        ->assertDontSeeText('Name on bank account');
    $this->withSession(['booking.result.'.$booking->reference => true]);
    session()->cache()->put('booking.card.'.$booking->reference, 'cs_test_unpaid_secret_example', now()->addMinutes(30));
    $this->get($url)->assertSeeText('Pay your deposit')->assertDontSeeText('Test payment received')
        ->assertSee('value="Alex O’Neil &quot;Junior&quot;"', false)
        ->assertSee('cs_test_unpaid_secret_example')->assertDontSee('checkout.stripe.com');

    $this->assertDatabaseHas('booking_requests', ['status' => 'pending']);
});

test('checking a deposit restores safe advice and offers payment only when Stripe allows another attempt', function (?string $status, ?string $reason, string $message, bool $canPay) {
    config(['services.stripe.secret' => 'sk_test_example']);
    $booking = BookingRequest::factory()->create([
        'status' => 'pending', 'payment_method' => 'stripe', 'checkout_id' => 'cs_test_check',
        'payment_due_at' => now()->addMinutes(30),
    ]);
    $lookup = $this->mock(SessionService::class)->shouldReceive('retrieve')->once()
        ->with('cs_test_check', ['expand' => ['payment_intent']]);
    if ($status === null) {
        $lookup->andThrow(new ApiConnectionException('Private connection details'));
    } else {
        $lookup->andReturn(Session::constructFrom([
            'id' => $booking->checkout_id, 'mode' => 'payment', 'client_reference_id' => $booking->reference,
            'livemode' => false, 'currency' => 'aud', 'amount_total' => 2000,
            'payment_status' => 'unpaid', 'status' => $status === 'processing' ? 'complete' : 'open',
            'payment_intent' => [
                'object' => 'payment_intent', 'id' => 'pi_test', 'status' => $status,
                'last_payment_error' => $reason ? ['decline_code' => $reason, 'message' => 'Private bank response'] : null,
            ],
        ]));
    }

    $this->withSession(['booking.result.'.$booking->reference => true]);
    session()->cache()->put('booking.card.'.$booking->reference, 'cs_test_check_secret_example', now()->addMinutes(30));
    $page = $this->get(route('booking', ['reference' => $booking->reference]))
        ->assertOk()->assertSee($message)->assertDontSee('Private bank response')->assertDontSee('Private connection details')
        ->assertDontSee('stolen_card')->assertDontSeeText('Booking confirmed');
    if ($canPay) {
        $page->assertSeeText('Pay your deposit')->assertSee('id="booking-card"', false)
            ->assertSee('data-previous-error="'.e($message).'"', false);
    } else {
        $page->assertSeeText('Deposit pending')->assertDontSeeText('Pay your deposit')
            ->assertDontSee('cs_test_check_secret_example')->assertDontSee('id="booking-card"', false);
    }
    expect($booking->refresh()->status)->toBe('pending');
})->with([
    'correctable decline' => ['requires_payment_method', 'incorrect_cvc', 'Check the security code on your card and try again.', true],
    'private decline' => ['requires_payment_method', 'stolen_card', 'The payment was declined. Use another payment method or contact your bank.', true],
    'possible duplicate' => ['requires_payment_method', 'duplicate_transaction', 'A similar payment was made recently.', false],
    'bank approval' => ['requires_action', null, 'Your bank needs you to approve the payment.', false],
    'bank processing' => ['processing', null, 'Your payment is being processed.', false],
    'status unavailable' => [null, null, 'We couldn’t check your payment with Stripe.', false],
]);

test('a status check recovers the same deposit after a connection failure and waits for the bank after payment', function () {
    config(['services.stripe.secret' => 'sk_test_example']);
    $booking = BookingRequest::factory()->create([
        'status' => 'pending', 'payment_method' => 'stripe', 'checkout_id' => 'cs_test_recover',
        'payment_due_at' => now()->addMinutes(30),
    ]);
    $session = [
        'id' => $booking->checkout_id, 'mode' => 'payment', 'client_reference_id' => $booking->reference,
        'livemode' => false, 'currency' => 'aud', 'amount_total' => 2000, 'payment_status' => 'unpaid',
    ];
    $stripe = $this->mock(SessionService::class);
    $stripe->shouldNotReceive('create');
    $stripe->shouldReceive('retrieve')->once()->andThrow(new ApiConnectionException('Offline'));
    $stripe->shouldReceive('retrieve')->times(4)->andReturn(
        Session::constructFrom([...$session, 'status' => 'open']),
        Session::constructFrom([...$session, 'status' => 'open', 'payment_intent' => [
            'object' => 'payment_intent', 'status' => 'requires_payment_method',
            'last_payment_error' => ['code' => 'payment_intent_authentication_failure'],
        ]]),
        Session::constructFrom([...$session, 'status' => 'complete', 'payment_intent' => ['object' => 'payment_intent', 'status' => 'processing']]),
        Session::constructFrom([...$session, 'status' => 'complete', 'payment_status' => 'paid']),
    );
    $this->withSession(['booking.result.'.$booking->reference => true]);
    session()->cache()->put('booking.card.'.$booking->reference, 'cs_test_recover_secret_example', now()->addMinutes(30));

    Livewire::withQueryParams(['reference' => $booking->reference])->test(Booking::class)
        ->assertSeeText('We couldn’t check your payment with Stripe.')->assertDontSee('id="booking-card"', false)
        ->call('refreshDeposit')->assertSeeText('Pay your deposit')->assertSee('cs_test_recover_secret_example')
        ->call('refreshDeposit', true)
        ->assertSet('paymentCheck.canPay', true)
        ->assertSet('paymentCheck.message', 'Your bank couldn’t verify the payment. Try again or use another payment method.')
        ->call('refreshDeposit', true)->assertSeeText('Your payment is being processed.')->assertDontSee('id="booking-card"', false)
        ->call('refreshDeposit')->assertSeeText('Booking confirmed')->assertDontSeeText('Your payment is being processed.');
    expect($booking->refresh()->status)->toBe('paid');
});

test('Stripe can report a delayed bank decline without a webhook while an open checkout remains retryable', function (string $status, string $expected) {
    config(['services.stripe.secret' => 'sk_test_example']);
    $booking = BookingRequest::factory()->create([
        'status' => 'pending',
        'payment_method' => 'stripe',
        'payment_due_at' => now()->addMinutes(30),
        'checkout_id' => 'cs_test_bank',
    ]);
    $this->mock(SessionService::class)->shouldReceive('retrieve')->once()
        ->with('cs_test_bank', ['expand' => ['payment_intent']])
        ->andReturn(Session::constructFrom([
            'id' => 'cs_test_bank', 'mode' => 'payment', 'client_reference_id' => $booking->reference,
            'livemode' => false, 'currency' => 'aud', 'amount_total' => 2000,
            'payment_status' => 'unpaid', 'status' => $status,
            'payment_intent' => [
                'object' => 'payment_intent', 'id' => 'pi_test_bank', 'status' => 'requires_payment_method',
                'last_payment_error' => ['code' => 'insufficient_funds', 'message' => 'Private bank response'],
            ],
        ]));

    $this->withSession(['booking.result.'.$booking->reference => true])
        ->get(route('booking', ['reference' => $booking->reference]))
        ->assertSeeText($expected === 'failed' ? 'Payment unsuccessful' : 'Deposit pending')
        ->assertDontSeeText('Booking confirmed')->assertDontSee('Private bank response')
        ->assertSeeText($expected === 'failed' ? 'There weren’t enough funds' : 'Your visit isn’t confirmed yet');
    expect($booking->refresh()->status)->toBe($expected);
})->with([['complete', 'failed'], ['open', 'pending']]);

test('the deadline releases the time and keeps checking the deposit when Stripe is unavailable', function () {
    $booking = BookingRequest::factory()->create([
        'status' => 'pending',
        'payment_method' => 'card',
        'payment_due_at' => now(),
        'checkout_id' => 'cs_test_unverified',
    ]);

    $this->artisan('schedule:run')->assertSuccessful();

    expect($booking->refresh()->status)->toBe('expired')
        ->and($booking->deposit_check_pending)->toBeTrue()
        ->and($booking->canBookAgain())->toBeFalse()
        ->and(BookingRequest::needsAttention('payments')->whereKey($booking)->exists())->toBeTrue();
    $this->withSession(['booking.result.'.$booking->reference => true])
        ->get(route('booking', ['reference' => $booking->reference]))
        ->assertSeeText('Payment window expired')->assertSeeText('we’ve released your time')
        ->assertDontSeeText('Start a new booking')->assertDontSee('id="booking-card"', false);

    config(['services.stripe.secret' => 'sk_test_example']);
    $this->mock(SessionService::class)->shouldReceive('retrieve')->once()->andReturn(Session::constructFrom([
        'id' => $booking->checkout_id, 'mode' => 'payment', 'client_reference_id' => $booking->reference,
        'livemode' => false, 'currency' => 'aud', 'amount_total' => 2000, 'status' => 'expired', 'payment_status' => 'unpaid',
    ]));
    $this->travel(1)->minute();
    $this->artisan('schedule:run')->assertSuccessful();
    expect($booking->refresh()->status)->toBe('expired')
        ->and($booking->deposit_check_pending)->toBeFalse()
        ->and($booking->canBookAgain())->toBeTrue();
});

test('the pending result can be refreshed and stops showing Stripe checkout at the deadline', function () {
    $this->fakeStripeCheckout();
    $visit = reviewVisit()->call('submitBooking');
    $booking = BookingRequest::sole();
    $url = route('booking', ['reference' => $booking->reference]);

    $this->get($url)->assertSeeText('Pay your deposit')->assertSeeText($booking->customerReference());
    $this->travel(30)->minutes();
    $visit->call('refreshDeposit')->assertSeeText('Payment window expired')
        ->assertDontSee('id="booking-card"', false)->assertSeeText('Start a new booking');
    $this->flushSession();
    $this->get($url)->assertDontSeeText('Table and computer');
});

test('local payment previews return to review without submitting or charging', function () {
    $visit = reviewVisit();
    app()->detectEnvironment(fn (): string => 'local');

    $visit->call('previewResult', 'paid')->assertSeeText('Booking confirmed')->assertSeeText('$105')
        ->assertSeeText('WBI-10482')->assertSet('submitted', null)
        ->call('$refresh')->assertSeeText('Review and pay')
        ->call('previewResult', 'pending')->assertSeeText('Deposit pending')->assertDontSeeText('example@example.com')
        ->call('previewResult', 'expired')->assertSeeText('Payment window expired')->assertDontSeeText('example@example.com');

    $this->assertDatabaseCount('booking_requests', 0);
});

test('payment previews are restricted to local development', function () {
    reviewVisit()->call('previewResult', 'paid')->assertForbidden();
});
