<?php

use App\Actions\BookingHolds;
use App\Actions\BookingWork;
use App\Livewire\AdministrationBookingDetails;
use App\Livewire\AdministrationBookings;
use App\Livewire\BookingResponse;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\User;
use App\Notifications\BookingDecision;
use Carbon\CarbonImmutable;
use Database\Seeders\AdministrationSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Stripe\Checkout\Session;
use Stripe\Service\Checkout\SessionService;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2027-01-03 00:00:00 UTC');
    $this->seed(AdministrationSeeder::class);
    $this->actingAs(User::factory()->create()->assignRole('administrator'));
});

function timedAppointment(): BookingRequest
{
    return BookingRequest::factory()->create(['starts_at' => now(), 'status' => 'paid', 'minutes' => 60, 'labour' => 60, 'travel_fee' => 15]);
}

function workPage(BookingRequest $booking): Testable
{
    return Livewire::test(AdministrationBookingDetails::class, ['booking' => $booking->fresh()]);
}

test('only work counts across travel, reloads, pauses and finishing a visit', function () {
    $booking = timedAppointment();
    $page = workPage($booking)->call('track', 'depart')->assertHasNoErrors()->assertDispatched('work-updated')
        ->assertSeeText('On the way')->assertDontSeeText('Work timer');
    $this->travel(20)->minutes();
    $page->call('track', 'start')->assertHasNoErrors()->assertDispatched('work-updated')->assertSeeText('Work timer');
    $this->travel(730)->seconds();
    workPage($booking)->assertSeeText('00:12:10')->call('track', 'pause')->assertHasNoErrors()->assertDispatched('work-updated')->assertSeeText('Resume work');
    $this->travel(30)->minutes();
    $page = workPage($booking)->assertSeeText('00:12:10')->call('track', 'resume')->assertHasNoErrors()->assertDispatched('work-updated');
    $this->travel(620)->seconds();
    $page->call('begin', 'finish')->assertSeeText('Confirm finish')->call('save')->assertHasNoErrors()
        ->assertDispatched('work-updated')
        ->assertSeeText(['Awaiting final payment', '00:22:30', 'Outstanding balance'])->assertDontSeeText('Resume work')
        ->assertSeeTextInOrder(['Booking activity', 'Work finished', 'Work resumed', 'Work paused', 'Work started', 'On the way']);

    expect($booking->refresh()->worked_seconds)->toBe(1350)
        ->and($booking->work_running_since)->toBeNull()
        ->and($booking->work_finished_at->eq(now()))->toBeTrue()
        ->and($booking->final_paid_at)->toBeNull()
        ->and($booking->labour)->toBe(60)
        ->and($booking->activity)->toHaveCount(5);
    $this->travel(1)->hour();
    workPage($booking)->assertSeeText('00:22:30')->call('track', 'start')->assertHasErrors('management');
});

test('customer and administration pages show the same finish and approved time', function (BookingStage $stage, string $expected) {
    $customer = User::factory()->create();
    $visit = BookingRequest::factory()->create([
        'user_id' => $customer->id,
        'starts_at' => now()->subMinutes(40), 'status' => 'paid', 'stage' => $stage,
        'minutes' => 60, 'extra_minutes' => 20, 'labour' => 60, 'travel_fee' => 15,
        'worked_seconds' => 1200,
        'work_running_since' => $stage === BookingStage::WorkInProgress ? now()->subMinutes(10) : null,
        'work_finished_at' => $stage === BookingStage::AwaitingFinalPayment ? now()->subMinutes(5) : null,
    ]);
    $duration = '1 hour booked · 20 extra minutes approved';

    $this->get(route('administration'))->assertOk()->assertSeeText([$expected, $duration]);
    Livewire::test(AdministrationBookings::class)->assertSeeText([$expected, $duration]);
    workPage($visit)->assertSeeText([$expected, $duration]);

    $this->actingAs($customer);
    $this->get(route('dashboard'))->assertOk()->assertSeeText([$expected, $duration]);
    $this->get(route('booking', ['reference' => $visit->reference]))->assertOk()->assertSeeText([$expected, $duration]);
})->with([
    'running' => [BookingStage::WorkInProgress, '10:20 am to 11:50 am (estimated finish)'],
    'paused' => [BookingStage::OnHold, '10:20 am to 12:00 pm (estimated finish)'],
    'finished' => [BookingStage::AwaitingFinalPayment, '10:20 am to 10:55 am'],
]);

test('only explicitly approved minutes can extend a visit and waiting for approval is excluded', function () {
    $booking = timedAppointment();
    workPage($booking)->call('track', 'start');
    $this->travel(75)->minutes();
    $page = workPage($booking)->assertSeeText('01:00:00')->call('begin', 'extend')
        ->set('extraMinutes', 0)->call('save')->assertHasErrors(['extraMinutes', 'customerApproved'])
        ->set('extraMinutes', 10)->call('save')->assertHasErrors('customerApproved')->assertNotDispatched('work-updated');
    expect($booking->refresh()->extra_minutes)->toBe(0);
    $page->set('customerApproved', true)->call('save')->assertHasNoErrors()->assertDispatched('work-updated')->assertSeeText('10 extra minutes approved');
    $this->travel(5)->minutes();
    expect(BookingWork::elapsed($booking->refresh(), CarbonImmutable::now()))->toBe(3900);
    $this->travel(10)->minutes();
    $page->call('begin', 'finish')->call('save')->assertHasNoErrors();
    expect($booking->refresh()->worked_seconds)->toBe(4200)->and($booking->minutes)->toBe(60);
});

test('adding time to a paused visit never starts the clock until resumed', function () {
    $booking = timedAppointment();
    $page = workPage($booking)->call('track', 'start');
    $this->travel(60)->minutes();
    $page->call('track', 'pause')->call('track', 'resume')->assertHasErrors('management')
        ->call('begin', 'extend')->set('customerApproved', true)->set('extraMinutes', 15)->call('save')->assertHasNoErrors();
    $this->travel(10)->minutes();
    $page->assertSeeText('Resume work')->call('track', 'resume')->assertHasNoErrors();
    $this->travel(3)->minutes();
    $page->call('track', 'pause')->call('begin', 'finish')->call('save')->assertHasNoErrors();
    expect($booking->refresh()->worked_seconds)->toBe(3780);
});

test('a second timer cannot start or resume from another tab', function (string $action) {
    $first = timedAppointment();
    $second = BookingRequest::factory()->create([
        'starts_at' => now()->addHours(2), 'status' => 'paid', 'minutes' => 60,
        'stage' => $action === 'start' ? BookingStage::Confirmed : BookingStage::OnHold,
    ]);
    $otherTab = workPage($second);
    workPage($first)->call('track', 'start')->assertHasNoErrors();

    $otherTab->call('track', $action)->assertHasErrors('management')->assertSeeText('Pause or finish the other job');
    expect($second->refresh()->work_running_since)->toBeNull()
        ->and($first->refresh()->work_running_since)->not->toBeNull();
})->with(['start', 'resume']);

test('blocked time and closing prevent a timer from starting or resuming', function (string $action, bool $blocked) {
    $visit = BookingRequest::factory()->create([
        'status' => 'paid', 'minutes' => 60, 'starts_at' => now()->subMinutes(10),
        'stage' => $action === 'resume' ? BookingStage::OnHold : BookingStage::Confirmed,
        'worked_seconds' => $action === 'resume' ? 600 : 0,
    ]);
    if ($blocked) {
        DB::table('calendar_blocks')->insert([
            'first_date' => '2027-01-03', 'weekly' => false, 'start_minute' => 660, 'end_minute' => 690,
        ]);
    } else {
        $this->travel(7)->hours();
    }

    workPage($visit)->call('track', $action)->assertHasErrors('management')
        ->assertSeeText($blocked ? 'This time is blocked on the calendar.' : 'This is outside working hours.');
    expect($visit->refresh()->work_running_since)->toBeNull()
        ->and($visit->worked_seconds)->toBe($action === 'resume' ? 600 : 0);
})->with(['start', 'resume'])->with([true, false]);

test('a revised finish time needs fresh acknowledgement and an elapsed deadline prevents starting', function () {
    $visit = timedAppointment();
    $next = BookingRequest::factory()->create(['status' => 'paid', 'minutes' => 60, 'starts_at' => now()->addMinutes(45)]);
    $page = workPage($visit)->call('track', 'start')->assertSeeText('Finish by 11:45 am')->assertNotDispatched('work-updated')
        ->call('begin', '')->assertDontSeeText('I understand. Start work')
        ->call('track', 'start')->call('track', 'start')->assertSeeText('I understand. Start work');
    expect($visit->refresh()->work_running_since)->toBeNull();

    $next->update(['starts_at' => now()->addMinutes(15)]);
    $page->call('save')->assertSeeText('Finish by 11:15 am')->assertDontSeeText('Finish by 11:45 am');
    expect($visit->refresh()->work_running_since)->toBeNull();

    $this->travel(15)->minutes();
    $page->call('save')->assertHasErrors('management')->assertDontSeeText('I understand. Start work');
    expect($visit->refresh()->stage)->toBe(BookingStage::Confirmed)->and($visit->work_running_since)->toBeNull();
});

test('an early start still protects visits before the scheduled start time', function () {
    $visit = BookingRequest::factory()->create(['status' => 'paid', 'minutes' => 60, 'starts_at' => now()->addHours(3)]);
    BookingRequest::factory()->create(['status' => 'paid', 'minutes' => 60, 'starts_at' => now()->addMinutes(30)]);

    workPage($visit)->call('track', 'start')->assertSeeText('Finish by 11:30 am');
    expect($visit->refresh()->work_running_since)->toBeNull();
});

test('a calendar block never prevents pausing or finishing work', function () {
    $visit = timedAppointment();
    $page = workPage($visit)->call('track', 'start')->assertHasNoErrors();
    $this->travel(10)->minutes();
    DB::table('calendar_blocks')->insert([
        'first_date' => '2027-01-03', 'weekly' => false, 'start_minute' => 670, 'end_minute' => 700,
    ]);

    $page->call('track', 'pause')->assertHasNoErrors()->call('track', 'resume')->assertHasErrors('management')
        ->call('begin', 'finish')->call('save')->assertHasNoErrors();
    expect($visit->refresh()->worked_seconds)->toBe(600)->and($visit->stage)->toBe(BookingStage::AwaitingFinalPayment);
});

test('a late start shows the latest finish without changing the booked time or bill', function () {
    config(['services.google.routes_key' => 'test']);
    $point = ['type' => ['street_address']];
    Http::preventStrayRequests();
    Http::fake(['routes.googleapis.com/*' => Http::response([
        'routes' => [['duration' => '1200s']], 'geocodingResults' => ['origin' => $point, 'destination' => $point],
    ])]);
    $visit = timedAppointment();
    BookingRequest::factory()->create(['status' => 'paid', 'minutes' => 60, 'starts_at' => now()->addMinutes(90),
        'job' => ['address' => '2 Example Street, Geelong VIC']]);
    $this->travel(20)->minutes();

    $page = workPage($visit)->call('track', 'start')->assertHasNoErrors()
        ->assertSeeText('Finish by 12:10 pm')->assertSeeText('Your next visit is at 12:30 pm.')
        ->assertSeeText('Allow 20 min for travel.')->assertSeeText('I understand. Start work');
    expect($visit->refresh()->work_running_since)->toBeNull();
    $this->travel(2)->minutes();
    $page->call('save')->assertHasNoErrors()->assertSeeText('Work timer');
    $this->travel(10)->minutes();
    workPage($visit)->assertSeeText('Finish by 12:10 pm')->assertSeeText('00:10:00')
        ->call('track', 'pause')->assertDontSeeText('Finish by');
    expect($visit->refresh()->worked_seconds)->toBe(600)
        ->and($visit->minutes)->toBe(60)->and($visit->labour)->toBe(60)->and($visit->extra_minutes)->toBe(0);
    Http::assertSentCount(1);
});

test('resuming uses only the remaining work and respects a temporary hold at the same address', function () {
    $visit = timedAppointment();
    $page = workPage($visit)->call('track', 'start');
    $this->travel(40)->minutes();
    $page->call('track', 'pause');
    $this->travel(10)->minutes();
    $next = CarbonImmutable::now('Australia/Melbourne')->addMinutes(20);
    expect(app(BookingHolds::class)->reserve('customer', $next, 60, $visit->job['address'], false))->toBeInt();

    $page->call('track', 'resume')->assertHasNoErrors()->assertDontSeeText('Finish by')
        ->call('track', 'pause');
    $this->travel(1)->second();
    $page->call('track', 'resume')->assertSeeText('Finish by 12:10 pm')->assertSeeText('held for 12:10 pm')
        ->assertSeeText('Both visits are at the same address.')->assertSeeText('I understand. Resume work');
    expect($visit->refresh()->worked_seconds)->toBe(2400)->and($visit->work_running_since)->toBeNull();
    $page->call('save')->assertHasNoErrors();
    expect($visit->refresh()->stage)->toBe(BookingStage::WorkInProgress);
});

test('the work timer and extensions protect preparation for an urgent visit even at the same address', function () {
    $visit = timedAppointment();
    BookingRequest::factory()->create(['status' => 'paid', 'minutes' => 60, 'approved_at' => now(),
        'starts_at' => now()->addMinutes(90)]);
    $this->travel(5)->minutes();
    workPage($visit)->call('track', 'start')->assertSeeText('Finish by 12:00 pm')
        ->assertSeeText('Allow 30 minutes to get ready')->call('save')->assertHasNoErrors()
        ->call('begin', 'extend')->set('extraMinutes', 5)->set('customerApproved', true)->call('save')
        ->assertHasErrors('schedule');
    expect($visit->refresh()->extra_minutes)->toBe(0);
});

test('an existing tight schedule warns when preparation and driving cannot fit after a break', function () {
    config(['services.google.routes_key' => null]);
    $visit = timedAppointment();
    BookingRequest::factory()->create(['status' => 'paid', 'minutes' => 60, 'starts_at' => now()->addHours(3),
        'job' => ['address' => 'Other street']]);
    DB::table('calendar_blocks')->insert([
        'first_date' => '2027-01-03', 'weekly' => false, 'start_minute' => 795, 'end_minute' => 825,
    ]);
    $this->travel(16)->minutes();

    workPage($visit)->call('track', 'start')->assertHasErrors('management')
        ->assertSeeText('Allowing 60 minutes.')->assertSeeText('Allow 30 minutes to get ready');
    expect($visit->refresh()->work_running_since)->toBeNull();
});

test('a late start warns when blocked time or closing comes first', function (bool $block, string $warning) {
    $visit = timedAppointment();
    if ($block) {
        DB::table('calendar_blocks')->insert([
            'first_date' => '2027-01-03', 'weekly' => false, 'start_minute' => 735, 'end_minute' => 765,
        ]);
    }
    $this->travel($block ? 20 : 370)->minutes();

    workPage($visit)->call('track', 'start')->assertSeeText($warning);
})->with(['block' => [true, 'Finish by 12:15 pm'], 'closing' => [false, 'Finish by 6:00 pm']]);

test('a missed departure prevents the timer from starting', function () {
    $visit = timedAppointment();
    BookingRequest::factory()->create(['status' => 'paid', 'minutes' => 60, 'starts_at' => now()->addHours(1)]);
    $this->travel(61)->minutes();

    workPage($visit)->call('track', 'start')->assertHasErrors('management')->assertSeeText('12:00 pm');
    expect($visit->refresh()->work_running_since)->toBeNull();
});

test('an approved extension is blocked until the next visit leaves enough driving time', function (bool $online, int $late) {
    config(['services.google.routes_key' => 'test']);
    $point = ['type' => ['street_address']];
    Http::preventStrayRequests();
    Http::fake(['routes.googleapis.com/*' => $online
        ? Http::response(['routes' => [['duration' => '1200s']], 'geocodingResults' => ['origin' => $point, 'destination' => $point]])
        : Http::response([], 503)]);
    $visit = timedAppointment();
    $next = BookingRequest::factory()->create(['status' => 'paid', 'minutes' => 60, 'starts_at' => now()->addMinutes(90),
        'job' => ['address' => '2 Example Street, Geelong VIC']]);
    $form = workPage($visit)->call('track', 'start');
    if (! $online) {
        $form->assertSeeText('Finish by 11:30 am')->call('save')->assertHasNoErrors();
    }
    $this->travel(60)->minutes();

    $form->call('begin', 'extend')->set('extraMinutes', 30)
        ->assertSeeText('12:30 pm')->assertSeeText($late.' minutes late')
        ->assertDontSee('wire:model="override"', false)
        ->set('customerApproved', true)->call('save')->assertHasErrors('schedule')
        ->call('save')->assertHasErrors('schedule');
    if (! $online) {
        $form->assertSeeText('Travel time unavailable');
    }
    expect($visit->refresh()->extra_minutes)->toBe(0);

    expect($next->refresh()->starts_at->equalTo(now()->addMinutes(30)))->toBeTrue();
    $next->update(['starts_at' => now()->addMinutes(30 + $late)]);
    $form->set('customerApproved', false)->call('save')->assertHasErrors('customerApproved')
        ->set('customerApproved', true)->call('save')->assertHasNoErrors();
    expect($visit->refresh()->extra_minutes)->toBe(30)
        ->and($visit->activity[1]['message'])->toBe('Customer approved 30 extra minutes.');
})->with(['20 minute drive' => [true, 20], 'one hour fallback' => [false, 60]]);

test('extra work cannot push the drive to the next visit into a calendar block', function () {
    config(['services.google.routes_key' => null]);
    $visit = timedAppointment();
    $form = workPage($visit)->call('track', 'start')->assertHasNoErrors();
    $next = BookingRequest::factory()->create(['status' => 'paid', 'minutes' => 60, 'starts_at' => now()->addHours(3),
        'job' => ['address' => '2 Example Street, Geelong VIC']]);
    DB::table('calendar_blocks')->insert([
        'first_date' => '2027-01-03', 'weekly' => false, 'start_minute' => 795, 'end_minute' => 825,
    ]);

    $form->call('begin', 'extend')
        ->set('extraMinutes', 30)->assertSeeText('75 minutes late')
        ->set('customerApproved', true)->call('save')->assertHasErrors('schedule');
    expect($visit->refresh()->extra_minutes)->toBe(0);
    $form->set('extraMinutes', 15)->call('save')->assertHasErrors('schedule');
    $next->update(['starts_at' => now()->addMinutes(255)]);
    $form->call('save')->assertHasNoErrors();
    expect($visit->refresh()->extra_minutes)->toBe(15);
});

test('a changed booking or extension is checked again and the exact available time is allowed', function () {
    $visit = timedAppointment();
    $next = BookingRequest::factory()->create(['status' => 'paid', 'minutes' => 60, 'starts_at' => now()->addMinutes(80)]);
    $form = workPage($visit)->call('track', 'start')->call('begin', 'extend')
        ->set('extraMinutes', 30)->set('customerApproved', true)->call('save')
        ->assertHasErrors('schedule')->assertSeeText('10 minutes late');

    $next->update(['starts_at' => now()->addMinutes(75)]);
    $form->call('save')->assertHasErrors('schedule')->assertSeeText('15 minutes late')
        ->set('extraMinutes', 25)->call('save')->assertHasErrors('schedule')
        ->assertSeeText('10 minutes late')->set('extraMinutes', 15)->call('save')->assertHasNoErrors();
    expect($visit->refresh()->extra_minutes)->toBe(15)
        ->and($visit->activity[1]['message'])->toBe('Customer approved 15 extra minutes.');
});

test('an extension accounts for a paused timer and time spent waiting for approval without billing the gap', function () {
    $visit = timedAppointment();
    BookingRequest::factory()->create(['status' => 'paid', 'minutes' => 60, 'starts_at' => now()->addMinutes(90)]);
    $form = workPage($visit)->call('track', 'start');
    $this->travel(50)->minutes();
    $form->call('track', 'pause');
    $this->travel(25)->minutes();
    $form->call('begin', 'extend')->set('extraMinutes', 10)->set('customerApproved', true)
        ->call('save')->assertHasErrors('schedule')->assertSeeText('5 minutes late')
        ->set('extraMinutes', 5)->call('save')->assertHasNoErrors();
    expect($visit->refresh()->stage)->toBe(BookingStage::OnHold)
        ->and($visit->worked_seconds)->toBe(3000)->and($visit->extra_minutes)->toBe(5);
});

test('a new payment hold after preview blocks an extension until the payment window expires', function () {
    $visit = timedAppointment();
    $form = workPage($visit)->call('track', 'start')->call('begin', 'extend')
        ->set('extraMinutes', 31)->set('customerApproved', true)->assertHasNoErrors();
    BookingRequest::factory()->pendingPayId()->create(['starts_at' => now()->addMinutes(90)]);

    $this->travel(29)->minutes();
    $form->call('save')->assertHasErrors('schedule')
        ->assertSeeText('The next time held')->assertSeeText('1 minute late');
    expect($visit->refresh()->extra_minutes)->toBe(0);

    $this->travel(1)->minute();
    $form->call('save')->assertHasNoErrors();
    expect($visit->refresh()->extra_minutes)->toBe(31);
});

test('the customer’s temporary hold protects the visit until the fifteenth minute', function () {
    $visit = timedAppointment();
    $form = workPage($visit)->call('track', 'start')->call('begin', 'extend');
    $next = CarbonImmutable::now('Australia/Melbourne')->addMinutes(90);
    expect(app(BookingHolds::class)->reserve('customer', $next, 60, $visit->job['address'], false))->toBeInt();
    $this->travel(14)->minutes();
    $form->set('extraMinutes', 31)->set('customerApproved', true)->call('save')
        ->assertHasErrors('schedule')->assertSeeText('The next time held');
    expect($visit->refresh()->extra_minutes)->toBe(0);
    $this->travel(1)->minute();
    $form->call('save')->assertHasNoErrors();
    expect($visit->refresh()->extra_minutes)->toBe(31);
});

test('an uncleared Stripe deposit stops blocking extra work at the 30 minute deadline', function (string $status) {
    config(['services.stripe.secret' => 'sk_test_example']);
    $visit = timedAppointment();
    $form = workPage($visit)->call('track', 'start')->call('begin', 'extend');
    $next = BookingRequest::factory()->create([
        'starts_at' => now()->addMinutes(90), 'minutes' => 60, 'status' => 'pending',
        'payment_method' => 'stripe', 'checkout_id' => 'cs_test_held', 'payment_due_at' => now()->addMinutes(30),
    ]);
    $this->mock(SessionService::class)->shouldReceive('retrieve')->once()->andReturn(Session::constructFrom([
        'id' => 'cs_test_held', 'mode' => 'payment', 'client_reference_id' => $next->reference,
        'currency' => 'aud', 'amount_total' => 2000, 'livemode' => false,
        'status' => $status, 'payment_status' => 'unpaid',
    ]));

    $this->travel(29)->minutes();
    $form->set('extraMinutes', 31)->set('customerApproved', true)->call('save')->assertHasErrors('schedule');
    $this->travel(1)->minute();
    $form->call('save')->assertHasNoErrors();
    expect($visit->refresh()->extra_minutes)->toBe(31)
        ->and($next->refresh()->stage)->toBe(BookingStage::Expired)
        ->and($next->deposit_check_pending)->toBe($status !== 'expired');
})->with(['expired', 'open', 'complete']);

test('offering a replacement protects the original appointment until the customer accepts', function () {
    Notification::fake();
    $admin = auth()->user();
    $customer = User::factory()->create();
    $visit = timedAppointment();
    $next = BookingRequest::factory()->create([
        'user_id' => $customer->id, 'starts_at' => now()->addMinutes(90), 'minutes' => 60,
        'labour' => 60, 'travel_fee' => 0, 'status' => 'paid',
    ]);
    $form = workPage($visit)->call('track', 'start')->call('begin', 'extend')
        ->set('extraMinutes', 31)->set('customerApproved', true);
    workPage($next)->call('begin', 'move')->set('visit', '2027-01-03T15:00')
        ->set('message', 'Would 3 pm suit you?')->call('save')->assertHasNoErrors();
    $form->call('save')->assertHasErrors('schedule');
    expect($visit->refresh()->extra_minutes)->toBe(0);

    $this->actingAs($customer);
    Livewire::test(BookingResponse::class, ['booking' => $next->refresh()])->call('respond', 'accept')->assertHasNoErrors();
    $this->actingAs($admin);
    $form->call('save')->assertHasNoErrors();
    expect($visit->refresh()->extra_minutes)->toBe(31);
});

test('extra time cannot take a calendar block or run past closing', function () {
    $visit = timedAppointment();
    $form = workPage($visit)->call('track', 'start')->call('begin', 'extend')
        ->set('extraMinutes', 361)->set('customerApproved', true)->call('save')->assertHasErrors('schedule');
    DB::table('calendar_blocks')->insert([
        'first_date' => '2027-01-03', 'last_date' => '2027-01-03', 'weekly' => false,
        'start_minute' => 750, 'end_minute' => 780,
    ]);
    $form->set('extraMinutes', 31)->call('save')->assertHasErrors('schedule');
    $form->set('extraMinutes', 30)->call('save')->assertHasNoErrors();
    expect($visit->refresh()->extra_minutes)->toBe(30);
});

test('a no show needs a private reason and cannot be recorded before the appointment', function () {
    Notification::fake();
    $booking = timedAppointment();
    $booking->update(['starts_at' => now()->addMinutes(15)]);
    workPage($booking)->assertDontSeeText('Record a no show')->call('begin', 'noShow')->assertHasErrors('management');
    $this->travel(15)->minutes();
    workPage($booking)->call('begin', 'noShow')->call('save')->assertHasErrors('reason')->assertNotDispatched('work-updated')
        ->set('reason', 'No response at the door')->call('save')->assertHasNoErrors()->assertDispatched('work-updated')->assertSeeText('No show');
    expect($booking->refresh()->stage)->toBe(BookingStage::NoShow)->and($booking->status)->toBe('paid')
        ->and($booking->refund_amount)->toBeNull()->and($booking->worked_seconds)->toBe(0);
    expect($booking->activity[0]['message'])->toBe('No response at the door');

    Notification::assertSentOnDemandOnce(BookingDecision::class);
    Notification::assertSentOnDemand(BookingDecision::class, function (BookingDecision $notice, array $channels, object $recipient) use ($booking): bool {
        $mail = $notice->toMail($recipient);
        expect($mail->actionUrl)->toBe(route('contact'));
        expect((string) $mail->render())->toContain($booking->customerReference(), '3 January 2027', '11:15 am',
            'We missed you', '$20 deposit', 'nothing more to pay', 'Contact us')
            ->not->toContain('No response at the door');

        return $channels === ['mail'] && $recipient->routes['mail'] === $booking->details['email']
            && $notice->shouldSend($recipient, 'mail');
    });
    auth()->logout();
    $this->get(route('contact'))->assertOk();
});

test('a missed visit can be closed without an email address', function () {
    Notification::fake();
    $booking = timedAppointment();
    $booking->update(['details' => [...$booking->details, 'email' => '']]);

    workPage($booking)->call('begin', 'noShow')->set('reason', 'Nobody home')->call('save')->assertHasNoErrors();

    expect($booking->refresh()->stage)->toBe(BookingStage::NoShow);
    Notification::assertNothingSent();
});

test('recording a no show moves the visit to both histories with only the deposit retained', function () {
    $customer = User::factory()->create();
    $booking = timedAppointment();
    $booking->update(['user_id' => $customer->id]);

    workPage($booking)->call('begin', 'noShow')->set('reason', 'No reply at the door')->call('save')
        ->assertHasNoErrors()->assertSeeTextInOrder(['Deposit retained', '$20', 'No balance due'])
        ->assertDontSeeText(['Estimated balance', 'Estimated total', 'Record a no show']);

    Livewire::test(AdministrationBookings::class)
        ->set('tab', 'active')->assertDontSeeText($booking->customerReference())
        ->set('tab', 'history')->assertSeeTextInOrder([$booking->customerReference(), 'Deposit retained', '$20', 'No balance due']);

    $this->actingAs($customer)->get(route('dashboard'))->assertOk()
        ->assertSeeTextInOrder(['Booking history', $booking->customerReference(), 'No show', '$20 deposit', 'nothing more to pay'])
        ->assertDontSeeText(['Active bookings', 'Estimated total', 'No reply at the door']);
    $this->get(route('booking', ['reference' => $booking->reference]))->assertOk()
        ->assertSeeTextInOrder(['No show', 'Deposit retained', '$20', 'No balance due'])
        ->assertDontSeeText(['Estimated total', 'Estimated balance', 'No reply at the door']);
});

test('only an administrator with a current paid visit can start or change a timer', function () {
    $booking = timedAppointment();
    $stale = workPage($booking);
    workPage($booking)->call('track', 'start')->assertHasNoErrors();
    $stale->call('track', 'pause')->assertHasErrors('management');
    workPage($booking)->call('track', 'finish')->assertForbidden();
    workPage($booking)->call('track', 'start')->assertHasErrors('management');
    expect($booking->refresh()->stage)->toBe(BookingStage::WorkInProgress);

    $this->actingAs(User::factory()->create());
    workPage($booking)->assertForbidden();
});

test('unpaid and future day visits cannot start a timer', function (string $status, int $days) {
    $booking = BookingRequest::factory()->create(['starts_at' => now()->addDays($days), 'status' => $status, 'minutes' => 60]);
    workPage($booking)->assertDontSeeText('Start work')->call('track', 'start')->assertHasErrors('management');

    expect($booking->refresh()->work_running_since)->toBeNull();
})->with(['unpaid' => ['pending', 0], 'tomorrow' => ['paid', 1]]);
