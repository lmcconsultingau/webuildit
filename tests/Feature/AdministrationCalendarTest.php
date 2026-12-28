<?php

use App\Actions\BookingHolds;
use App\Actions\BookingSchedule;
use App\Livewire\AdministrationCalendar;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\AdministrationSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->monday = CarbonImmutable::parse('2027-01-11 08:00', 'Australia/Melbourne');
    $this->travelTo($this->monday);
    Notification::fake();
    Http::preventStrayRequests();
    config(['services.google.routes_key' => null]);
    $this->seed(AdministrationSeeder::class);
    $this->admin = User::factory()->create()->assignRole('administrator');
    $this->actingAs($this->admin);
});

test('calendar navigation and actions require a verified administrator', function () {
    $route = route('administration.calendar');
    $this->get($route)->assertOk()->assertSeeText('Working hours');
    $calendar = Livewire::test(AdministrationCalendar::class)->assertSet('mode', 'week')
        ->assertSeeText('11 Jan to 17 Jan 2027')->call('move', 1)->assertSet('date', '2027-01-18')
        ->call('switchView', 'month', '2027-01-31')->assertNoJs()->call('move', 1)->assertSet('date', '2027-02-28')
        ->call('switchView', 'day')->assertNoJs()->call('move', 0)->assertSeeText('Monday 11 Jan 2027');
    $this->admin->removeRole('administrator');
    $calendar->call('saveHours')->assertForbidden();
    $this->get($route)->assertForbidden();
    $this->actingAs(User::factory()->unverified()->create()->assignRole('administrator'))
        ->get($route)->assertRedirect(route('verification.notice'));
    auth()->logout();
    $this->get($route)->assertRedirect(route('login'));
});

test('list and week views share the selected week and navigate seven days at a time', function () {
    Livewire::test(AdministrationCalendar::class)
        ->call('switchView', 'day', '2027-01-13')
        ->assertSeeHtml('id="calendar-period" tabindex="-1"')
        ->assertJs("document.getElementById('calendar-period')?.focus()")
        ->call('switchView', 'list')->assertSet('mode', 'list')
        ->assertSeeText('11 Jan to 17 Jan 2027')->assertSee('Next week')
        ->call('move', 1)->assertSeeText('18 Jan to 24 Jan 2027')
        ->call('switchView', 'week')->assertSeeText('18 Jan to 24 Jan 2027')
        ->call('switchView', 'list')->call('move', -1)->assertSet('date', '2027-01-13');
});

test('the calendar shows active reservations, proposals, visits and completed work with quick details', function () {
    $visit = BookingRequest::factory()->create(['starts_at' => $this->monday->addHour()->utc(), 'minutes' => 90, 'status' => 'paid']);
    $visit->replacement_at = $this->monday->addDay()->utc();
    $visit->response_due_at = now()->addHour();
    $visit->save();
    BookingRequest::factory()->create(['starts_at' => $this->monday->addHours(4)->utc(), 'minutes' => 60,
        'status' => 'pending', 'payment_due_at' => now()->addMinutes(30)]);
    BookingRequest::factory()->create(['starts_at' => $this->monday->addHours(6)->utc(), 'minutes' => 60,
        'stage' => BookingStage::Completed, 'final_paid_at' => now(), 'status' => 'paid']);
    BookingRequest::factory()->create(['starts_at' => $this->monday->addHours(8)->utc(), 'minutes' => 60,
        'stage' => BookingStage::Cancelled, 'status' => 'paid']);
    $page = Livewire::test(AdministrationCalendar::class)
        ->assertSeeText($visit->details['firstName'])->assertSeeText('Proposed time')->assertSeeText('Awaiting deposit')
        ->assertSeeText('Completed')->assertDontSeeText('Cancelled')
        ->call('showVisit', $visit->id)->assertSeeText('Get directions')->assertSeeText('Deposit paid')
        ->assertSeeText('1 hour 30 minutes')->assertSeeText('A dining table')->assertSee(route('administration.bookings.show', $visit))
        ->call('showVisit', $visit->id, true)->assertSeeText('Tuesday 12 January 2027')->assertSeeText('8:00 am to 9:30 am');
    $this->travel(61)->minutes();
    $page->call('checkReservations')->assertDontSeeText('Awaiting deposit')->assertDontSeeText('Proposed time · 8:00 am');
    Notification::assertNothingSent();
});

test('the calendar and visit details follow a late start, approved time and a pause', function () {
    $start = $this->monday->setTime(10, 0);
    $this->travelTo($start->addMinutes(40));
    $visit = BookingRequest::factory()->create([
        'starts_at' => $start->utc(), 'minutes' => 60, 'extra_minutes' => 30,
        'stage' => BookingStage::WorkInProgress, 'status' => 'paid',
        'work_running_since' => $start->addMinutes(20)->utc(),
    ]);

    $calendar = Livewire::test(AdministrationCalendar::class)
        ->assertSeeText('10:00 am to 11:50 am')
        ->call('showVisit', $visit->id)->assertDontSeeText('10:00 am to 11:30 am');

    $visit->forceFill(['stage' => BookingStage::OnHold, 'worked_seconds' => 1200, 'work_running_since' => null])->save();
    $this->travel(15)->minutes();
    $calendar->call('checkReservations')->assertSeeText('10:00 am to 12:05 pm');
    $this->travel(5)->minutes();
    $calendar->call('checkReservations')->assertSeeText('10:00 am to 12:10 pm');

    $visit->forceFill(['stage' => BookingStage::WorkInProgress, 'work_running_since' => now()])->save();
    $this->travel(10)->minutes();
    $calendar->call('checkReservations')->assertSeeText('10:00 am to 12:10 pm');
    expect($visit->refresh()->starts_at->eq($start))->toBeTrue()
        ->and($visit->minutes)->toBe(60)->and($visit->extra_minutes)->toBe(30);
});

test('the calendar keeps the actual finish and travel times when the balance is paid', function () {
    $this->travelTo($this->monday->setTime(11, 50));
    $visit = BookingRequest::factory()->create([
        'starts_at' => $this->monday->setTime(10, 0)->utc(), 'minutes' => 60, 'extra_minutes' => 30,
        'stage' => BookingStage::AwaitingFinalPayment, 'status' => 'paid', 'work_finished_at' => now(),
    ]);
    BookingRequest::factory()->create([
        'starts_at' => $this->monday->setTime(13, 0)->utc(), 'minutes' => 60, 'status' => 'paid',
        'job' => ['address' => '2 Example Street, Geelong VIC'],
    ]);

    $calendar = Livewire::test(AdministrationCalendar::class)
        ->assertSeeTextInOrder(['10:00 am to 11:50 am', '11:50 am to 12:50 pm', 'Travel · 60 min'])
        ->call('showVisit', $visit->id)->assertDontSeeText('10:00 am to 11:30 am');
    $this->travel(5)->minutes();
    $visit->update(['stage' => BookingStage::Completed, 'final_paid_at' => now()]);
    $calendar->call('checkReservations')->assertSeeTextInOrder(['10:00 am to 11:50 am', 'Completed', '11:50 am to 12:50 pm'])
        ->assertDontSeeText('10:00 am to 11:55 am');
});

test('a visit finished before its scheduled start shows the finish and releases the original slot', function () {
    $this->travelTo($this->monday->setTime(9, 15));
    $start = $this->monday->setTime(11, 0);
    $visit = BookingRequest::factory()->create([
        'starts_at' => $start->utc(), 'minutes' => 60, 'status' => 'paid',
        'stage' => BookingStage::AwaitingFinalPayment, 'work_finished_at' => now(),
    ]);

    Livewire::test(AdministrationCalendar::class)->assertSeeText('Finished at 9:15 am')
        ->call('showVisit', $visit->id)->assertDontSeeText('11:00 am to 9:15 am');
    $holds = app(BookingHolds::class);
    expect($holds->scheduleWarnings($this->monday->setTime(9, 30), 60, '2 Example Street, Geelong VIC'))
        ->toBe(['There isn’t enough time to prepare and travel.'])
        ->and($holds->scheduleWarnings($start, 60, '2 Example Street, Geelong VIC'))->toBeEmpty();
});

test('starting work early keeps the reserved finish time', function () {
    BookingRequest::factory()->create([
        'starts_at' => $this->monday->addMinutes(30)->utc(), 'minutes' => 60, 'extra_minutes' => 15,
        'stage' => BookingStage::WorkInProgress, 'status' => 'paid', 'work_running_since' => now(),
    ]);

    Livewire::test(AdministrationCalendar::class)->assertSeeText('8:30 am to 9:45 am');
});

test('the travel block starts in the displayed finish minute when the timer starts between minutes', function () {
    $this->travelTo($this->monday->addMinutes(10)->addSeconds(30));
    BookingRequest::factory()->create([
        'starts_at' => $this->monday->utc(), 'minutes' => 60, 'stage' => BookingStage::WorkInProgress,
        'status' => 'paid', 'work_running_since' => now(),
    ]);
    BookingRequest::factory()->create([
        'starts_at' => $this->monday->addHours(3)->utc(), 'minutes' => 60, 'status' => 'paid',
        'job' => ['address' => '2 Example Street, Geelong VIC'],
    ]);

    Livewire::test(AdministrationCalendar::class)->assertSeeTextInOrder([
        '8:00 am to 9:10 am', '9:10 am to 10:10 am', 'Travel · 60 min',
    ]);
});

test('the calendar releases temporary holds without revealing the entered address', function () {
    app(BookingHolds::class)->reserve('sample', $this->monday->addHours(2), 60, 'Private draft address', false);
    $calendar = Livewire::test(AdministrationCalendar::class)->assertSeeText('Temporary hold')->assertDontSee('Private draft address');
    $this->travel(16)->minutes();
    $calendar->call('checkReservations')->assertDontSeeText('Temporary hold');
});

test('day and week show journey times between jobs with a one hour fallback and month skips route requests', function (bool $online) {
    config(['services.google.routes_key' => 'test']);
    $point = ['type' => ['street_address']];
    Http::fake(['routes.googleapis.com/*' => $online
        ? Http::response(['routes' => [['duration' => '1200s']], 'geocodingResults' => ['origin' => $point, 'destination' => $point]])
        : Http::response([], 503)]);
    foreach ([1, 4] as $number) {
        BookingRequest::factory()->create(['status' => 'paid', 'minutes' => 60,
            'starts_at' => $this->monday->addHours($number)->utc(),
            'job' => ['address' => $number.' Example Street']]);
    }
    $label = $online ? 'Travel · 20 min' : 'Travel · 60 min';
    $page = Livewire::test(AdministrationCalendar::class)->assertSeeText($label);
    Http::assertSentCount(1);
    $page->call('checkReservations')->call('switchView', 'month')->assertDontSeeText($label);
    Http::assertSentCount(1);
    $page->call('switchView', 'day')->assertSeeText($label);
})->with([true, false]);

test('edited working hours and weekly blocks control bookings and private reasons stay encrypted', function () {
    $page = Livewire::test(AdministrationCalendar::class)->call('editHours')
        ->set('hours.1.starts', '09:30')->set('hours.1.ends', '16:00')->set('hours.2.open', false)
        ->call('saveHours')->assertHasNoErrors()
        ->call('newBlock')->set('starts', '12:00')->set('ends', '13:00')->set('weekly', true)
        ->set('reason', 'Private appointment')->call('saveBlock')->assertHasNoErrors()->assertSeeText('Private appointment');
    $row = DB::table('calendar_blocks')->sole();
    expect($row->reason)->not->toContain('Private appointment');
    $holds = app(BookingHolds::class);
    $next = $this->monday->addWeek();
    $times = $holds->available([
        'early' => $next, 'start' => $next->setTime(9, 30), 'before' => $next->setTime(11, 0),
        'overlap' => $next->setTime(11, 30), 'tooSoon' => $next->setTime(13, 0),
        'after' => $next->setTime(14, 30), 'late' => $next->setTime(15, 30),
    ], 60, 'Example', false);
    expect(array_keys($times))->toBe(['start', 'before', 'after'])
        ->and($holds->reserve('test', $next->setTime(12, 0), 60, 'Example', false))->toBeNull()
        ->and($holds->reserve('test', $next->addDay(), 60, 'Example', false))->toBeNull();
    $page->call('inspectBlock', $row->id)->assertSeeText('Remove weekly block')->call('removeBlock')
        ->assertHasNoErrors()->assertDontSeeText('Private appointment')
        ->assertSet('blockId', null)
        ->assertSeeHtmlInOrder(['role="status"', 'Time block removed.']);
    expect($holds->reserve('test', $next->setTime(12, 0), 60, 'Example', false))->toBeInt();
});

test('a calendar block can move a drive but cannot take away the time needed to travel', function () {
    foreach ([9, 12] as $hour) {
        BookingRequest::factory()->create(['status' => 'paid', 'minutes' => 60,
            'starts_at' => $this->monday->setTime($hour, 0)->utc(), 'job' => ['address' => $hour.' Example Street']]);
    }

    $page = Livewire::test(AdministrationCalendar::class)->call('newBlock')
        ->set('starts', '10:00')->set('ends', '10:30')->call('saveBlock')
        ->assertSeeTextInOrder(['11:00 am to 12:00 pm', 'Route unavailable']);
    $this->assertDatabaseCount('calendar_blocks', 1);

    $page->call('newBlock')->set('starts', '11:30')->set('ends', '11:45')->call('saveBlock')
        ->assertSeeText('This change conflicts with a booking or hold')->assertSeeText('Travel to');
    $this->assertDatabaseCount('calendar_blocks', 1);
});

test('a weekly block must preserve preparation and travel to the first advance booking', function () {
    $visit = BookingRequest::factory()->create(['status' => 'paid', 'minutes' => 60,
        'starts_at' => $this->monday->addWeek()->setTime(11, 30)->utc()]);

    $page = Livewire::test(AdministrationCalendar::class)->call('newBlock')->set('weekly', true)
        ->set('starts', '08:00')->set('ends', '10:01')->call('saveBlock')
        ->assertSeeText('This change conflicts with a booking or hold')->assertSeeText('Travel to '.$visit->customerReference());
    $this->assertDatabaseCount('calendar_blocks', 0);
    $page->set('ends', '10:00')->call('saveBlock')->assertHasNoErrors();
    $this->assertDatabaseCount('calendar_blocks', 1);
});

test('a new calendar block cannot take the preparation time for the first urgent visit', function () {
    BookingRequest::factory()->create(['status' => 'pending', 'minutes' => 60, 'approved_at' => now(),
        'payment_due_at' => now()->addMinutes(30), 'starts_at' => now()->addHours(2)]);
    Livewire::test(AdministrationCalendar::class)->call('newBlock')->set('starts', '08:30')->set('ends', '09:00')
        ->call('saveBlock')->assertSeeText('This change conflicts with a booking or hold');
    $this->assertDatabaseCount('calendar_blocks', 0);
});

test('a weekly block protects travel to a future temporary hold', function () {
    $day = $this->monday->addWeek();
    BookingRequest::factory()->create(['status' => 'paid', 'minutes' => 60, 'starts_at' => $day->utc()]);
    expect(app(BookingHolds::class)->reserve('next', $day->addHours(2), 60, 'Private draft address', false))->toBeInt();

    Livewire::test(AdministrationCalendar::class)->call('newBlock')->set('weekly', true)
        ->set('starts', '09:00')->set('ends', '09:30')->call('saveBlock')
        ->assertSeeText('Travel to Temporary hold')->assertDontSee('Private draft address');
    $this->assertDatabaseCount('calendar_blocks', 0);
});

test('a multi day block cannot cover an existing visit even on a repeat submission', function () {
    $visit = BookingRequest::factory()->create(['status' => 'paid', 'minutes' => 90, 'starts_at' => $this->monday->addDay()->utc()]);
    $page = Livewire::test(AdministrationCalendar::class)->call('newBlock')->set('wholeDay', true)
        ->set('lastDate', '2027-01-13')->call('saveBlock')->assertDontSeeText('Save anyway')->assertSeeText($visit->customerReference());
    $this->assertDatabaseCount('calendar_blocks', 0);
    $page->set('lastDate', '2027-01-14')->call('saveBlock')->call('saveBlock')->assertSeeText($visit->customerReference());
    $this->assertDatabaseCount('calendar_blocks', 0);
    $page->set('firstDate', '2027-01-13')->call('saveBlock')->assertHasNoErrors();
    $this->assertDatabaseCount('calendar_blocks', 1);
    $schedule = BookingSchedule::load($this->monday, $this->monday->addWeek());
    expect($schedule->allows($this->monday->addDays(3), 60))->toBeFalse()
        ->and($schedule->allows($this->monday->addDays(4), 60))->toBeTrue()
        ->and($visit->refresh()->stage)->toBe(BookingStage::Confirmed)
        ->and($visit->starts_at->equalTo($this->monday->addDay()))->toBeTrue();
    Notification::assertNothingSent();
});

test('working hours validate times and prevent closing a booked weekday', function () {
    BookingRequest::factory()->create(['status' => 'paid', 'minutes' => 60, 'starts_at' => $this->monday->addHour()->utc()]);
    $page = Livewire::test(AdministrationCalendar::class)->call('editHours')->set('hours.1.ends', '07:00')
        ->call('saveHours')->assertHasErrors('hours.1.ends')
        ->set('hours.1.ends', '18:00')->set('hours.1.open', false)->call('saveHours')->call('saveHours')
        ->assertSeeText('This change conflicts with a booking or hold')->assertDontSeeText('Save anyway');
    $this->assertDatabaseCount('working_hours', 0);
    $page->set('hours.1.open', true)->set('hours.2.open', false)->call('saveHours')->assertHasNoErrors()->call('newBlock')->set('ends', '07:00')
        ->call('saveBlock')->assertHasErrors('ends');
    expect(BookingSchedule::hours()[1]['open'])->toBeTrue()
        ->and(BookingSchedule::hours()[2]['open'])->toBeFalse();
});
