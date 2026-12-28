<?php

use App\Actions\BookingHolds;
use App\Actions\VerifyTurnstile;
use App\Livewire\Booking;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiConnectionException;
use Stripe\Service\Checkout\SessionService;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-12 08:00', 'Australia/Melbourne'));
    Http::preventStrayRequests();
    config([
        'services.google.places_key' => null,
        'services.google.routes_key' => null,
        'services.google.booking_base' => null,
    ]);
});

function scheduleVisit(string $address = '1 Example Street, Geelong VIC 3220', ?string $scenario = null): Testable
{
    test()->partialMock(VerifyTurnstile::class)->shouldReceive('__invoke')->andReturnNull();

    $visit = Livewire::test(Booking::class)
        ->set('services', ['flatpack'])
        ->set('description', 'One dining table')
        ->set('address', $address);

    if ($scenario !== null) {
        $visit->set('travelScenario', $scenario);
    }

    return $visit->call('continueToDateAndTime');
}

test('customers can only select visits that fit the weekly schedule and calendar blocks', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-12 07:30', 'Australia/Melbourne'));
    DB::table('working_hours')->insert([
        ['weekday' => 2, 'open' => true, 'starts' => '10:00', 'ends' => '14:30'],
        ['weekday' => 3, 'open' => false, 'starts' => '08:00', 'ends' => '18:00'],
    ]);
    DB::table('calendar_blocks')->insert([
        'first_date' => '2027-01-12', 'weekly' => true, 'start_minute' => 690, 'end_minute' => 780,
        'reason' => encrypt('A private meeting'),
    ]);
    scheduleVisit()->assertSet('visitDate', '2027-01-12')
        ->assertSee('value="10:00"', false)->assertSee('value="10:30"', false)
        ->assertDontSee('value="09:30"', false)->assertDontSee('value="11:00"', false)
        ->assertDontSee('value="12:30"', false)->assertDontSee('value="13:30"', false)
        ->assertDontSee('value="14:00"', false)->assertDontSee('A private meeting')
        ->set('startTime', '12:00')->call('continueToDetails')->assertHasErrors('startTime')
        ->set('visitDate', '2027-01-13')->call('continueToDetails')->assertHasErrors('visitDate')
        ->set('visitDate', '2027-01-19')->assertDontSee('value="11:30"', false);
});

test('a fully blocked month offers help instead of a calendar with no available dates', function () {
    DB::table('calendar_blocks')->insert([
        'first_date' => '2027-01-12', 'last_date' => '2027-02-10', 'weekly' => false,
        'start_minute' => 0, 'end_minute' => 1440,
    ]);
    scheduleVisit()->assertSet('visitDate', null)->assertSeeText('Contact us to arrange a time.')
        ->assertDontSeeText('Choose another date')->assertDontSeeText('Continue to your details');
});

test('a local test address needs half an hour on either side of another job', function () {
    app()->detectEnvironment(fn (): string => 'local');
    config(['services.google.routes_key' => 'test-key']);
    BookingRequest::factory()->create([
        'status' => 'pending', 'payment_due_at' => now()->addMinutes(30),
        'starts_at' => CarbonImmutable::now()->addHours(4)->utc(), 'minutes' => 90,
        'job' => ['address' => 'Earlier'],
    ]);

    scheduleVisit('1 Later Street', 'paid')
        ->assertSet('travelFee', 15)
        ->assertSee('value="10:30"', false)->assertDontSee('value="11:00"', false)
        ->assertDontSee('value="12:00"', false)->assertDontSee('value="13:30"', false)
        ->assertSee('value="14:00"', false)
        ->set('startTime', '14:00')->call('continueToDetails')
        ->assertSet('holdUntil', now()->addMinutes(15)->timestamp);

    scheduleVisit('  1 later street ', 'free')->assertSet('travelFee', 0)
        ->assertDontSee('value="14:30"', false)->assertSee('value="15:00"', false);
    scheduleVisit('2 Another Street', 'free')
        ->assertDontSee('value="15:00"', false)->assertSee('value="15:30"', false);
    Http::assertNothingSent();
});

test('a simulated visit still uses a test drive when the next customer uses a real address', function () {
    app()->detectEnvironment(fn (): string => 'local');
    fakeBookingDrives([]);
    $this->fakeStripeCheckout();
    $visit = scheduleVisit('1 Placeholder Street', 'free')
        ->set('startTime', '13:00')->call('continueToDetails')
        ->set('details.firstName', 'Alex')->set('details.lastName', 'Taylor')
        ->set('details.email', 'alex@example.com')->set('details.mobile', '0491 570 006')
        ->call('continueToReview');

    scheduleVisit()->assertDontSee('value="14:00"', false)->assertSee('value="14:30"', false);
    $visit->call('submitBooking')->assertHasNoErrors()->assertSeeText('Pay your deposit');
    scheduleVisit()->assertDontSee('value="14:00"', false)->assertSee('value="14:30"', false);
    Http::assertSentCount(2);
});

test('the calendar releases overdue Stripe reservations regardless of the payment check', function (string $status, string $expected) {
    Notification::fake();
    config(['services.stripe.secret' => 'sk_test_example']);
    $booking = BookingRequest::factory()->create([
        'status' => 'pending', 'payment_method' => 'card', 'checkout_id' => 'cs_test_overdue',
        'starts_at' => CarbonImmutable::now()->addHours(5)->utc(), 'minutes' => 60,
        'payment_due_at' => now()->subMinute(),
    ]);
    $lookup = $this->mock(SessionService::class)->shouldReceive('retrieve')->once()
        ->with('cs_test_overdue', ['expand' => ['payment_intent']]);
    if ($status === 'offline') {
        $lookup->andThrow(new ApiConnectionException('Connection failed'));
    } else {
        $lookup->andReturn(Session::constructFrom([
            'id' => 'cs_test_overdue', 'mode' => 'payment', 'client_reference_id' => $booking->reference,
            'livemode' => false, 'currency' => 'aud', 'amount_total' => 2000,
            'status' => $status, 'payment_status' => $expected === 'paid' ? 'paid' : 'unpaid',
            'payment_intent' => $status === 'expired' ? ['object' => 'payment_intent', 'id' => 'pi_test', 'status' => 'canceled'] : null,
        ]));
    }

    expect(app(BookingHolds::class)->reservations(CarbonImmutable::now(), forCalendar: true))->toBeEmpty();
    scheduleVisit()->set('startTime', '13:00')->call('continueToDetails')->assertHasNoErrors()->assertSet('step', 3);

    expect($booking->refresh()->status)->toBe($expected)
        ->and($booking->stage)->toBe($expected === 'paid' ? BookingStage::Cancelled : BookingStage::Expired)
        ->and($booking->deposit_check_pending)->toBe($expected !== 'paid' && $status !== 'expired');
})->with([
    'expired unpaid' => ['expired', 'expired'],
    'late confirmation' => ['complete', 'paid'],
    'bank processing' => ['complete', 'expired'],
    'still open' => ['open', 'expired'],
    'unreachable' => ['offline', 'expired'],
]);

/** @param array<string, array<string, string>> $durations */
function fakeBookingDrives(array $durations): void
{
    config(['services.google.routes_key' => 'test-key', 'services.google.booking_base' => 'Private origin']);
    Http::fake(['https://routes.googleapis.com/directions/v2:computeRoutes' => function (Request $request) use ($durations) {
        $from = $request['origin']['address'];
        $to = $request['destination']['address'];

        return Http::response([
            'geocodingResults' => [
                'origin' => ['type' => ['street_address']],
                'destination' => ['type' => ['premise']],
            ],
            'routes' => [['distanceMeters' => 11000, 'duration' => $durations[$from][$to] ?? null]],
        ]);
    }]);
}

test('tomorrow’s first visit leaves preparation and the whole drive after a block', function (?string $duration, string $earliest) {
    $address = '1 Example Street, Geelong VIC 3220';
    fakeBookingDrives($duration ? ['Private origin' => [$address => $duration]] : []);
    DB::table('calendar_blocks')->insert([
        'first_date' => '2027-01-13', 'weekly' => false, 'start_minute' => 480, 'end_minute' => 600,
    ]);

    $form = scheduleVisit()->set('visitDate', '2027-01-13');
    expect(array_key_first($form->get('startTimes')))->toBe($earliest);
    $form->set('startTime', '10:30')->call('continueToDetails')->assertHasErrors('startTime');

    $holds = app(BookingHolds::class);
    $day = CarbonImmutable::parse('2027-01-13', 'Australia/Melbourne');
    expect($holds->reserve('early', $day->setTime(10, 30), 60, $address, false))->toBeNull()
        ->and($holds->scheduleWarnings($day->setTime(10, 30), 60, $address))->not->toBeEmpty()
        ->and($holds->reserve('first', $day->setTimeFromTimeString($earliest), 60, $address, false))->toBeInt();
})->with(['20 minute drive' => ['1200s', '11:00'], 'fallback drive' => [null, '11:30']]);

test('a customer can request the first reachable urgent time but cannot select a hidden time', function () {
    $address = '1 Example Street, Geelong VIC 3220';
    fakeBookingDrives(['Private origin' => [$address => '1200s']]);

    $form = scheduleVisit()->assertDontSee('value="09:00"', false)->assertSee('value="09:30"', false)
        ->assertDontSee('Private origin');
    Http::assertSentCount(1);
    $form->set('startTime', '09:00')->call('continueToDetails')->assertHasErrors('startTime')
        ->set('startTime', '09:30')->call('continueToDetails')->assertHasNoErrors()
        ->assertSet('step', 3)->assertSet('holdId', null)->assertSeeText('No deposit is due now.');
});

test('urgent visits allow the fallback drive and a future reply deadline when the route is unknown', function () {
    scheduleVisit()->assertDontSee('value="10:00"', false)->assertSee('value="10:30"', false);
});

test('urgent preparation fits after an earlier job and cannot use a calendar block', function () {
    $address = '1 Example Street, Geelong VIC 3220';
    fakeBookingDrives(['Previous visit' => [$address => '1200s']]);
    BookingRequest::factory()->create(['status' => 'paid', 'starts_at' => now(), 'minutes' => 60,
        'job' => ['address' => 'Previous visit']]);
    DB::table('calendar_blocks')->insert([
        'first_date' => '2027-01-12', 'weekly' => false, 'start_minute' => 550, 'end_minute' => 570,
    ]);

    scheduleVisit()->assertDontSee('value="10:00"', false)->assertSee('value="10:30"', false);
    Http::assertSent(fn (Request $request): bool => $request['origin']['address'] === 'Previous visit');
});

test('a visit must fit both drives between a paid booking and a pending payment', function () {
    $address = '1 Example Street, Geelong VIC 3220';
    $previous = '2 Earlier Street, Geelong VIC';
    $next = '3 Later Street, Geelong VIC';
    fakeBookingDrives([$previous => [$address => '1800s'], $address => [$next => '1800.1s']]);
    $day = CarbonImmutable::parse('2027-01-12', 'Australia/Melbourne');
    BookingRequest::factory()->create([
        'status' => 'paid', 'starts_at' => $day->setTime(12, 0)->utc(), 'minutes' => 60,
        'job' => ['address' => $previous],
    ]);
    BookingRequest::factory()->create([
        'status' => 'pending', 'starts_at' => $day->setTime(15, 30)->utc(), 'minutes' => 60,
        'job' => ['address' => $next], 'payment_due_at' => now()->addMinutes(30),
    ]);

    $visit = scheduleVisit()
        ->assertSet('travelFee', 15)
        ->assertDontSee($previous)->assertDontSee($next)
        ->assertDontSee('value="13:00"', false)
        ->assertSee('value="13:30"', false)
        ->assertDontSee('value="14:00"', false);

    Http::assertSentCount(5);
    $visit->set('startTime', '13:30')
        ->call('adjustDuration', 30)
        ->assertSet('startTime', null)
        ->call('adjustDuration', -30)
        ->set('startTime', '13:30')
        ->call('continueToDetails')
        ->assertSet('holdUntil', now()->addMinutes(15)->timestamp);
});

test('both drives need uninterrupted time outside weekly blocks', function () {
    $address = '1 Example Street, Geelong VIC 3220';
    fakeBookingDrives(['Earlier' => [$address => '1200s', 'Later' => '1200s'], $address => ['Later' => '1200s']]);
    $day = CarbonImmutable::parse('2027-01-12', 'Australia/Melbourne');
    foreach (['Earlier' => 11, 'Later' => 16] as $location => $hour) {
        BookingRequest::factory()->create([
            'status' => 'paid', 'starts_at' => $day->setTime($hour, 0)->utc(), 'minutes' => 60,
            'job' => ['address' => $location],
        ]);
    }
    DB::table('calendar_blocks')->insert([
        ['first_date' => '2027-01-05', 'weekly' => true, 'start_minute' => 720, 'end_minute' => 750],
        ['first_date' => '2027-01-05', 'weekly' => true, 'start_minute' => 900, 'end_minute' => 910],
    ]);

    scheduleVisit()->assertDontSee('value="12:30"', false)->assertDontSee('value="13:00"', false)
        ->assertSee('value="13:30"', false)->assertDontSee('value="14:30"', false)
        ->set('startTime', '12:30')->call('continueToDetails')->assertHasErrors('startTime');
    $holds = app(BookingHolds::class);
    expect($holds->scheduleWarnings($day->setTime(13, 0), 60, $address))
        ->toBe(['There isn’t enough time to prepare and travel.']);
    expect($holds->reserve('blocked', $day->setTime(12, 30), 60, $address, false))->toBeNull();
    expect($holds->reserve('same-address', $day->setTime(12, 30), 60, 'Earlier', false))->toBeNull();
    expect($holds->reserve('same-address', $day->setTime(13, 0), 60, 'Earlier', false))->toBeInt();
});

test('a new block during the route lookup prevents a stale hold', function () {
    $day = CarbonImmutable::parse('2027-01-12', 'Australia/Melbourne');
    BookingRequest::factory()->create(['status' => 'paid', 'starts_at' => $day->setTime(11, 0)->utc(), 'minutes' => 60]);
    config(['services.google.routes_key' => 'test']);
    Http::fake(['routes.googleapis.com/*' => function () {
        DB::table('calendar_blocks')->insert([
            'first_date' => '2027-01-12', 'weekly' => false, 'start_minute' => 720, 'end_minute' => 750,
        ]);

        return Http::response([], 503);
    }]);

    expect(app(BookingHolds::class)->reserve('later', $day->setTime(13, 0), 60, 'Other street', false))->toBeNull();
    Http::assertSentCount(1);
});

test('customers need enough travel time after the projected finish of a delayed visit', function () {
    $address = '1 Example Street, Geelong VIC 3220';
    $previous = '2 Earlier Street, Geelong VIC';
    fakeBookingDrives([$previous => [$address => '1200s']]);
    $start = CarbonImmutable::parse('2027-01-12 10:00', 'Australia/Melbourne');
    $this->travelTo($start->addMinutes(40));
    BookingRequest::factory()->create([
        'status' => 'paid', 'stage' => BookingStage::WorkInProgress, 'starts_at' => $start->utc(),
        'minutes' => 240, 'extra_minutes' => 30, 'work_running_since' => $start->addMinutes(20)->utc(),
        'job' => ['address' => $previous],
    ]);

    scheduleVisit()->assertDontSee('value="15:00"', false)->assertSee('value="15:30"', false)
        ->set('startTime', '15:00')->call('continueToDetails')->assertHasErrors('startTime')
        ->set('startTime', '15:30')->call('continueToDetails')->assertSet('holdUntil', now()->addMinutes(15)->timestamp);
});

test('travel starts at the recorded finish even after the final payment', function (BookingStage $stage) {
    $address = '1 Example Street, Geelong VIC 3220';
    $previous = '2 Earlier Street, Geelong VIC';
    fakeBookingDrives([$previous => [$address => '1200s']]);
    $start = CarbonImmutable::parse('2027-01-12 10:00', 'Australia/Melbourne');
    $this->travelTo($start->setTime(11, 55));
    BookingRequest::factory()->create([
        'status' => 'paid', 'stage' => $stage, 'starts_at' => $start->utc(), 'minutes' => 60,
        'job' => ['address' => $previous], 'work_finished_at' => $start->setTime(11, 50)->utc(),
        'final_paid_at' => $stage === BookingStage::Completed ? now() : null,
    ]);

    scheduleVisit()->assertDontSee('value="12:00"', false)->assertDontSee('value="13:00"', false)->assertSee('value="13:30"', false)
        ->set('startTime', '12:00')->call('continueToDetails')->assertHasErrors('startTime');
    expect(app(BookingHolds::class)->scheduleWarnings($start->setTime(12, 0), 60, $address))
        ->toBe(['There isn’t enough time to prepare and travel.']);
})->with([BookingStage::AwaitingFinalPayment, BookingStage::Completed]);

test('an early finish releases the unused time once payment, preparation and driving fit', function () {
    $address = '1 Example Street, Geelong VIC 3220';
    $previous = '2 Earlier Street, Geelong VIC';
    fakeBookingDrives([$previous => [$address => '1200s']]);
    $start = CarbonImmutable::parse('2027-01-12 10:00', 'Australia/Melbourne');
    $this->travelTo($start->setTime(11, 10));
    $visit = BookingRequest::factory()->create([
        'status' => 'paid', 'stage' => BookingStage::AwaitingFinalPayment, 'starts_at' => $start->utc(),
        'minutes' => 120, 'job' => ['address' => $previous], 'work_finished_at' => now(),
    ]);

    scheduleVisit()->assertDontSee('value="11:30"', false)->assertSee('value="13:00"', false);
    $this->travel(5)->minutes();
    $visit->update(['stage' => BookingStage::Completed, 'final_paid_at' => now()]);
    expect(app(BookingHolds::class)->scheduleWarnings($start->setTime(11, 30), 60, $address))->toBeEmpty();
});

test('a paused visit does not invalidate a later hold just because the drive lookup took time', function () {
    $start = CarbonImmutable::parse('2027-01-12 08:00', 'Australia/Melbourne');
    $this->travelTo($start->addMinutes(40));
    BookingRequest::factory()->create([
        'status' => 'paid', 'stage' => BookingStage::OnHold, 'starts_at' => $start->utc(),
        'minutes' => 60, 'worked_seconds' => 1200,
    ]);
    config(['services.google.routes_key' => 'test-key']);
    Http::fake(['routes.googleapis.com/*' => function () {
        $this->travel(2)->seconds();

        return Http::response([], 503);
    }]);

    $expires = app(BookingHolds::class)->reserve('later', $start->addHours(3), 60, '2 Example Street, Geelong VIC', false);

    Http::assertSentCount(1);
    expect($expires)->toBe(now()->addMinutes(15)->timestamp);
});

test('another customer holding a time can make a previously selected drive impossible', function () {
    $first = '1 Example Street, Geelong VIC 3220';
    $second = '2 Example Street, Geelong VIC';
    fakeBookingDrives([$first => [$second => '1500s'], $second => [$first => '2400s']]);
    $other = scheduleVisit($second)->set('startTime', '14:00');
    $held = scheduleVisit()->set('startTime', '13:00')->call('continueToDetails');

    $other->call('continueToDetails')->assertHasErrors('startTime')
        ->assertDontSee($first)
        ->assertSee('value="11:00"', false)
        ->assertDontSee('value="11:30"', false)
        ->assertDontSee('value="14:00"', false)
        ->assertSee('value="14:30"', false);

    $held->call('backToDateAndTime');
    $other->call('continueToDetails')->assertSet('step', 3);
});

test('a missing driving estimate requires an hour between visits and does not block other dates', function (string $problem) {
    if ($problem === 'offline') {
        config(['services.google.routes_key' => 'test-key', 'services.google.booking_base' => 'Private origin']);
        Http::fakeSequence('https://routes.googleapis.com/directions/v2:computeRoutes')
            ->push([
                'geocodingResults' => [
                    'origin' => ['type' => ['street_address']],
                    'destination' => ['type' => ['premise']],
                ],
                'routes' => [['distanceMeters' => 9000]],
            ])
            ->whenEmpty(Http::failedConnection());
    } else {
        fakeBookingDrives([]);
    }
    BookingRequest::factory()->create([
        'status' => 'paid', 'starts_at' => CarbonImmutable::parse('2027-01-12 13:00', 'Australia/Melbourne')->utc(),
        'minutes' => 60, 'job' => ['address' => '2 Example Street, Geelong VIC'],
    ]);

    scheduleVisit()
        ->assertSee('value="11:00"', false)
        ->assertDontSee('value="11:30"', false)
        ->assertDontSee('value="14:30"', false)
        ->assertSee('value="15:00"', false)
        ->set('startTime', '14:30')->call('continueToDetails')
        ->assertHasErrors('startTime')->assertSet('holdUntil', null)
        ->set('startTime', '15:00')->call('continueToDetails')
        ->assertHasNoErrors()->assertSet('holdUntil', now()->addMinutes(15)->timestamp)
        ->call('backToDateAndTime')
        ->set('visitDate', '2027-01-13')->set('startTime', '14:30')
        ->call('continueToDetails')->assertSet('step', 3);
})->with(['offline', 'missing duration']);

test('only the drive missing an estimate uses the one hour fallback', function () {
    $existing = '2 Example Street, Geelong VIC';
    fakeBookingDrives([$existing => ['1 Example Street, Geelong VIC 3220' => '900s']]);
    BookingRequest::factory()->create([
        'status' => 'paid', 'starts_at' => CarbonImmutable::parse('2027-01-12 13:00', 'Australia/Melbourne')->utc(),
        'minutes' => 60, 'job' => ['address' => $existing],
    ]);

    scheduleVisit()
        ->assertSee('value="11:00"', false)
        ->assertDontSee('value="11:30"', false)
        ->assertSee('value="14:30"', false)
        ->assertSet('travelFee', 15);
});

test('a visitor can change the duration in half hours without booking outside the allowed range', function () {
    $visit = scheduleVisit()
        ->call('adjustDuration', -30)
        ->assertSeeText('$60 plus travel');
    $minimum = HTMLDocument::createFromString($visit->html(), LIBXML_NOERROR);
    expect($minimum->querySelector('button[aria-disabled="true"]:not([disabled])')->getAttribute('aria-label'))->toBe('Remove 30 minutes');

    $visit->call('adjustDuration', 30)
        ->assertSeeText('1 hour 30 minutes')
        ->assertSeeText('$85 plus travel')
        ->call('adjustDuration', 15)
        ->assertSet('minutes', 90)
        ->set('startTime', '16:30')
        ->assertSeeText('4:30 pm to 6:00 pm')
        ->call('adjustDuration', 30)
        ->assertSet('startTime', null)
        ->assertSeeText('$110 plus travel');

    foreach (range(1, 5) as $increment) {
        $visit->call('adjustDuration', 30);
    }

    $visit->assertSeeText('4 hours')
        ->assertSeeText('$210 plus travel')
        ->assertSee('value="14:00"', false)
        ->assertDontSee('value="14:30"', false);
    $maximum = HTMLDocument::createFromString($visit->html(), LIBXML_NOERROR);
    expect($maximum->querySelector('button[aria-disabled="true"]:not([disabled])')->getAttribute('aria-label'))->toBe('Add 30 minutes');
});

test('a start time is required and changing days clears the previous choice', function () {
    app()->detectEnvironment(fn (): string => 'local');

    scheduleVisit(scenario: 'free')
        ->set('startTime', '12:00')
        ->set('visitDate', '2027-01-13')
        ->call('continueToDetails')
        ->assertHasErrors(['startTime' => 'required'])
        ->call('continueToDetails')
        ->assertSet('step', 2)
        ->assertSet('holdId', null)
        ->assertSet('startTime', null)
        ->assertSeeText('Choose a start time.')
        ->assertHasErrors(['startTime' => 'required'])
        ->assertNotDispatched('modal-show')
        ->set('startTime', '08:00')
        ->call('continueToDetails')
        ->assertHasNoErrors()
        ->assertSet('holdUntil', now()->addMinutes(15)->timestamp)
        ->assertSeeText('Mobile number')
        ->assertNotDispatched('modal-show');
});

test('the 30 day window and notice are calculated in Melbourne time', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-12 07:00', 'Australia/Melbourne'));

    scheduleVisit()
        ->assertSeeText('Tuesday 12 January 2027')
        ->set('startTime', '10:30')
        ->assertSeeText('This visit starts in less than 4 hours.')
        ->set('startTime', '11:00')
        ->assertDontSeeText('This visit starts in less than 4 hours.')
        ->set('visitDate', '2027-02-10')
        ->set('startTime', '17:00')
        ->call('continueToDetails')
        ->assertHasNoErrors()
        ->assertSeeText('5:00 pm to 6:00 pm');
});

test('the calendar opens on tomorrow when no reachable start times remain today', function (string $now) {
    $this->travelTo(CarbonImmutable::parse('2027-01-12 '.$now, 'Australia/Melbourne'));

    scheduleVisit()->assertSet('visitDate', '2027-01-13')->assertSeeText('8:00 am');
})->with(['insufficient notice' => '16:45', 'after the last start time' => '17:05']);

test('extending the last possible visit requires a new date instead of silently moving the visit', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-12 14:45', 'Australia/Melbourne'));

    $visit = scheduleVisit()->set('startTime', '17:00');
    $this->travel(2)->hours();
    $visit->call('adjustDuration', 30)
        ->assertSet('visitDate', null)
        ->assertSet('startTime', null)
        ->call('continueToDetails')
        ->assertSeeText('Choose a date.')
        ->assertNotDispatched('modal-show');
});

test('dates outside the window are rejected on the server', function (string $date) {
    scheduleVisit()
        ->set('visitDate', $date)
        ->set('startTime', '10:00')
        ->call('continueToDetails')
        ->assertSeeText('Choose a date within the next 30 days.')
        ->assertNotDispatched('modal-show');
})->with(['yesterday' => '2027-01-11', 'day 31' => '2027-02-11', 'invalid' => 'tomorrow']);

test('only future half hour slots that finish by closing time can continue', function (string $time) {
    scheduleVisit()
        ->set('startTime', $time)
        ->call('continueToDetails')
        ->assertHasErrors(['startTime' => 'in'])
        ->assertSeeText('Please choose another start time.')
        ->assertNotDispatched('modal-show');
})->with(['before opening' => '07:30', 'already started' => '08:00', 'off the half hour' => '10:15', 'too late' => '17:30']);

test('the last step follows the deposit requirement when the customer changes their plans', function () {
    app()->detectEnvironment(fn (): string => 'local');

    scheduleVisit(scenario: 'free')
        ->set('startTime', '11:30')
        ->assertSeeText('No deposit is due now.')
        ->assertSeeTextInOrder(['Your details', 'Review', 'How long do you need us?'])
        ->assertDontSeeText('Review and pay')
        ->set('startTime', '12:00')
        ->assertSeeText('Review and pay')
        ->set('needsHelp', true)
        ->assertDontSeeText('Review and pay')
        ->set('needsHelp', false)
        ->assertSeeText('Review and pay')
        ->call('continueToDetails')
        ->assertSeeText('Review and pay');
});

test('the focusable duration group describes the help message or the selected time after switching', function () {
    $visit = scheduleVisit()->call('adjustDuration', 30);

    foreach ([true, false] as $needsHelp) {
        $visit->set('needsHelp', $needsHelp);

        $page = HTMLDocument::createFromString($visit->html(), LIBXML_NOERROR);
        $group = $page->querySelector('[role="group"][aria-labelledby="duration-heading"][tabindex="-1"]');
        $description = $page->getElementById($group->getAttribute('aria-describedby'));
        expect($description->textContent)->toContain($needsHelp ? 'There’s no deposit to pay now.' : '1 hour 30 minutes');
    }
});

test('a job needing review can continue without choosing a time or paying a deposit', function () {
    scheduleVisit()
        ->set('needsHelp', true)
        ->assertSeeText('There’s no deposit to pay now.')
        ->assertDontSeeText('Estimated total')
        ->call('continueToDetails')
        ->assertHasNoErrors()
        ->assertSeeText('Mobile number')
        ->assertDontSeeText('Review and pay')
        ->assertNotDispatched('modal-show');
});

test('returning to the job preserves details and the selected visit', function () {
    scheduleVisit()
        ->call('adjustDuration', 30)
        ->set('startTime', '14:00')
        ->call('backToJob')
        ->assertSeeText('Tell us about the job')
        ->assertSet('description', 'One dining table')
        ->assertSet('services', ['flatpack'])
        ->call('continueToDateAndTime')
        ->assertSeeText('2:00 pm to 3:30 pm');
});

test('the shortest suggested drive determines the travel band once per visit', function (int $metres, string $fee, string $total) {
    config(['services.google.routes_key' => 'private-key', 'services.google.booking_base' => 'Private origin']);
    Http::fake(['https://routes.googleapis.com/directions/v2:computeRoutes' => Http::response([
        'geocodingResults' => [
            'origin' => ['type' => ['street_address']],
            'destination' => ['type' => ['premise']],
        ],
        'routes' => [['distanceMeters' => 24500], ['distanceMeters' => $metres]],
    ])]);

    $visit = scheduleVisit('1 Example Street, Geelong VIC')
        ->assertSet('manualAddress', false)
        ->call('adjustDuration', 30)
        ->call('adjustDuration', 30)
        ->set('startTime', '12:00')
        ->assertSeeTextInOrder(['2 hours', '$110', 'Travel', $fee, 'Estimated total', $total])
        ->assertDontSee('Private origin')
        ->assertDontSee('private-key');

    if ($metres > 20000) {
        $visit->assertSeeText('outside our standard travel area')->assertSeeText('No deposit is due now.')
            ->assertDontSeeText('Review and pay')
            ->call('continueToDetails')->assertSet('step', 3)->assertDontSeeText('Review and pay');
    } else {
        $visit->assertSeeText('Your $20 deposit goes towards the total.');
    }

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request['origin']['address'] === 'Private origin'
        && $request['destination']['address'] === '1 Example Street, Geelong VIC'
        && $request['computeAlternativeRoutes'] === true);
})->with([
    '10 km' => [10000, 'Free', '$110'],
    'just over 10 km' => [10001, '$15', '$125'],
    '20 km' => [20000, '$15', '$125'],
    'beyond 20 km' => [20001, 'To confirm', '$110 plus travel'],
]);

test('an unverified booking address keeps the street and suburb and asks for the missing postcode', function () {
    config(['services.google.routes_key' => 'test-key', 'services.google.booking_base' => 'Private origin']);
    Http::fake(['https://routes.googleapis.com/directions/v2:computeRoutes' => Http::failedConnection()]);

    scheduleVisit('Unit 2, 1 Example Street, North Geelong VIC, Australia')
        ->assertSet('step', 1)->assertSet('manualAddress', true)
        ->assertSet('address', 'Unit 2, 1 Example Street')->assertSet('suburb', 'North Geelong')
        ->assertHasErrors(['postcode' => 'required'])->assertSeeText('Enter your postcode.')
        ->set('postcode', '3215')->call('continueToDateAndTime')
        ->assertHasNoErrors()->assertSet('step', 2)
        ->assertSet('travelFee', null)->assertSeeText('No deposit is due now.')
        ->set('startTime', '13:00')->call('continueToDetails')
        ->assertSet('step', 3)->assertSet('holdId', null);

    Http::assertSent(fn (Request $request) => $request['destination']['address'] === 'Unit 2, 1 Example Street, North Geelong VIC 3215, Australia');
});

test('travel stays unpriced if Google cannot verify the address or route', function (string $problem) {
    config(['services.google.routes_key' => 'test-key', 'services.google.booking_base' => 'Private origin']);
    Http::fake(['https://routes.googleapis.com/directions/v2:computeRoutes' => match ($problem) {
        'offline' => Http::failedConnection(),
        'quota' => Http::response([], 429),
        'partial' => Http::response([
            'geocodingResults' => [
                'origin' => ['type' => ['street_address']],
                'destination' => ['type' => ['street_address'], 'partialMatch' => true],
            ],
            'routes' => [['distanceMeters' => 9000]],
        ]),
    }]);

    scheduleVisit()->assertSeeText('To confirm')->assertSeeText('No deposit is due now.')
        ->assertDontSeeText('Review and pay');
    Http::assertSentCount(1);
})->with(['offline', 'quota', 'partial']);
