<?php

use App\Actions\BookingDeposit;
use App\Actions\BookingHolds;
use App\Actions\CustomerSearch;
use App\Actions\MaintainBookings;
use App\Livewire\AdministrationBookingDetails;
use App\Livewire\Booking;
use App\Livewire\BookingResponse;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\Enquiry;
use App\Models\EnquiryStage;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use App\Models\User;
use App\Notifications\BookingDecision;
use App\Notifications\BookingUpdate;
use App\Notifications\EnquiryReceived;
use Carbon\CarbonImmutable;
use Database\Seeders\AdministrationSeeder;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Stripe\Checkout\Session;
use Stripe\Collection as StripeCollection;
use Stripe\Exception\ApiConnectionException;
use Stripe\Refund;
use Stripe\Service\Checkout\SessionService;
use Stripe\Service\RefundService;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2027-01-03 00:00:00 UTC');
    Notification::fake();
    Http::preventStrayRequests();
    config(['services.google.routes_key' => null, 'app.owner.email' => 'alerts@example.com',
        'services.stripe.secret' => '']);
    $this->seed(AdministrationSeeder::class);
    $this->actingAs(User::factory()->create()->assignRole('administrator'));
});

function manageVisit(BookingRequest $visit, string $action): Testable
{
    return Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit->fresh()])->call('begin', $action);
}

function paidAppointment(string $method = 'payid'): BookingRequest
{
    return BookingRequest::factory()->create(['starts_at' => now()->addDays(3), 'status' => 'paid', 'minutes' => 90,
        'labour' => 85, 'travel_fee' => 15, 'payment_method' => $method]);
}

function visitAvailable(CarbonImmutable $date): bool
{
    return app(BookingHolds::class)->available(['visit' => $date->timezone('Australia/Melbourne')], 60, 'Geelong', false) !== [];
}

test('the offer announces the complete estimate once both prices are available', function () {
    $form = manageVisit(BookingRequest::factory()->create(), 'approve');
    $estimate = fn () => HTMLDocument::createFromString($form->html(), LIBXML_NOERROR)
        ->querySelector('form p[role="status"][aria-atomic="true"]');

    expect(trim($estimate()->textContent))->toBeEmpty();
    $form->set('travel', 0);
    expect(trim($estimate()->textContent))->toBe('Estimated total $60');
    $form->set('minutes', 90);
    expect(trim($estimate()->textContent))->toBe('Estimated total $85');
});

test('sending an offer reserves the time and accepting converts it to a single deposit window', function () {
    $this->fakeStripeCheckout();
    $visit = BookingRequest::factory()->create();
    manageVisit($visit, 'approve')->set('visit', '2027-01-06T11:00')
        ->set('minutes', 120)->assertSet('labour', 110)->set('labour', 90)->set('travel', 15)
        ->call('save')->assertHasNoErrors()->assertRedirect();
    $visit->refresh();
    expect($visit->stage)->toBe(BookingStage::AwaitingCustomerResponse)
        ->and($visit->response_due_at->equalTo(now()->addDay()))->toBeTrue()
        ->and($visit->payment_due_at)->toBeNull()->and($visit->labour)->toBe(90)
        ->and(visitAvailable($visit->starts_at))->toBeFalse();
    Notification::assertSentOnDemand(BookingDecision::class, fn ($mail) => str_contains($mail->message, '$105'));

    auth()->logout();
    $this->get($visit->accessUrl())->assertRedirect();
    $this->travel(2)->hours();
    Livewire::test(Booking::class, ['reference' => $visit->reference])->assertSee('Confirm booking')
        ->call('confirmVisit', $visit->offerVersion())->assertHasNoErrors()->assertRedirect();

    expect($visit->refresh()->status)->toBe('pending')->and($visit->response_due_at)->toBeNull()
        ->and($visit->payment_due_at->equalTo(now()->addMinutes(30)))->toBeTrue()
        ->and(visitAvailable($visit->starts_at))->toBeFalse();
});

test('short notice offers expire two hours before the visit and can be reopened', function () {
    $visit = BookingRequest::factory()->create(['travel_fee' => 0]);
    manageVisit($visit, 'approve')->set('visit', '2027-01-03T15:00')->call('save')->assertHasNoErrors();
    expect($visit->refresh()->response_due_at->equalTo(now()->addHours(2)))->toBeTrue();
    $this->travel(2)->hours();
    expect($visit->canConfirm())->toBeFalse()->and(visitAvailable($visit->starts_at))->toBeTrue();
    app(MaintainBookings::class)();
    expect($visit->refresh()->stage)->toBe(BookingStage::Expired);
    manageVisit($visit, 'reopen')->call('save')->assertHasNoErrors();
    expect($visit->refresh()->stage)->toBe(BookingStage::AwaitingReview);
    manageVisit($visit, 'approve')->call('save')->assertHasErrors('deadline')
        ->set('deadline', '2027-01-03T13:30')->call('save')->assertHasErrors('schedule')
        ->assertSeeText('Allowing 60 minutes.')->set('visit', '2027-01-03T15:30')->call('save')->assertHasNoErrors();
});

test('urgent offers allow the whole payment window then preparation and a drive from base', function () {
    config(['services.google.routes_key' => 'test', 'services.google.booking_base' => 'Private base']);
    $point = ['type' => ['street_address']];
    Http::fake(['routes.googleapis.com/*' => Http::response([
        'routes' => [['duration' => '1200s']], 'geocodingResults' => ['origin' => $point, 'destination' => $point],
    ])]);
    $visit = BookingRequest::factory()->create(['travel_fee' => 0]);
    $form = manageVisit($visit, 'approve')->set('visit', '2027-01-03T14:00')
        ->set('deadline', '2027-01-03T12:41')->call('save')->assertHasErrors('deadline')
        ->assertSeeText('12:40 pm')->assertDontSee('Private base');
    Notification::assertNothingSent();
    Http::assertSent(fn ($request) => $request['origin']['address'] === 'Private base');
    $form->set('deadline', '2027-01-03T12:40')->call('save')->assertHasNoErrors();
    $start = $visit->refresh()->starts_at;
    expect(visitAvailable($start->subMinutes(110)))->toBeTrue()
        ->and(visitAvailable($start->subMinutes(109)))->toBeFalse();
});

test('preparation must fit after the previous job and outside blocked time even at the same address', function () {
    $visit = BookingRequest::factory()->create(['travel_fee' => 0]);
    BookingRequest::factory()->create(['starts_at' => now()->addHour(), 'minutes' => 75, 'status' => 'paid']);
    $form = manageVisit($visit, 'approve')->set('visit', '2027-01-03T13:30')
        ->set('deadline', '2027-01-03T12:00')->call('save')->assertHasErrors('schedule')
        ->assertSeeText('Allow 30 minutes to get ready');
    DB::table('calendar_blocks')->insert([
        'first_date' => '2027-01-03', 'weekly' => false, 'start_minute' => 810, 'end_minute' => 825,
    ]);
    $form->set('visit', '2027-01-03T14:00')->call('save')->assertHasErrors('schedule')
        ->set('visit', '2027-01-03T14:15')->call('save')->assertHasNoErrors();
});

test('an expired offer cannot be reopened from an old tab once its quote has another booking', function () {
    $quote = QuoteRequest::factory()->create(['stage' => QuoteStage::Accepted, 'expires_at' => now()->addDay()]);
    $original = BookingRequest::factory()->create([
        'stage' => BookingStage::Expired, 'job' => [...$quote->job, 'quote' => $quote->customerReference()],
    ]);
    $quote->booking()->associate($original)->save();
    $tab = manageVisit($original, 'reopen')->assertHasNoErrors()->assertSeeText('Reopen request');

    $replacement = BookingRequest::factory()->create(['status' => 'pending']);
    $quote->booking()->associate($replacement)->save();
    $tab->call('save')->assertHasErrors('management');
    manageVisit($original, 'reopen')->assertHasErrors('management');
    $this->get(route('administration.bookings.show', $original))->assertOk()
        ->assertSeeText('Expired')->assertDontSeeText('Reopen request');
    expect($original->refresh()->stage)->toBe(BookingStage::Expired)
        ->and($quote->refresh()->booking_request_id)->toBe($replacement->id);
    Notification::assertNothingSent();
});

test('a conflicting offer is blocked and a stale decision cannot replace a valid offer', function () {
    paidAppointment();
    $visit = BookingRequest::factory()->create(['travel_fee' => 0]);
    $stale = manageVisit($visit, 'ask')->set('message', 'How many boxes?');
    manageVisit($visit, 'approve')->set('visit', '2027-01-06T12:00')->call('save')->assertHasErrors('schedule')
        ->assertDontSee('wire:model="override"', false)->call('save')->assertHasErrors('schedule')
        ->set('visit', '2027-01-06T13:00')->call('save')->assertHasNoErrors();
    $stale->call('save')->assertHasErrors('management');
    expect($visit->refresh()->response_type)->toBe('offer');
});

test('a private reply adds product links and photos to the original job and returns it for review', function () {
    $this->travelBack();
    $this->freezeTime();
    Storage::fake('local');
    $visit = BookingRequest::factory()->create(['starts_at' => now('Australia/Melbourne')->addDays(3)->setTime(12, 0)->utc(), 'minutes' => 60]);
    manageVisit($visit, 'ask')->set('message', 'Please send a photo.')->call('save')->assertHasNoErrors();
    expect(visitAvailable($visit->starts_at))->toBeTrue();
    $visit->refresh();
    Livewire::test(BookingResponse::class, ['booking' => $visit])->assertForbidden();
    auth()->logout();
    $this->get($visit->accessUrl())->assertRedirect();
    $this->get(route('bookings.show', $visit->reference))->assertOk()->assertSeeText('Please send a photo.');
    Livewire::test(BookingResponse::class, ['booking' => $visit])
        ->call('reply')->assertHasErrors(['message' => 'required'])->assertSeeText('Enter your reply.')
        ->set('message', 'Here it is.')
        ->set('productLinks.0', 'https://example.com/item')->set('photos', [UploadedFile::fake()->image('desk.jpg')])
        ->call('reply')->assertHasNoErrors()->assertRedirect();
    expect($visit->refresh()->stage)->toBe(BookingStage::AwaitingReview)
        ->and($visit->job['productLinks'])->toBe(['https://example.com/item'])
        ->and($visit->job['photos'])->toHaveCount(1)->and($visit->remind_at)->toBeNull();
    Storage::disk()->assertExists($visit->job['photos']);
    Notification::assertSentOnDemand(BookingDecision::class, fn ($mail) => $mail->forOwner);
});

test('an information request has one reminder after three days and closes after seven', function () {
    $visit = BookingRequest::factory()->create();
    manageVisit($visit, 'ask')->set('message', 'What size?')->call('save')->assertHasNoErrors();
    $this->travel(3)->days();
    app(MaintainBookings::class)();
    app(MaintainBookings::class)();
    Notification::assertSentOnDemandTimes(BookingDecision::class, 2);
    $this->travel(4)->days();
    app(MaintainBookings::class)();
    expect($visit->refresh()->stage)->toBe(BookingStage::Expired);
});

test('the administrator can personalise a decline and permissions are checked again before saving', function () {
    $visit = BookingRequest::factory()->create();
    $form = manageVisit($visit, 'decline')->set('reason', 'area')->assertSee('Message to customer')
        ->set('message', 'We cannot travel to this address.');
    auth()->user()->removeRole('administrator');
    $form->call('save')->assertForbidden();
    expect($visit->fresh()->stage)->toBe(BookingStage::AwaitingReview);
    $this->actingAs(User::factory()->create()->assignRole('administrator'));
    manageVisit($visit, 'decline')->set('reason', 'area')->set('message', 'We cannot travel to this address.')->call('save')->assertHasNoErrors();
    expect($visit->refresh()->stage)->toBe(BookingStage::Declined);
    Notification::assertSentOnDemand(BookingDecision::class, fn ($mail) => $mail->message === 'We cannot travel to this address.');
});

test('restoring a mistaken no show preserves the private history and withdraws the queued missed visit notice', function () {
    $visit = paidAppointment();
    $visit->update(['starts_at' => now()->subMinutes(10)]);
    BookingRequest::factory()->create(['stage' => BookingStage::NoShow, 'status' => 'paid',
        'starts_at' => now()->subMonth(), 'details' => $visit->details]);
    $review = fn () => app(CustomerSearch::class)->requiresBookingReview(null, $visit->details['email'], $visit->details['mobile']);
    manageVisit($visit, 'noShow')->set('reason', 'No answer')->call('save')->assertHasNoErrors();
    $recipient = new AnonymousNotifiable;
    $missed = Notification::sent($recipient, BookingDecision::class)->sole();
    expect($review())->toBeTrue();

    manageVisit($visit, 'correctNoShow')->assertSeeText('Restore the original visit')
        ->call('save')->assertHasErrors(['correction', 'reason'])
        ->set('correction', 'restore')->set('reason', 'Wrong door')->call('save')->assertHasNoErrors()->assertRedirect();

    expect($visit->refresh()->stage)->toBe(BookingStage::Confirmed)
        ->and($visit->starts_at->equalTo(now()->subMinutes(10)))->toBeTrue()
        ->and($visit->minutes)->toBe(90)->and($visit->worked_seconds)->toBe(0)
        ->and($visit->activity[0]['message'])->toBe('No answer')
        ->and($visit->activity[1]['message'])->toBe('Wrong door')
        ->and($visit->activity[1]['actor'])->toBe(auth()->user()->name);
    expect($review())->toBeFalse();
    $times = ['overlap' => now()->addMinutes(85)->timezone('Australia/Melbourne'), 'free' => now()->addMinutes(90)->timezone('Australia/Melbourne')];
    expect(app(BookingHolds::class)->available($times, 60, $visit->job['address'], false))->toHaveKeys(['free'])->not->toHaveKey('overlap');
    $missed->booking->refresh();
    expect($missed->shouldSend($recipient, 'mail'))->toBeFalse();
    Notification::assertSentOnDemandTimes(BookingDecision::class, 2);
    $correction = Notification::sent($recipient, BookingDecision::class)->last();
    expect((string) $correction->toMail($recipient)->render())->toContain('incorrectly marked', 'original appointment', '$20 deposit')
        ->not->toContain('Wrong door', 'No answer');
});

test('a restoration needs time for the entire job and travel before the next booking', function () {
    $visit = paidAppointment();
    $visit->update(['stage' => BookingStage::NoShow, 'starts_at' => now()->subMinutes(30)]);
    $next = paidAppointment();
    $next->update(['starts_at' => now()->addMinutes(140), 'job' => [...$next->job, 'address' => '5 Other Street, Lara VIC']]);

    $page = manageVisit($visit, 'correctNoShow')->set('correction', 'restore')->set('reason', 'Customer is here')
        ->call('save')->assertHasErrors('schedule')->assertSeeText('There isn’t enough time to prepare and travel.');
    $this->travel(60)->minutes();
    $page->call('save')->assertHasErrors('correction')->assertDontSeeText('Restore the original visit');

    expect($visit->refresh()->stage)->toBe(BookingStage::NoShow)->and($visit->activity)->toBeEmpty();
    Notification::assertNothingSent();
});

test('blocked time prevents restoring a no show and a customer without email can still be rescheduled', function () {
    $visit = paidAppointment('cash');
    $visit->update(['stage' => BookingStage::NoShow, 'starts_at' => now(), 'details' => [...$visit->details, 'email' => '']]);
    DB::table('calendar_blocks')->insert([
        'first_date' => '2027-01-03', 'weekly' => false, 'start_minute' => 720, 'end_minute' => 750,
    ]);

    manageVisit($visit, 'correctNoShow')->assertSeeText('Please let the customer know directly.')
        ->set('reason', 'Wrong address')->set('correction', 'restore')
        ->call('save')->assertHasErrors('schedule')->assertSeeText('blocked time')
        ->set('correction', 'move')->set('visit', '2027-01-05T10:00')
        ->set('approvalMethod', 'person')->set('approvalConfirmed', true)->call('save')->assertHasNoErrors();

    expect($visit->refresh()->stage)->toBe(BookingStage::Confirmed)
        ->and($visit->payment_method)->toBe('cash')->and($visit->starts_at->toDateTimeString())->toBe('2027-01-04 23:00:00');
    Notification::assertNothingSent();
});

test('correcting a no show to an agreed new time checks availability and carries over the deposit', function () {
    $visit = paidAppointment();
    $visit->update(['stage' => BookingStage::NoShow, 'starts_at' => now()->subDay()]);
    paidAppointment();

    manageVisit($visit, 'correctNoShow')->set('correction', 'move')->set('reason', 'Our booking error')
        ->set('visit', '2027-01-06T11:00')->call('save')->assertHasErrors(['approvalMethod', 'approvalConfirmed'])
        ->set('approvalMethod', 'phone')->set('approvalConfirmed', true)->call('save')->assertHasErrors('schedule')
        ->set('visit', '2027-01-08T11:30')->set('approvalConfirmed', true)->call('save')->assertHasNoErrors()->assertRedirect();

    expect($visit->refresh()->starts_at->toDateTimeString())->toBe('2027-01-08 00:30:00')
        ->and($visit->stage)->toBe(BookingStage::Confirmed)->and($visit->status)->toBe('paid')
        ->and($visit->refund_status)->toBeNull()->and($visit->canRequest('reschedule'))->toBeTrue()
        ->and($visit->activity[0]['message'])->toBe('Our booking error')
        ->and($visit->activity[1]['message'])->toContain('Phone', '11:30 am');
    Notification::assertSentOnDemandOnce(BookingDecision::class);
    Notification::assertSentOnDemand(BookingDecision::class, function (BookingDecision $notice): bool {
        expect($notice->message)->toContain('incorrectly marked', '8 January 2027', 'deposit has been transferred')->not->toContain('Our booking error');

        return ! $notice->forOwner;
    });
});

test('cancelling a mistaken no show requests one full refund and rejects a stale correction', function () {
    $visit = paidAppointment();
    $visit->update(['stage' => BookingStage::NoShow, 'starts_at' => now()->subDay()]);
    $stale = manageVisit($visit, 'correctNoShow')->set('correction', 'cancel')->set('reason', 'Duplicate');

    manageVisit($visit, 'correctNoShow')->set('correction', 'cancel')->set('reason', 'Private correction')
        ->set('refund', 0)->call('save')->assertHasNoErrors()->assertRedirect();
    $stale->call('save')->assertHasErrors('management');

    expect($visit->refresh()->stage)->toBe(BookingStage::Cancelled)->and($visit->cancelled_by)->toBe('business')
        ->and($visit->refund_amount)->toBe(20)->and($visit->refund_status)->toBe('pending')
        ->and($visit->refund_requested_at)->not->toBeNull()->and($visit->activity)->toHaveCount(1);
    Notification::assertSentOnDemandOnce(BookingDecision::class);
    Notification::assertSentOnDemand(BookingDecision::class, function (BookingDecision $notice): bool {
        expect($notice->message)->toContain('incorrectly marked', '$20 refund is pending')->not->toContain('Private correction');

        return ! $notice->forOwner;
    });
    manageVisit($visit, 'refund')->call('save')->assertHasNoErrors();
    expect($visit->refresh()->refund_status)->toBe('refunded');
});

test('an agreed time replaces an assisted visit without email and keeps the paid deposit', function (string $method, string $label) {
    $visit = paidAppointment('cash');
    $visit->update(['details' => [...$visit->details, 'email' => ''], 'job' => [...$visit->job, 'assisted' => true]]);
    $original = $visit->starts_at;

    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit->fresh()])
        ->assertSeeText('Reschedule visit')->assertDontSeeText('Offer another time')
        ->call('begin', 'confirmMove')->assertDontSeeText('Custom deadline (optional)')->assertDontSeeText('Message to customer')
        ->set('visit', '2027-01-08T11:00')->set('approvalMethod', $method)->set('approvalConfirmed', true)
        ->call('save')->assertHasNoErrors()->assertRedirectToRoute('administration.bookings.show', $visit);

    expect($visit->refresh()->starts_at->toDateTimeString())->toBe('2027-01-08 00:00:00')
        ->and($visit->stage)->toBe(BookingStage::Confirmed)->and($visit->status)->toBe('paid')
        ->and($visit->payment_method)->toBe('cash')->and($visit->labour)->toBe(85)->and($visit->travel_fee)->toBe(15)
        ->and($visit->response_due_at)->toBeNull()->and($visit->replacement_at)->toBeNull()
        ->and(visitAvailable($original))->toBeTrue()->and(visitAvailable($visit->starts_at))->toBeFalse();
    expect($visit->activity[0]['actor'])->toBe(auth()->user()->name)
        ->and($visit->activity[0]['event'])->toBe('Customer approved new time')
        ->and($visit->activity[0]['message'])->toContain($label, '6 Jan 2027, 11:00 am', '8 Jan 2027, 11:00 am');
    Notification::assertNothingSent();
})->with([['phone', 'Phone'], ['person', 'In person']]);

test('rescheduling without email requires fresh approval for an available time', function () {
    $visit = paidAppointment();
    $visit->update(['details' => [...$visit->details, 'email' => ''], 'job' => [...$visit->job, 'assisted' => true]]);
    $other = paidAppointment();
    $other->update(['starts_at' => now()->addDays(5)]);
    manageVisit($other, 'confirmMove')->assertHasErrors('management');

    $form = manageVisit($visit, 'confirmMove')->set('visit', '2027-01-08T11:00')
        ->call('save')->assertHasErrors(['approvalMethod', 'approvalConfirmed'])
        ->assertSeeText('Confirm the customer agreed to the new time.')
        ->set('approvalMethod', 'email')->set('approvalConfirmed', true)->call('save')->assertHasErrors('approvalMethod')
        ->set('approvalMethod', 'phone')->set('approvalConfirmed', true)->call('save')->assertHasErrors('schedule');
    expect($visit->refresh()->starts_at->toDateString())->toBe('2027-01-06')->and($visit->activity)->toBeEmpty();
    $form->assertDontSee('wire:model="override"', false)->set('visit', '2027-01-08T11:30')
        ->call('save')->assertHasErrors('approvalConfirmed')
        ->set('approvalConfirmed', true)->call('save')->assertHasErrors('schedule')
        ->set('visit', '2027-01-08T12:30')->assertSet('approvalConfirmed', false)
        ->set('approvalConfirmed', true)->call('save')->assertHasNoErrors()->assertRedirect();

    expect($visit->refresh()->starts_at->toDateTimeString())->toBe('2027-01-08 01:30:00')
        ->and($visit->activity[0]['message'])->toContain('12:30 pm')->not->toContain('availability overridden');
    Notification::assertNothingSent();
});

test('advance offers and reschedules leave time to prepare and drive after a block', function (string $action) {
    DB::table('calendar_blocks')->insert([
        'first_date' => '2027-01-07', 'weekly' => false, 'start_minute' => 480, 'end_minute' => 600,
    ]);
    $visit = $action === 'move' ? paidAppointment() : BookingRequest::factory()->create();
    $form = manageVisit($visit, $action)->set('visit', '2027-01-07T11:00')->set('message', 'Would this time suit you?');
    if ($action === 'approve') {
        $form->set('minutes', 60)->set('travel', 15);
    }

    $form->call('save')->assertHasErrors('schedule')->assertSeeText('There isn’t enough time to prepare and travel.');
    Notification::assertNothingSent();
    $form->set('visit', '2027-01-07T11:30')->call('save')->assertHasNoErrors();
    $visit->refresh();
    $offered = $action === 'move' ? $visit->replacement_at : $visit->starts_at;
    expect($offered->timezone('Australia/Melbourne')->format('Y-m-d H:i'))->toBe('2027-01-07 11:30');
})->with(['approve', 'move']);

test('an urgent replacement protects preparation before and after acceptance without a second payment window', function () {
    config(['services.google.routes_key' => 'test', 'services.google.booking_base' => 'Private base']);
    $point = ['type' => ['street_address']];
    Http::fake(['routes.googleapis.com/*' => Http::response([
        'routes' => [['duration' => '1200s']], 'geocodingResults' => ['origin' => $point, 'destination' => $point],
    ])]);
    $visit = paidAppointment('stripe');
    $visit->update(['approved_at' => now()->subDays(2), 'payment_due_at' => now()->subDay()]);
    $original = $visit->starts_at;
    $paymentDeadline = $visit->payment_due_at;
    $form = manageVisit($visit, 'move')->set('visit', '2027-01-03T12:30')->set('message', 'Would today suit you?');

    $form->set('deadline', '2027-01-03T11:41')->call('save')->assertHasErrors('deadline')
        ->assertSeeText('11:40 am')->assertDontSeeText('30 minutes to pay')->assertDontSee('Private base');
    Notification::assertNothingSent();
    $form->set('deadline', '2027-01-03T11:40')->call('save')->assertHasNoErrors();
    $replacement = $visit->refresh()->replacement_at;
    expect(visitAvailable($original))->toBeFalse()
        ->and(visitAvailable($replacement->subMinutes(110)))->toBeTrue()
        ->and(visitAvailable($replacement->subMinutes(109)))->toBeFalse();

    $this->travel(39)->minutes();
    auth()->logout();
    $this->get($visit->accessUrl());
    Livewire::test(BookingResponse::class, ['booking' => $visit])->call('respond', 'accept')->assertHasNoErrors()->assertRedirect();
    expect($visit->refresh()->starts_at->equalTo($replacement))->toBeTrue()
        ->and($visit->rescheduled_at->equalTo(now()))->toBeTrue()
        ->and($visit->status)->toBe('paid')
        ->and($visit->payment_due_at->equalTo($paymentDeadline))->toBeTrue()
        ->and(visitAvailable($original))->toBeTrue()
        ->and(visitAvailable($replacement->subMinutes(109)))->toBeFalse();
});

test('a phone reschedule needs preparation and the fallback drive but no payment time', function () {
    $visit = paidAppointment('cash');
    $visit->update(['details' => [...$visit->details, 'email' => ''], 'job' => [...$visit->job, 'assisted' => true]]);
    $form = manageVisit($visit, 'confirmMove')->set('visit', '2027-01-03T12:29')
        ->set('approvalMethod', 'phone')->set('approvalConfirmed', true);

    $form->call('save')->assertHasErrors('schedule')->assertSeeText('Allow 30 minutes to get ready')
        ->assertSeeText('Allowing 60 minutes.')->assertDontSeeText('30 minutes to pay')
        ->set('visit', '2027-01-03T12:30')->set('approvalConfirmed', true)
        ->call('save')->assertHasNoErrors()->assertRedirect();
    expect($visit->refresh()->rescheduled_at->equalTo(now()))->toBeTrue()
        ->and($visit->status)->toBe('paid')->and($visit->payment_due_at)->toBeNull();
    Notification::assertNothingSent();
});

test('time spent checking a new route cannot cut into preparation for a move agreed now', function () {
    config(['services.google.routes_key' => 'test', 'services.google.booking_base' => 'Private base']);
    Http::fake(['routes.googleapis.com/*' => function () {
        $this->travel(2)->seconds();
        $point = ['type' => ['street_address']];

        return Http::response(['routes' => [['duration' => '1200s']], 'geocodingResults' => ['origin' => $point, 'destination' => $point]]);
    }]);
    $visit = paidAppointment('cash');
    $visit->update(['details' => [...$visit->details, 'email' => ''], 'job' => [...$visit->job, 'assisted' => true]]);
    $original = $visit->starts_at;

    manageVisit($visit, 'confirmMove')->set('visit', '2027-01-03T11:50')
        ->set('approvalMethod', 'person')->set('approvalConfirmed', true)
        ->call('save')->assertHasErrors('schedule')->assertSeeText('Allow 30 minutes to get ready');
    Http::assertSentCount(1);
    expect($visit->refresh()->starts_at->equalTo($original))->toBeTrue()
        ->and($visit->rescheduled_at)->toBeNull();
    Notification::assertNothingSent();
});

test('a customer reschedule releases the original immediately and only holds the replacement', function (string $decision) {
    $visit = paidAppointment();
    $original = $visit->starts_at;
    $visit->requestChange('reschedule');
    expect(visitAvailable($original))->toBeTrue()
        ->and($visit->starts_at)->toBeNull()->and($visit->released_start_at->equalTo($original))->toBeTrue();
    manageVisit($visit, 'keep')->assertHasErrors('management');
    $enquiry = Enquiry::factory()->create(['pending_change_id' => $visit->id]);
    manageVisit($visit, 'move')->set('visit', '2027-01-08T11:00')->set('message', 'Would Friday suit you?')
        ->call('save')->assertHasNoErrors();
    $replacement = $visit->refresh()->replacement_at;
    expect(visitAvailable($original))->toBeTrue()->and(visitAvailable($replacement))->toBeFalse()
        ->and($visit->response_due_at->equalTo(now()->addHours(4)))->toBeTrue()
        ->and(BookingRequest::needsAttention('changes')->exists())->toBeFalse();
    auth()->logout();
    $this->get($visit->accessUrl());
    $this->get(route('bookings.show', $visit->reference))->assertDontSeeText('Keep original time')->assertSeeText('Cancel for a full refund')
        ->assertSeeText('Request another time')->assertSeeText('We’ve released your original appointment');
    if ($decision === 'expire') {
        $this->travel(4)->hours();
        Livewire::test(BookingResponse::class, ['booking' => $visit])->call('respond', 'accept')->assertHasErrors('management');
        app(MaintainBookings::class)();
        app(MaintainBookings::class)();
    } else {
        Livewire::test(BookingResponse::class, ['booking' => $visit])->call('respond', $decision)->assertHasNoErrors()->assertRedirect();
    }
    expect($visit->refresh()->stage)->toBe($decision === 'accept' ? BookingStage::Confirmed : BookingStage::Cancelled)
        ->and($visit->status)->toBe('paid')->and($visit->canRequest('reschedule'))->toBeFalse()
        ->and($visit->refund_amount)->toBe($decision === 'accept' ? null : 20)
        ->and($visit->refund_status)->toBe($decision === 'accept' ? null : 'pending')
        ->and($visit->replacement_at)->toBeNull()
        ->and(visitAvailable($original))->toBeTrue()
        ->and(visitAvailable($replacement))->toBe($decision !== 'accept');
    expect($enquiry->refresh()->stage)->toBe(EnquiryStage::Resolved);
    Notification::assertSentOnDemandTimes(EnquiryReceived::class, 0);
    $heading = $decision === 'accept' ? 'Your new appointment is confirmed' : 'Your visit has been cancelled';
    Notification::assertSentOnDemand(BookingDecision::class, fn (BookingDecision $mail): bool => ! $mail->forOwner
        && $mail->heading === $heading && ($decision !== 'accept' || str_contains($mail->message, '8 January 2027, 11:00 am')));
})->with(['accept', 'cancel', 'expire']);

test('a customer can decline two times on the same request before a full refund', function () {
    $admin = auth()->user();
    $customer = User::factory()->create();
    $visit = paidAppointment('cash');
    $visit->update(['user_id' => $customer->id]);
    $visit->requestChange('reschedule');

    foreach ([1, 2] as $number) {
        $this->actingAs($admin);
        manageVisit($visit, 'move')->set('visit', '2027-01-08T1'.$number.':00')->set('message', 'How about Friday?')
            ->assertDontSeeText('Custom deadline')->call('save')->assertHasNoErrors();
        $replacement = $visit->refresh()->replacement_at;
        expect($visit->customer_offers)->toBe($number);
        $this->actingAs($customer);
        $response = Livewire::test(BookingResponse::class, ['booking' => $visit]);
        if ($number === 2) {
            $response->assertDontSeeText('Request another time');
            Livewire::test(BookingResponse::class, ['booking' => $visit])->call('respond', 'another')->assertForbidden();
        }
        $response->call('respond', $number === 1 ? 'another' : 'decline')->assertRedirect();
        expect(visitAvailable($replacement))->toBeTrue()
            ->and($visit->refresh()->starts_at)->toBeNull()
            ->and(BookingRequest::needsAttention('changes')->exists())->toBe($number === 1);
    }

    expect($visit->stage)->toBe(BookingStage::Cancelled)
        ->and($visit->refund_amount)->toBe(20)->and($visit->refund_status)->toBe('pending');
});

test('staff can release a customer’s appointment by phone and confirm the agreed replacement without email', function () {
    $visit = paidAppointment('cash');
    $visit->update(['details' => [...$visit->details, 'email' => ''], 'job' => [...$visit->job, 'assisted' => true]]);
    $original = $visit->starts_at;
    $form = manageVisit($visit, 'requestMove')->call('save')->assertHasErrors(['approvalMethod', 'approvalConfirmed']);
    $page = HTMLDocument::createFromString($form->html(), LIBXML_NOERROR);
    $checkbox = $page->querySelector('ui-checkbox[wire\\:model="approvalConfirmed"]');
    $message = 'Confirm the customer agreed to release the appointment.';
    expect(trim($page->getElementById($checkbox->getAttribute('aria-describedby'))->textContent))->toBe($message)
        ->and(substr_count($page->body->textContent, $message))->toBe(1);

    $form->set('approvalMethod', 'phone')->set('approvalConfirmed', true)->call('save')->assertHasNoErrors();
    expect(visitAvailable($original))->toBeTrue()->and($visit->refresh()->customerRescheduling())->toBeTrue()
        ->and($visit->activity[0]['actor'])->toBe(auth()->user()->name);
    manageVisit($visit, 'confirmMove')->set('visit', '2027-01-08T11:00')
        ->set('approvalMethod', 'phone')->set('approvalConfirmed', true)->call('save')->assertHasNoErrors();
    expect($visit->refresh()->stage)->toBe(BookingStage::Confirmed)->and($visit->canRequest('reschedule'))->toBeFalse();
    manageVisit($visit, 'requestMove')->assertHasErrors('management');
    Notification::assertNothingSent();
});

test('a customer may take a full refund while waiting for an offer', function () {
    $visit = paidAppointment();
    $visit->requestChange('reschedule');
    auth()->logout();
    $this->get($visit->accessUrl());
    Livewire::test(BookingResponse::class, ['booking' => $visit->refresh()])->assertSeeText('Cancel for a full refund')
        ->call('respond', 'cancel')->assertHasNoErrors()->assertRedirect();
    expect($visit->refresh()->stage)->toBe(BookingStage::Cancelled)->and($visit->refund_amount)->toBe(20)
        ->and($visit->refund_requested_at)->not->toBeNull();
});

test('a customer offer allows preparation and fallback travel with no second payment window', function () {
    $visit = paidAppointment();
    $visit->requestChange('reschedule');
    manageVisit($visit, 'move')->set('visit', '2027-01-03T12:30')->set('message', 'Today?')
        ->call('save')->assertHasErrors('visit')
        ->set('visit', '2027-01-03T13:30')->call('save')->assertHasNoErrors();
    expect($visit->refresh()->response_due_at->equalTo(now()->addHour()))->toBeTrue();
});

test('a business change leaves the customer their full rescheduling allowance', function () {
    $visit = paidAppointment();
    manageVisit($visit, 'move')->set('visit', '2027-01-07T11:00')->set('message', 'Can we move your visit?')
        ->call('save')->assertHasNoErrors();
    auth()->logout();
    $this->get($visit->accessUrl());
    Livewire::test(BookingResponse::class, ['booking' => $visit->refresh()])->call('respond', 'accept')->assertRedirect();
    expect($visit->refresh()->canRequest('reschedule'))->toBeTrue()->and($visit->customer_offers)->toBe(0);
});

test('a replacement deadline counts Melbourne working hours across closed days', function () {
    $visit = paidAppointment();
    $visit->requestChange('reschedule');
    $this->travelTo('2027-01-03 17:30 Australia/Melbourne');
    DB::table('working_hours')->insert(['weekday' => 1, 'open' => false, 'starts' => '08:00', 'ends' => '18:00']);
    manageVisit($visit, 'move')->set('visit', '2027-01-08T11:00')->set('message', 'Would Friday suit you?')
        ->set('deadline', '2027-01-08T10:59')->call('save')->assertHasNoErrors();
    expect($visit->refresh()->response_due_at->timezone('Australia/Melbourne')->format('Y-m-d H:i'))->toBe('2027-01-05 11:30');
    $recipient = new AnonymousNotifiable;
    $offer = Notification::sent($recipient, BookingDecision::class)->sole();
    $link = $offer->toMail($recipient)->actionUrl;
    auth()->logout();
    $this->travel(25)->hours();
    $this->get($link)->assertRedirect();
    $this->get(route('bookings.show', $visit->reference))->assertSeeText('Accept new time');
});

test('a delayed visit releases the replacement without restoring the original or losing the deposit', function () {
    $visit = paidAppointment();
    $original = $visit->starts_at;
    $visit->requestChange('reschedule');
    $enquiry = Enquiry::factory()->create(['pending_change_id' => $visit->id]);
    $earlier = BookingRequest::factory()->create([
        'starts_at' => now(), 'minutes' => 60, 'status' => 'paid', 'job' => ['address' => 'Different address'],
    ]);
    manageVisit($visit, 'move')->set('visit', '2027-01-03T13:30')->set('deadline', '2027-01-03T12:00')
        ->set('message', 'Would today suit you?')->call('save')->assertHasNoErrors();
    $this->travel(10)->minutes();
    $earlier->update(['stage' => BookingStage::WorkInProgress, 'work_running_since' => now()]);
    auth()->logout();
    $this->get($visit->accessUrl());
    $page = Livewire::test(BookingResponse::class, ['booking' => $visit->refresh()]);
    $stale = Livewire::test(BookingResponse::class, ['booking' => $visit]);
    Notification::fake();

    $page->call('respond', 'accept')->assertHasNoErrors()->assertRedirect();
    $this->get(route('bookings.show', $visit->reference))->assertOk()
        ->assertDontSeeText('Your original time is still booked')->assertSeeText('We’ll contact you to arrange another time.')
        ->assertDontSeeText('Accept new time')->assertDontSeeText('We’ve updated your booking.')
        ->assertDontSeeText('Different address');
    $stale->call('respond', 'accept')->assertHasErrors('management');
    expect($visit->refresh()->starts_at)->toBeNull()->and($visit->customer_offers)->toBe(0)
        ->and($visit->status)->toBe('paid')->and($visit->refund_status)->toBeNull()
        ->and($visit->stage)->toBe(BookingStage::RescheduleRequested)
        ->and($visit->replacement_at)->toBeNull()->and($visit->response_due_at)->toBeNull()
        ->and($visit->response_type)->toBeNull()->and(visitAvailable($original))->toBeTrue()
        ->and(BookingRequest::needsAttention('changes')->sole()->id)->toBe($visit->id);
    expect($enquiry->refresh()->pending_change_id)->toBe($visit->id);
    Notification::assertSentOnDemandTimes(BookingDecision::class, 2);
    Notification::assertSentOnDemand(BookingDecision::class, fn ($mail) => $mail->forOwner
        && str_contains($mail->message, '30 minutes to get ready'));
    Notification::assertSentOnDemand(BookingDecision::class, fn ($mail) => ! $mail->forOwner
        && ! str_contains($mail->message, 'Your original time is still booked') && str_contains($mail->message, '$20 deposit'));
});

test('a business replacement that no longer fits before the following visit returns to administration', function () {
    $visit = paidAppointment();
    $customer = User::factory()->create();
    $visit->update(['user_id' => $customer->id]);
    $original = $visit->starts_at;
    manageVisit($visit, 'move')->set('visit', '2027-01-07T11:00')->set('message', 'We need to move the visit.')
        ->call('save')->assertHasNoErrors();
    BookingRequest::factory()->create(['starts_at' => $visit->refresh()->replacement_at->addMinutes(100),
        'minutes' => 60, 'status' => 'paid', 'job' => ['address' => 'Another address']]);
    $this->actingAs($customer);

    Livewire::test(BookingResponse::class, ['booking' => $visit])->call('respond', 'accept')->assertHasNoErrors()->assertRedirect();
    $this->get(route('dashboard'))->assertSeeText('We’ll contact you to arrange another time.')
        ->assertDontSeeText('Review new time')->assertDontSeeText('Your original time is still booked');
    expect($visit->refresh()->starts_at->equalTo($original))->toBeTrue()
        ->and($visit->response_type)->toBe('follow_up')->and($visit->replacement_at)->toBeNull()
        ->and($visit->status)->toBe('paid')->and($visit->refund_status)->toBeNull()
        ->and(BookingRequest::needsAttention('changes')->sole()->id)->toBe($visit->id);
});

test('acceptance checks again if the preceding job changes during the route lookup', function (int $delay, bool $accepted) {
    $visit = paidAppointment();
    $original = $visit->starts_at;
    manageVisit($visit, 'move')->set('visit', '2027-01-03T13:00')->set('deadline', '2027-01-03T11:30')
        ->set('message', 'Would today suit you?')->call('save')->assertHasNoErrors();
    $replacement = $visit->refresh()->replacement_at;
    $previous = BookingRequest::factory()->create(['status' => 'paid', 'minutes' => 60, 'starts_at' => now(),
        'job' => ['address' => 'Earlier visit']]);
    $this->travel($delay)->minutes();
    config(['services.google.routes_key' => 'test']);
    Http::fake(['routes.googleapis.com/*' => function () use ($previous) {
        $previous->update(['stage' => BookingStage::WorkInProgress, 'work_running_since' => now()]);
        $point = ['type' => ['street_address']];

        return Http::response(['routes' => [['duration' => '1200s']], 'geocodingResults' => ['origin' => $point, 'destination' => $point]]);
    }]);
    auth()->logout();
    $this->get($visit->accessUrl());
    Notification::fake();

    Livewire::test(BookingResponse::class, ['booking' => $visit])->call('respond', 'accept')->assertHasNoErrors()->assertRedirect();
    expect($visit->refresh()->starts_at->equalTo($accepted ? $replacement : $original))->toBeTrue()
        ->and($visit->stage)->toBe($accepted ? BookingStage::Confirmed : BookingStage::RescheduleRequested)
        ->and($visit->replacement_at)->toBeNull();
    Http::assertSentCount(1);
    Notification::assertSentOnDemandTimes(BookingDecision::class, 2);
})->with(['exactly enough preparation and driving time' => [10, true], 'one minute short' => [11, false]]);

test('business initiated changes keep the deposit safe and return unanswered offers to administration', function (string $decision) {
    $visit = paidAppointment();
    $customer = User::factory()->create();
    $visit->update(['user_id' => $customer->id]);
    manageVisit($visit, 'move')->set('visit', '2027-01-07T11:00')->set('message', 'We need to move the visit.')
        ->call('save')->assertHasNoErrors();
    $visit->refresh();
    $this->actingAs($customer)->get(route('dashboard'))->assertSeeText('Review new time');
    $this->get(route('booking', ['reference' => $visit->reference]))->assertSeeText('Cancel for a full refund');
    if ($decision === 'expire') {
        $this->travel(24)->hours();
        app(MaintainBookings::class)();
    } else {
        Livewire::test(BookingResponse::class, ['booking' => $visit])->call('respond', $decision)->assertRedirect();
    }
    expect($visit->refresh()->replacement_at)->toBeNull();
    if ($decision === 'cancel') {
        expect($visit->stage)->toBe(BookingStage::Cancelled)->and($visit->refund_amount)->toBe(20);
    } else {
        expect(BookingRequest::needsAttention('changes')->sole()->id)->toBe($visit->id)
            ->and($visit->response_type)->toBe('follow_up')->and($visit->refund_status)->toBeNull();
    }
})->with(['cancel', 'another', 'expire']);

function visitAwaitingStripeDeposit(): BookingRequest
{
    config(['services.stripe.secret' => 'sk_test_example', 'services.stripe.key' => 'pk_test_example']);

    return BookingRequest::factory()->create([
        'status' => 'pending', 'payment_method' => 'stripe', 'checkout_id' => 'cs_test_deposit',
        'payment_due_at' => now()->addMinutes(30), 'starts_at' => now()->addDays(2),
        'minutes' => 90, 'labour' => 85, 'travel_fee' => 15,
    ])->refresh();
}

/** @param array<string, mixed> $changes */
function expectDepositLookup(BookingRequest $visit, array $changes = []): void
{
    $stripe = test()->mock(SessionService::class);
    $stripe->shouldNotReceive('create');
    $stripe->shouldReceive('retrieve')->once()->with('cs_test_deposit', ['expand' => ['payment_intent']])
        ->andReturn(depositSession($visit, $changes));
}

/** @param array<string, mixed> $changes */
function depositSession(BookingRequest $visit, array $changes = []): Session
{
    return Session::constructFrom($changes + [
        'id' => 'cs_test_deposit', 'client_reference_id' => $visit->reference,
        'livemode' => false, 'mode' => 'payment', 'currency' => 'aud', 'amount_total' => 2000,
        'status' => 'open', 'payment_status' => 'unpaid', 'expires_at' => $visit->payment_due_at->timestamp,
    ]);
}

test('resending a deposit link keeps the original checkout, visit and deadline', function (bool $account) {
    $visit = visitAwaitingStripeDeposit();
    if ($account) {
        $visit->update(['user_id' => User::factory()->create(['email' => $visit->details['email']])->id]);
    }
    $deadline = $visit->payment_due_at;
    $start = $visit->starts_at;
    $this->travel(17)->minutes();
    expectDepositLookup($visit);
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->assertSeeText('Resend deposit link')->call('resendDepositLink')->assertHasNoErrors()
        ->assertRedirectToRoute('administration.bookings.show', $visit);

    expect($visit->refresh()->checkout_id)->toBe('cs_test_deposit')
        ->and($visit->payment_due_at->equalTo($deadline))->toBeTrue()
        ->and($visit->starts_at->equalTo($start))->toBeTrue()
        ->and($visit->stage)->toBe(BookingStage::AwaitingDeposit)
        ->and($visit->activity[0])->toMatchArray(['event' => 'Deposit link resend requested', 'actor' => auth()->user()->name]);
    $url = $account ? route('dashboard', ['bill' => $visit->reference]) : $visit->accessUrl();
    Notification::assertSentOnDemandOnce(BookingDecision::class);
    Notification::assertSentOnDemand(BookingDecision::class, fn ($mail, $channels, $recipient) => $recipient->routes['mail'] === $visit->details['email'] && $mail->toMail($recipient)->actionUrl === $url
        && str_contains($mail->message, '11:30 am') && $mail->shouldSend($recipient, 'mail'));
    $this->travel(13)->minutes();
    Notification::assertSentOnDemand(BookingDecision::class, fn ($mail, $channels, $recipient) => ! $mail->shouldSend($recipient, 'mail'));
})->with(['guest' => false, 'account' => true]);

test('a deposit resend checks Stripe for a payment update before emailing', function (array $response, BookingStage $stage) {
    $visit = visitAwaitingStripeDeposit();
    expectDepositLookup($visit, $response);
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->call('resendDepositLink')->assertHasErrors('depositLink')->assertDontSeeText('Resend deposit link');

    expect($visit->refresh()->stage)->toBe($stage);
    Notification::assertSentOnDemandTimes(BookingDecision::class, 0);
})->with([
    'paid' => [['status' => 'complete', 'payment_status' => 'paid'], BookingStage::Confirmed],
    'processing' => [['status' => 'complete'], BookingStage::PaymentProcessing],
    'expired' => [['status' => 'expired'], BookingStage::Expired],
]);

test('a queued deposit link is withheld if payment starts or the checkout changes', function (array $changes) {
    $visit = visitAwaitingStripeDeposit();
    expectDepositLookup($visit);
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->call('resendDepositLink')->assertHasNoErrors();

    $visit->refresh()->update($changes);
    Notification::assertSentOnDemand(BookingDecision::class, function (BookingDecision $mail, array $channels, object $recipient): bool {
        $mail->booking->refresh();

        return ! $mail->shouldSend($recipient, 'mail');
    });
})->with([
    'processing' => [['stage' => BookingStage::PaymentProcessing]],
    'paid' => [['status' => 'paid']],
    'different checkout' => [['checkout_id' => 'cs_test_replacement']],
]);

test('the resend button disappears at the original deadline even without a webhook', function () {
    $visit = visitAwaitingStripeDeposit();
    $page = Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit])->assertSeeText('Resend deposit link');
    $this->travel(30)->minutes();

    $page->call('refreshDepositStatus')->assertDontSeeText('Resend deposit link');
    Notification::assertNothingSent();
});

test('an unverified Stripe checkout cannot trigger another deposit email', function () {
    $visit = visitAwaitingStripeDeposit();
    expectDepositLookup($visit, ['client_reference_id' => fake()->uuid()]);

    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->call('resendDepositLink')->assertHasErrors('depositLink')->assertSeeText('We couldn’t check the deposit with Stripe.');
    expect($visit->refresh()->activity)->toBeEmpty();
    Notification::assertNothingSent();
});

test('an unavailable deposit cannot be resent from administration', function (array $changes) {
    $visit = visitAwaitingStripeDeposit();
    $visit->forceFill($changes)->save();
    $this->mock(SessionService::class)->shouldNotReceive('retrieve', 'create');
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit->fresh()])
        ->assertDontSeeText('Resend deposit link')->call('resendDepositLink')->assertHasErrors('depositLink');

    expect($visit->refresh()->activity)->toBeEmpty();
    Notification::assertNothingSent();
})->with([
    'deadline reached' => [['payment_due_at' => '2027-01-03 00:00:00']],
    'already paid' => [['status' => 'paid']],
    'processing' => [['stage' => BookingStage::PaymentProcessing]],
    'no email' => [['details->email' => '']],
    'manual transfer' => [['payment_method' => 'payid', 'checkout_id' => null]],
]);

test('changing the deposit closes Stripe and keeps the visit pending until receipt is confirmed', function (string $method, string $confirm, string $label) {
    $visit = visitAwaitingStripeDeposit();
    $customer = User::factory()->create();
    $visit->update(['user_id' => $customer->id]);
    $deadline = $visit->payment_due_at;
    $start = $visit->starts_at;
    $this->travel(10)->minutes();
    $expired = depositSession($visit, ['status' => 'expired']);
    expectDepositLookup($visit);
    app(SessionService::class)->shouldReceive('expire')->once()->with('cs_test_deposit')->andReturn($expired);

    $stale = manageVisit($visit, 'switchDeposit')->set('newDepositMethod', $method);
    manageVisit($visit, 'switchDeposit')->assertSeeText('Close online checkout')->assertDontSeeText('Resend deposit link')
        ->call('save')->assertHasErrors(['newDepositMethod' => 'required'])
        ->set('newDepositMethod', 'card')->call('save')->assertHasErrors(['newDepositMethod' => 'in'])
        ->set('newDepositMethod', $method)->call('save')->assertHasNoErrors()
        ->assertRedirect(route('administration.bookings.show', $visit));
    $stale->call('save')->assertHasErrors('management');
    app(BookingDeposit::class)->applyCheckout($expired);

    expect($visit->refresh()->stage)->toBe(BookingStage::AwaitingDeposit)
        ->and($visit->status)->toBe('pending')->and($visit->payment_method)->toBe($method)->and($visit->checkout_id)->toBeNull()
        ->and($visit->payment_due_at->equalTo($deadline))->toBeTrue()->and($visit->starts_at->equalTo($start))->toBeTrue()
        ->and($visit->activity[0])->toMatchArray(['event' => 'Deposit payment method changed', 'actor' => auth()->user()->name, 'message' => 'Stripe to '.$label]);
    $admin = auth()->user();
    $this->actingAs($customer)->get(route('dashboard'))->assertOk()->assertDontSeeText('Pay deposit')->assertSeeText('No online payment is needed.');
    $this->get(route('booking', ['reference' => $visit->reference]))->assertOk()
        ->assertSeeText('Deposit pending')->assertSeeText('No online payment is needed.')->assertDontSeeText('Pay your deposit');
    $this->actingAs($admin);
    $form = manageVisit($visit, $confirm)->assertDontSeeText('Resend deposit link')
        ->call('save')->assertHasErrors(['depositVerified' => 'accepted']);
    Notification::assertNothingSent();
    $form->set('depositVerified', true)->call('save')->assertHasNoErrors();
    expect($visit->refresh()->stage)->toBe(BookingStage::Confirmed)->and($visit->status)->toBe('paid')
        ->and($visit->activity[1]['message'])->toBe($label.' · $20');
    Notification::assertSentOnDemandTimes(BookingUpdate::class, 2);
})->with([['cash', 'confirmCash', 'Cash'], ['payid', 'confirmPayId', 'PayID']]);

test('a deposit switch cannot interrupt a payment or close an unverified checkout', function (array $response, BookingStage $stage) {
    $visit = visitAwaitingStripeDeposit();
    expectDepositLookup($visit, $response);
    app(SessionService::class)->shouldNotReceive('expire');
    manageVisit($visit, 'switchDeposit')->set('newDepositMethod', 'cash')->call('save')->assertHasErrors('management');
    expect($visit->refresh()->stage)->toBe($stage)->and($visit->payment_method)->toBe('stripe')
        ->and($visit->checkout_id)->toBe('cs_test_deposit');
})->with([
    'paid' => [['status' => 'complete', 'payment_status' => 'paid'], BookingStage::Confirmed],
    'processing' => [['status' => 'complete'], BookingStage::PaymentProcessing],
    'expired' => [['status' => 'expired'], BookingStage::Expired],
    'wrong amount' => [['amount_total' => 5000], BookingStage::AwaitingDeposit],
]);

test('a deposit switch reconciles a lost Stripe reply before allowing another payment', function (array $response, BookingStage $stage, string $method) {
    $visit = visitAwaitingStripeDeposit();
    $stripe = $this->mock(SessionService::class);
    $stripe->shouldReceive('retrieve')->twice()->andReturn(depositSession($visit), depositSession($visit, $response));
    $stripe->shouldReceive('expire')->once()->andThrow(ApiConnectionException::factory('Lost response'));
    $page = manageVisit($visit, 'switchDeposit')->set('newDepositMethod', 'cash')->call('save');
    if ($method === 'cash') {
        $page->assertHasNoErrors();
    } else {
        $page->assertHasErrors('management');
    }
    expect($visit->refresh()->stage)->toBe($stage)->and($visit->payment_method)->toBe($method);
})->with([
    'payment won the race' => [['status' => 'complete', 'payment_status' => 'paid'], BookingStage::Confirmed, 'stripe'],
    'still open' => [[], BookingStage::AwaitingDeposit, 'stripe'],
    'verified closure' => [['status' => 'expired'], BookingStage::AwaitingDeposit, 'cash'],
]);

test('a switch needs proof that this checkout closed before the original deadline', function (bool $late) {
    $visit = visitAwaitingStripeDeposit();
    expectDepositLookup($visit);
    app(SessionService::class)->shouldReceive('expire')->once()->andReturnUsing(function () use ($visit, $late): Session {
        if ($late) {
            $this->travelTo($visit->payment_due_at);
        }

        return depositSession($visit, ['status' => 'expired', 'id' => $late ? $visit->checkout_id : 'cs_test_other']);
    });
    manageVisit($visit, 'switchDeposit')->set('newDepositMethod', 'payid')->call('save')->assertHasErrors('management');
    expect($visit->refresh()->stage)->toBe($late ? BookingStage::Expired : BookingStage::AwaitingDeposit)
        ->and($visit->payment_method)->toBe('stripe')->and($visit->checkout_id)->toBe('cs_test_deposit');
    Notification::assertNothingSent();
})->with(['wrong session' => false, 'deadline reached during closure' => true]);

test('a switched cash deposit keeps the original reminder and expiry times', function () {
    $visit = visitAwaitingStripeDeposit();
    $this->travel(12)->minutes();
    expectDepositLookup($visit);
    app(SessionService::class)->shouldReceive('expire')->once()->andReturn(depositSession($visit, ['status' => 'expired']));
    manageVisit($visit, 'switchDeposit')->set('newDepositMethod', 'cash')->call('save')->assertHasNoErrors();
    $this->travel(3)->minutes();
    $this->artisan('schedule:run')->assertSuccessful();
    Notification::assertSentOnDemand(BookingUpdate::class, fn ($mail, $channels, $recipient) => $mail->forOwner
        && str_contains($mail->toSms(), '$20 cash deposit') && str_contains($mail->toMail($recipient)->render(), '$20 cash deposit'));
    $this->travel(15)->minutes();
    $this->artisan('schedule:run')->assertSuccessful();
    expect($visit->refresh()->stage)->toBe(BookingStage::Expired);
});

test('a verified direct PayID deposit confirms the visit and linked quote only once', function () {
    $visit = BookingRequest::factory()->pendingPayId()->create();
    $quote = QuoteRequest::factory()->create(['stage' => QuoteStage::Accepted, 'booking_request_id' => $visit->id]);
    $visit->update(['job' => [...$visit->job, 'quote' => $quote->customerReference()]]);
    $this->travel(29)->minutes();
    $otherTab = manageVisit($visit, 'confirmPayId')->set('depositVerified', true);
    $form = manageVisit($visit, 'confirmPayId')->assertSeeText('Confirm PayID received')
        ->call('save')->assertHasErrors(['depositVerified' => 'accepted'])
        ->assertSeeText('Check your bank account and confirm receipt of the $20 deposit.');
    expect($visit->refresh()->status)->toBe('pending');
    Notification::assertNothingSent();

    $form->set('depositVerified', true)->call('save')->assertHasNoErrors()
        ->assertRedirect(route('administration.bookings.show', $visit));
    $otherTab->call('save')->assertHasErrors('management');
    expect($visit->refresh()->status)->toBe('paid')->and($visit->stage)->toBe(BookingStage::Confirmed)
        ->and($visit->payment_method)->toBe('payid')->and($visit->final_paid_at)->toBeNull()
        ->and($visit->activity)->toHaveCount(1)
        ->and($visit->activity[0])->toMatchArray(['event' => 'Deposit received', 'actor' => auth()->user()->name, 'message' => 'PayID · $20'])
        ->and($quote->refresh()->currentStage())->toBe(QuoteStage::Booked)
        ->and($quote->stage_changed_at->equalTo(now()))->toBeTrue();
    Notification::assertSentOnDemandTimes(BookingUpdate::class, 2);
    Notification::assertSentOnDemand(BookingUpdate::class, fn ($mail, $channels, $recipient) => ! $mail->forOwner
        && $recipient->routes['mail'] === $visit->details['email'] && $mail->booking->stage === BookingStage::Confirmed);
    $this->get(route('administration.bookings.show', $visit))->assertSeeText('Deposit paid')->assertDontSeeText('Confirm PayID received');
});

test('a direct PayID confirmation left open at the deadline cannot reclaim the visit', function () {
    $visit = BookingRequest::factory()->pendingPayId()->create();
    $form = manageVisit($visit, 'confirmPayId')->set('depositVerified', true);
    $this->travel(30)->minutes();
    $form->call('save')->assertHasErrors('management')->assertDontSeeText('Confirm PayID received');
    $this->artisan('schedule:run')->assertSuccessful();
    expect($visit->refresh()->stage)->toBe(BookingStage::Expired);
    Notification::assertNothingSent();
});

test('manual deposit confirmation is unavailable for Stripe and processing payments', function (array $attributes) {
    $visit = BookingRequest::factory()->pendingPayId()->create();
    $visit->update($attributes);
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->assertDontSeeText('Confirm PayID received')->call('begin', 'confirmPayId')->assertHasErrors('management');
    expect($visit->refresh()->status)->toBe('pending');
    Notification::assertNothingSent();
})->with([
    'online payment' => [['payment_method' => 'stripe']],
    'linked Stripe checkout' => [['checkout_id' => 'cs_test_pending']],
    'payment processing' => [['stage' => BookingStage::PaymentProcessing]],
]);

test('administration can cancel during travel using the original refund rules', function (string $by, int $refund) {
    $visit = paidAppointment('cash');
    $visit->update(['starts_at' => now()->addMinutes(20)]);
    $page = Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit->fresh()])
        ->call('track', 'depart')->assertSeeText('Cancel visit')->assertDontSeeText('Reschedule visit');
    if ($by === 'business') {
        $this->travel(21)->minutes();
    }

    $page->call('begin', 'cancel')->set('cancellationBy', $by)->call('save')->assertHasNoErrors();
    expect($visit->refresh()->stage)->toBe(BookingStage::Cancelled)
        ->and($visit->cancelled_by)->toBe($by)
        ->and($visit->refund_amount)->toBe($refund)
        ->and($visit->refund_status)->toBe($refund ? 'pending' : null);
    Notification::assertSentOnDemandOnce(BookingDecision::class);
})->with(['business' => ['business', 20], 'customer' => ['customer', 0]]);

test('declining a cancellation returns the visit to its previous stage', function (BookingStage $stage) {
    $visit = paidAppointment();
    $visit->update(['starts_at' => now()->addMinutes(20), 'stage' => $stage]);
    $visit->requestChange('cancel');

    manageVisit($visit, 'keep')->set('message', 'We agreed to keep the appointment.')->call('save')->assertHasNoErrors();
    expect($visit->refresh()->stage)->toBe($stage)
        ->and($visit->change_requested_at)->toBeNull()->and($visit->refund_amount)->toBeNull();
})->with([BookingStage::Confirmed, BookingStage::OnTheWay]);

test('starting work closes cancellation even if an administrator already opened the form', function () {
    $visit = paidAppointment();
    $visit->update(['starts_at' => now()->addMinutes(10), 'stage' => BookingStage::OnTheWay]);
    $cancel = manageVisit($visit, 'cancel')->set('cancellationBy', 'business');
    $work = Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit->fresh()])
        ->call('track', 'start')->assertHasNoErrors()->assertDontSeeText('Cancel visit');

    $cancel->call('save')->assertHasErrors('management');
    $work->call('track', 'pause')->assertDontSeeText('Cancel visit')->call('begin', 'cancel')->assertHasErrors('management');
    expect($visit->refresh()->stage)->toBe(BookingStage::OnHold)->and($visit->refund_amount)->toBeNull();
    expect(fn () => $visit->confirmCancellation('business', 'Unavailable'))->toThrow(LogicException::class);
    Notification::assertNothingSent();
});

test('a customer cancellation entered later uses the time they contacted us in Melbourne', function (int $minutes, int $refund) {
    $visit = paidAppointment('cash');
    $this->travelTo($visit->starts_at->subHours(2));
    $contact = $visit->starts_at->subMinutes($minutes);
    manageVisit($visit, 'cancel')->assertSeeText('Who requested the cancellation?')
        ->set('cancellationBy', 'customer')->assertSet('refund', 0)
        ->set('contactedAt', $contact->timezone('Australia/Melbourne')->format('Y-m-d\TH:i'))
        ->assertSet('refund', $refund)->assertSeeText('Based on the notice given, the refund is $'.$refund.'.')
        ->call('save')->assertHasNoErrors();
    expect($visit->refresh()->stage)->toBe(BookingStage::Cancelled)
        ->and($visit->cancelled_by)->toBe('customer')
        ->and($visit->change_requested_at->equalTo($contact))->toBeTrue()
        ->and($visit->refund_amount)->toBe($refund)
        ->and($visit->refund_status)->toBe($refund ? 'pending' : null)
        ->and($visit->activity[0]['actor'])->toBe(auth()->user()->name)
        ->and($visit->activity[0]['message'])->toContain('Customer requested cancellation', $contact->timezone('Australia/Melbourne')->format('j M Y, g:i a'), 'Deposit refund $'.$refund);
})->with([[1441, 20], [1440, 10], [240, 10], [239, 0]]);

test('a cancellation requires an initiator and a valid customer contact time', function () {
    $visit = paidAppointment();
    $form = manageVisit($visit, 'cancel')
        ->assertSeeHtmlInOrder(['name="cancellationBy"', 'name="contactedAt"', 'name="message"', 'Confirm cancellation'])
        ->set('message', 'Cancellation')
        ->call('save')->assertHasErrors('cancellationBy')
        ->set('cancellationBy', 'customer');
    foreach (['', '2027-01-03T10:59', '2027-01-03T11:01', 'invalid'] as $invalid) {
        $form->set('contactedAt', $invalid)->assertHasErrors('contactedAt')->assertSet('refund', null)
            ->call('save')->assertHasErrors('contactedAt');
    }
    expect($visit->refresh()->stage)->toBe(BookingStage::Confirmed);
    Notification::assertNothingSent();
});

test('a late customer cancellation can be refunded with a private reason or switched to a business cancellation', function (string $by) {
    $visit = paidAppointment();
    $this->travelTo($visit->starts_at->subHours(2));
    $page = manageVisit($visit, 'cancel')->set('cancellationBy', 'customer')
        ->assertSet('refund', 0)->set('refund', 10)->call('save')->assertHasErrors('reason')
        ->set('reason', 'Private goodwill reason');
    if ($by === 'business') {
        $page->set('cancellationBy', 'business')->assertSet('reason', '')->assertSeeText('refund the full $20 deposit');
    }
    $page->call('save')->assertHasNoErrors();
    expect($visit->refresh()->cancelled_by)->toBe($by)
        ->and($visit->refund_amount)->toBe($by === 'business' ? 20 : 10)
        ->and($visit->activity[0]['message'])->toContain($by === 'business' ? 'We Build It cancelled' : 'Private goodwill reason')
        ->and($visit->customer_message)->not->toContain('Private goodwill reason');
})->with(['customer', 'business']);

test('a PayID cancellation requires an override reason and a separate manual refund confirmation', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-03 08:00', 'Australia/Melbourne'));
    $visit = paidAppointment();
    $visit->update(['starts_at' => now()->addHours(8)]);
    $visit->requestChange('cancel');
    $enquiry = Enquiry::factory()->create(['pending_change_id' => $visit->id]);
    $this->travel(5)->hours();
    manageVisit($visit, 'cancel')->assertDontSeeText('Who requested the cancellation?')
        ->set('cancellationBy', 'business')->set('contactedAt', '2027-01-03T13:00')
        ->assertSet('refund', 10)->set('refund', 20)->call('save')->assertHasErrors('reason')
        ->set('reason', 'Private goodwill reason')->call('save')->assertHasNoErrors();
    expect($visit->refresh()->cancelled_by)->toBe('customer')->and($visit->change_requested_at->equalTo(now()->subHours(5)))->toBeTrue();
    expect($enquiry->refresh()->stage)->toBe(EnquiryStage::Resolved);
    Notification::assertSentOnDemandTimes(EnquiryReceived::class, 0);
    Notification::assertSentOnDemandOnce(BookingDecision::class);
    expect($visit->refresh()->refund_status)->toBe('pending')->and($visit->refund_amount)->toBe(20)
        ->and(visitAvailable($visit->starts_at))->toBeTrue();
    manageVisit($visit, 'refund')->call('save')->assertHasNoErrors();
    expect($visit->refresh()->refund_status)->toBe('refunded');
    auth()->logout();
    $this->get($visit->accessUrl());
    $this->get(route('bookings.show', $visit->reference))->assertSeeText('We’ve refunded $20')->assertDontSee('Private goodwill reason');
});

test('a Stripe refund uses the verified payment once and waits for a successful result', function (bool $expiredOffer) {
    config(['services.stripe.secret' => 'sk_test_example']);
    $visit = paidAppointment('stripe');
    $visit->update(['checkout_id' => 'cs_test_example']);
    $sessions = $this->mock(SessionService::class);
    $sessions->shouldReceive('retrieve')->once()->with('cs_test_example', ['expand' => ['payment_intent.latest_charge']])
        ->andReturn(stripeDepositSession($visit));
    $sessions->shouldReceive('retrieve')->once()->with('cs_test_example', ['expand' => ['payment_intent']])
        ->andReturn(stripeDepositSession($visit));
    $refund = ['id' => 're_test', 'payment_intent' => 'pi_deposit', 'currency' => 'aud', 'amount' => 2000];
    $stripe = $this->mock(RefundService::class);
    $stripe->shouldReceive('all')->once()->with(['payment_intent' => 'pi_deposit', 'limit' => 100])->andReturn(stripeDepositRefunds());
    $stripe->shouldReceive('create')->once()->with(['payment_intent' => 'pi_deposit', 'amount' => 2000],
        ['idempotency_key' => 'booking-refund-'.$visit->reference])->andReturn(Refund::constructFrom($refund + ['status' => 'pending']));
    $stripe->shouldReceive('retrieve')->once()->with('re_test')->andReturn(Refund::constructFrom($refund + ['status' => 'succeeded']));

    if ($expiredOffer) {
        $visit->requestChange('reschedule');
        manageVisit($visit, 'move')->set('visit', '2027-01-08T11:00')->set('message', 'Is Friday suitable?')
            ->call('save')->assertHasNoErrors();
        $this->travel(4)->hours();
    } else {
        manageVisit($visit, 'cancel')->set('cancellationBy', 'business')->set('refund', 0)->call('save')->assertHasNoErrors();
    }
    app(MaintainBookings::class)();
    expect($visit->refresh()->refund_status)->toBe('processing');
    app(MaintainBookings::class)();
    app(MaintainBookings::class)();
    expect($visit->refresh()->refund_status)->toBe('refunded')->and($visit->refund_amount)->toBe(20);
    Notification::assertSentOnDemandTimes(BookingDecision::class, $expiredOffer ? 4 : 2);
})->with(['business cancellation' => false, 'expired replacement' => true]);

test('an overdue Stripe refund alerts the owner once and keeps checking the same refund until it succeeds', function () {
    config(['services.stripe.secret' => 'sk_test_example']);
    $visit = paidAppointment('stripe');
    $visit->forceFill(['stage' => BookingStage::Cancelled, 'checkout_id' => 'cs_test_deposit',
        'refund_amount' => 10, 'refund_status' => 'processing', 'refund_requested_at' => now()->subDays(2),
        'refund_processing_at' => now()->subHours(24)->addMinute(), 'refund_reference' => 're_pending'])->save();
    $this->mock(SessionService::class)->shouldReceive('retrieve')->times(4)->andReturn(Session::constructFrom([
        'id' => 'cs_test_deposit', 'client_reference_id' => $visit->reference, 'livemode' => false, 'mode' => 'payment',
        'payment_status' => 'paid', 'status' => 'complete', 'currency' => 'aud', 'amount_total' => 2000,
        'payment_intent' => ['id' => 'pi_deposit', 'object' => 'payment_intent'],
    ]));
    $pending = stripeDepositRefunds(['id' => 're_pending', 'status' => 'pending'])->data[0];
    $success = stripeDepositRefunds(['id' => 're_pending', 'status' => 'succeeded'])->data[0];
    $stripe = $this->mock(RefundService::class);
    $stripe->shouldNotReceive('create');
    $stripe->shouldReceive('retrieve')->with('re_pending')->times(4)->andReturn($pending, $pending, $pending, $success);

    app(MaintainBookings::class)();
    expect(BookingRequest::needsAttention('payments')->exists())->toBeFalse();
    Notification::assertNothingSent();

    $this->travel(1)->minute();
    app(MaintainBookings::class)();
    expect(BookingRequest::needsAttention('payments')->sole()->is($visit))->toBeTrue()
        ->and($visit->refresh()->refund_alerted_at->equalTo(now()))->toBeTrue();
    $this->travel(1)->minute();
    app(MaintainBookings::class)();
    expect($visit->refresh()->refund_status)->toBe('processing')->and($visit->activity)->toHaveCount(1);
    Notification::assertSentOnDemandOnce(BookingDecision::class);
    Notification::assertSentOnDemand(BookingDecision::class, fn (BookingDecision $notice, array $channels, AnonymousNotifiable $recipient): bool => $notice->forOwner
        && $recipient->routes['mail'] === 'alerts@example.com' && str_contains($notice->message, '$10')
        && $notice->toMail($recipient)->actionUrl === route('administration.bookings.show', $visit));

    app(MaintainBookings::class)();
    expect($visit->refresh()->refund_status)->toBe('refunded')
        ->and(BookingRequest::needsAttention()->exists())->toBeFalse();
    Notification::assertSentOnDemandTimes(BookingDecision::class, 2);
    Notification::assertSentOnDemand(BookingDecision::class, fn (BookingDecision $notice): bool => ! $notice->forOwner);
});

test('a processing refund without a recorded start time still alerts once while Stripe is unavailable', function () {
    $visit = paidAppointment('stripe');
    $visit->forceFill(['stage' => BookingStage::Cancelled, 'checkout_id' => 'cs_test_deposit',
        'refund_amount' => 20, 'refund_status' => 'processing', 'refund_requested_at' => now()->subDay(),
        'refund_reference' => 're_pending'])->save();
    $this->mock(RefundService::class)->shouldNotReceive('create');

    app(MaintainBookings::class)();
    app(MaintainBookings::class)();
    expect(BookingRequest::needsAttention('payments')->sole()->refund_status)->toBe('processing')
        ->and($visit->refresh()->refund_alerted_at)->not->toBeNull();
    Notification::assertSentOnDemandOnce(BookingDecision::class);
});

test('a mismatched Stripe checkout stops a refund and flags it for review', function () {
    config(['services.stripe.secret' => 'sk_test_example']);
    $visit = paidAppointment('stripe');
    $visit->update(['checkout_id' => 'cs_test_wrong']);
    $this->mock(SessionService::class)->shouldReceive('retrieve')->once()->andReturn(Session::constructFrom([
        'id' => 'cs_test_wrong', 'livemode' => false, 'mode' => 'payment', 'currency' => 'aud', 'amount_total' => 100,
    ]));
    $this->mock(RefundService::class)->shouldNotReceive('create');
    manageVisit($visit, 'cancel')->set('cancellationBy', 'business')->call('save')->assertHasNoErrors();
    app(MaintainBookings::class)();
    expect(BookingRequest::needsAttention('payments')->sole()->refund_status)->toBe('failed');
});

function stripeDepositSession(BookingRequest $visit, array $charge = []): Session
{
    return Session::constructFrom([
        'id' => $visit->checkout_id, 'client_reference_id' => $visit->reference, 'livemode' => false, 'mode' => 'payment',
        'payment_status' => 'paid', 'status' => 'complete', 'currency' => 'aud', 'amount_total' => 2000,
        'payment_intent' => ['id' => 'pi_deposit', 'object' => 'payment_intent', 'latest_charge' => $charge + [
            'object' => 'charge', 'id' => 'ch_deposit', 'payment_intent' => 'pi_deposit', 'currency' => 'aud',
            'paid' => true, 'captured' => true, 'amount_captured' => 2000, 'disputed' => false, 'amount_refunded' => 0, 'refunded' => false,
        ]],
    ]);
}

function failedStripeDepositRefund(array $charge = [], ?string $reference = 're_failed'): BookingRequest
{
    config(['services.stripe.secret' => 'sk_test_example']);
    $visit = paidAppointment('stripe');
    $visit->forceFill(['stage' => BookingStage::Cancelled, 'checkout_id' => 'cs_test_deposit',
        'refund_amount' => 10, 'refund_status' => 'failed', 'refund_requested_at' => now()->subDays(2),
        'refund_reference' => $reference])->save();
    test()->mock(SessionService::class)->shouldReceive('retrieve')
        ->with('cs_test_deposit', ['expand' => ['payment_intent.latest_charge']])->andReturn(stripeDepositSession($visit, $charge));

    return $visit->refresh();
}

function stripeDepositRefunds(array ...$refunds): StripeCollection
{
    return StripeCollection::constructFrom(['object' => 'list', 'has_more' => false, 'data' => array_map(
        fn (array $refund): array => $refund + ['object' => 'refund', 'id' => 're_failed', 'currency' => 'aud',
            'payment_intent' => 'pi_deposit', 'amount' => 1000, 'status' => 'failed'], $refunds,
    )]);
}

test('the first automatic refund recognises a matching Stripe refund without issuing a second one', function (string $status, string $expected) {
    config(['services.stripe.secret' => 'sk_test_example']);
    $visit = paidAppointment('stripe');
    $visit->forceFill(['stage' => BookingStage::Cancelled, 'checkout_id' => 'cs_test_deposit',
        'refund_amount' => 10, 'refund_status' => 'pending', 'refund_requested_at' => now()])->save();
    $this->mock(SessionService::class)->shouldReceive('retrieve')->once()
        ->with('cs_test_deposit', ['expand' => ['payment_intent.latest_charge']])
        ->andReturn(stripeDepositSession($visit, ['amount_refunded' => 1000]));
    $stripe = $this->mock(RefundService::class);
    $stripe->shouldNotReceive('create');
    $stripe->shouldReceive('all')->once()->with(['payment_intent' => 'pi_deposit', 'limit' => 100])
        ->andReturn(stripeDepositRefunds(['id' => 're_manual', 'status' => $status]));

    app(MaintainBookings::class)();

    expect($visit->refresh()->refund_status)->toBe($expected)->and($visit->refund_reference)->toBe('re_manual');
    Notification::assertSentOnDemandTimes(BookingDecision::class, $expected === 'refunded' ? 1 : 0);
})->with(['already paid' => ['succeeded', 'refunded'], 'still in progress' => ['pending', 'processing']]);

test('an unsafe first refund stops for review and alerts only the owner once', function (array $charge, ?array $history, string $reason) {
    config(['services.stripe.secret' => 'sk_test_example']);
    $visit = paidAppointment('stripe');
    $visit->forceFill(['stage' => BookingStage::Cancelled, 'checkout_id' => 'cs_test_deposit',
        'refund_amount' => 10, 'refund_status' => 'pending', 'refund_requested_at' => now()])->save();
    $this->mock(SessionService::class)->shouldReceive('retrieve')->once()->andReturn(stripeDepositSession($visit, $charge));
    $stripe = $this->mock(RefundService::class);
    $stripe->shouldNotReceive('create');
    $list = $stripe->shouldReceive('all')->once();
    if ($history === null) {
        $list->andThrow(ApiConnectionException::factory('Lost connection'));
    } else {
        $list->andReturn(stripeDepositRefunds(...$history));
    }

    app(MaintainBookings::class)();
    app(MaintainBookings::class)();

    expect(BookingRequest::needsAttention('payments')->sole()->refund_status)->toBe('review')
        ->and($visit->refresh()->refundMessage())->toContain('checking')
        ->and($visit->activity[0]['message'])->toContain($reason);
    Notification::assertSentOnDemandOnce(BookingDecision::class);
    Notification::assertSentOnDemand(BookingDecision::class, fn (BookingDecision $notice): bool => $notice->forOwner && str_contains($notice->message, $reason));
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->assertSeeText('Check refund status')->assertDontSeeText('Confirm $10 refund');
})->with([
    'disputed deposit' => [['disputed' => true], [], 'disputed'],
    'uncaptured deposit' => [['captured' => false], [], 'original deposit'],
    'dispute with matching refund' => [['disputed' => true], [['status' => 'succeeded']], 'disputed'],
    'more than approved' => [['amount_refunded' => 1500], [['amount' => 1500, 'status' => 'succeeded']], 'don’t match'],
    'combined refunds exceed approval' => [['amount_refunded' => 1200], [
        ['id' => 're_one', 'amount' => 600, 'status' => 'succeeded'], ['id' => 're_two', 'amount' => 600, 'status' => 'succeeded'],
    ], 'safe to issue'],
    'duplicate reference' => [['amount_refunded' => 1000], array_fill(0, 2, ['id' => 're_one', 'amount' => 500, 'status' => 'succeeded']), 'don’t match'],
    'charge shows missing refund' => [['amount_refunded' => 1000], [], 'safe to issue'],
    'charge and refund totals disagree' => [['amount_refunded' => 2000], [['status' => 'succeeded']], 'safe to issue'],
    'previous failed attempt' => [[], [['status' => 'failed']], 'previous refund attempt'],
    'unavailable history' => [[], null, 'full refund history'],
]);

test('two manual refunds settle a deposit automatically only after both have succeeded', function () {
    config(['services.stripe.secret' => 'sk_test_example']);
    $visit = paidAppointment('stripe');
    $visit->forceFill(['stage' => BookingStage::Cancelled, 'checkout_id' => 'cs_test_deposit',
        'refund_amount' => 20, 'refund_status' => 'pending', 'refund_requested_at' => now()])->save();
    $half = stripeDepositSession($visit, ['amount_refunded' => 1000]);
    $full = stripeDepositSession($visit, ['amount_refunded' => 2000, 'refunded' => true]);
    $this->mock(SessionService::class)->shouldReceive('retrieve')->times(4)->andReturn($half, $half, $full, $full);
    $first = ['id' => 're_first', 'status' => 'succeeded'];
    $second = ['id' => 're_second', 'status' => 'succeeded'];
    $stripe = $this->mock(RefundService::class);
    $stripe->shouldNotReceive('create');
    $stripe->shouldReceive('all')->times(4)->andReturn(
        stripeDepositRefunds($first), stripeDepositRefunds($first),
        stripeDepositRefunds(['id' => 're_second', 'status' => 'pending'], $first),
        stripeDepositRefunds($first, $second),
    );

    app(MaintainBookings::class)();
    expect(BookingRequest::needsAttention('payments')->sole()->refund_status)->toBe('review');
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit->refresh()])
        ->assertSeeInOrder(['Already refunded', '$10', 'Refund outstanding', '$10'])
        ->call('checkRefundStatus')->assertHasNoErrors()->assertDontSeeText('Confirm $20 refund')
        ->call('retryRefund')->assertHasErrors('management');
    expect($visit->refresh()->activity)->toHaveCount(1);
    $this->travel(15)->minutes();
    app(MaintainBookings::class)();
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit->refresh()])
        ->assertSeeInOrder(['Refund outstanding', '$10', 'Of this, processing in Stripe', '$10']);
    Notification::assertSentOnDemandOnce(BookingDecision::class);
    Notification::assertSentOnDemand(BookingDecision::class, fn (BookingDecision $notice): bool => $notice->forOwner);

    $this->travel(15)->minutes();
    app(MaintainBookings::class)();
    app(MaintainBookings::class)();
    expect($visit->refresh()->refund_status)->toBe('refunded')
        ->and(BookingRequest::needsAttention('payments')->exists())->toBeFalse()
        ->and($visit->toArray())->not->toHaveKey('refund_parts');
    Notification::assertSentOnDemandTimes(BookingDecision::class, 2);
    Notification::assertSentOnDemand(BookingDecision::class, fn (BookingDecision $notice): bool => ! $notice->forOwner && str_contains($notice->message, 'refunded $20'));
});

test('manual checks reconcile split refunds in cents and ignore failed and cancelled amounts', function () {
    $visit = failedStripeDepositRefund(['amount_refunded' => 1000]);
    $stripe = $this->mock(RefundService::class);
    $stripe->shouldNotReceive('create');
    $stripe->shouldReceive('all')->once()->andReturn(stripeDepositRefunds(
        [], ['id' => 're_cancelled', 'status' => 'canceled', 'amount' => 500],
        ['id' => 're_one', 'status' => 'succeeded', 'amount' => 375],
        ['id' => 're_two', 'status' => 'succeeded', 'amount' => 625],
    ));
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->call('checkRefundStatus')->assertHasNoErrors()->assertSeeText('$10 refunded');
    expect($visit->refresh()->refund_parts['returned'])->toBe(['re_one' => 375, 're_two' => 625]);
    Notification::assertSentOnDemandOnce(BookingDecision::class);
});

test('checking a failed refund finds a replacement Stripe refund without moving money', function (string $status, string $expected) {
    $visit = failedStripeDepositRefund(['amount_refunded' => 1000]);
    $stripe = $this->mock(RefundService::class);
    $stripe->shouldNotReceive('create');
    $stripe->shouldReceive('all')->once()->with(['payment_intent' => 'pi_deposit', 'limit' => 100])
        ->andReturn(stripeDepositRefunds(['id' => 're_dashboard', 'status' => $status], []));
    $other = Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit]);

    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->assertSeeText('Check refund status')->assertDontSeeText('Confirm $10 refund')
        ->call('checkRefundStatus')->assertHasNoErrors()->assertDontSeeText('Check refund status');
    $other->call('checkRefundStatus')->assertHasErrors('management');

    expect($visit->refresh()->refund_status)->toBe($expected)->and($visit->refund_reference)->toBe('re_dashboard');
    Notification::assertSentOnDemandTimes(BookingDecision::class, $expected === 'refunded' ? 1 : 0);
})->with(['paid in Stripe' => ['succeeded', 'refunded'], 'still pending' => ['pending', 'processing']]);

test('retrying a verified failed refund requires a fresh check and refunds only the approved amount', function () {
    $visit = failedStripeDepositRefund();
    $stripe = $this->mock(RefundService::class);
    $stripe->shouldReceive('all')->twice()->andReturn(stripeDepositRefunds([]));
    $stripe->shouldReceive('create')->once()->with(['payment_intent' => 'pi_deposit', 'amount' => 1000],
        ['idempotency_key' => 'booking-refund-'.$visit->reference.'-retry-1'])
        ->andReturn(stripeDepositRefunds(['id' => 're_new', 'status' => 'succeeded'])->data[0]);

    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->call('retryRefund')->assertHasErrors('management')
        ->call('checkRefundStatus')->assertHasNoErrors()->assertSeeText('Confirm $10 refund')
        ->call('retryRefund')->assertHasNoErrors()->assertSeeText('$10 refunded')
        ->call('retryRefund')->assertHasErrors('management');

    expect($visit->refresh()->refund_status)->toBe('refunded')->and($visit->refund_reference)->toBe('re_new')
        ->and($visit->activity[0]['actor'])->toBe(auth()->user()->name);
    Notification::assertSentOnDemandOnce(BookingDecision::class);
    Notification::assertSentOnDemand(BookingDecision::class, fn ($notice, $channels, $recipient) => $recipient->routes['mail'] === $visit->details['email']
        && str_contains($notice->message, 'refunded $10'));
});

test('a refund made in Stripe between checking and confirming prevents a second payment', function () {
    $visit = failedStripeDepositRefund(reference: null);
    $stripe = $this->mock(RefundService::class);
    $stripe->shouldReceive('all')->twice()->andReturn(stripeDepositRefunds(), stripeDepositRefunds(['id' => 're_manual', 'status' => 'succeeded']));
    $stripe->shouldNotReceive('create');

    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->call('checkRefundStatus')->assertSeeText('Confirm $10 refund')
        ->call('retryRefund')->assertHasNoErrors()->assertDontSeeText('Confirm $10 refund');

    expect($visit->refresh()->refund_status)->toBe('refunded')->and($visit->refund_reference)->toBe('re_manual');
    Notification::assertSentOnDemandOnce(BookingDecision::class);
});

test('a lost Stripe refund response requires another check and the same retry uses the same key', function () {
    $visit = failedStripeDepositRefund();
    $visit->forceFill(['refund_processing_at' => now()->subDays(2), 'refund_alerted_at' => now()->subDay()])->save();
    $stripe = $this->mock(RefundService::class);
    $stripe->shouldReceive('all')->times(4)->andReturn(stripeDepositRefunds([]));
    $stripe->shouldReceive('create')->twice()->with(['payment_intent' => 'pi_deposit', 'amount' => 1000],
        ['idempotency_key' => 'booking-refund-'.$visit->reference.'-retry-1'])
        ->andReturnUsing(
            fn () => throw ApiConnectionException::factory('Lost response'),
            fn () => stripeDepositRefunds(['id' => 're_pending', 'status' => 'pending'])->data[0],
        );

    $page = Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->call('checkRefundStatus')->call('retryRefund')->assertHasErrors('management')
        ->assertDontSeeText('Confirm $10 refund')->call('retryRefund')->assertHasErrors('management');
    expect($visit->refresh()->refund_status)->toBe('failed');
    $page->call('checkRefundStatus')->call('retryRefund')->assertHasNoErrors()->assertSeeText('Stripe is processing the $10 refund.');

    expect($visit->refresh()->refund_status)->toBe('processing')->and($visit->refund_reference)->toBe('re_pending')
        ->and($visit->refund_processing_at->equalTo(now()))->toBeTrue()->and($visit->refund_alerted_at)->toBeNull()
        ->and(BookingRequest::needsAttention('payments')->exists())->toBeFalse();
    Notification::assertNothingSent();
});

test('refund checks block retries when Stripe records are uncertain', function (array $charge, array $refund) {
    $visit = failedStripeDepositRefund($charge);
    $stripe = $this->mock(RefundService::class);
    $stripe->shouldReceive('all')->once()->andReturn(stripeDepositRefunds($refund));
    $stripe->shouldNotReceive('create');

    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->call('checkRefundStatus')->assertHasErrors('management')->assertDontSeeText('Confirm $10 refund')
        ->call('retryRefund')->assertHasErrors('management');

    expect($visit->refresh()->refund_status)->toBe('failed');
    Notification::assertNothingSent();
})->with([
    'disputed payment' => [['disputed' => true], []],
    'money already returned' => [['amount_refunded' => 500], []],
    'wrong payment' => [[], ['payment_intent' => 'pi_other']],
    'different amount' => [[], ['amount' => 2000, 'status' => 'succeeded']],
    'action required' => [[], ['status' => 'requires_action']],
    'missing original reference' => [[], ['id' => 're_other']],
]);

test('the email can only be cleared on a booking created for the customer', function () {
    $visit = paidAppointment('stripe');
    $original = $visit->details['email'];
    manageVisit($visit, 'edit')->assertDontSeeText('Email (optional)')
        ->set('contact.email', '')->call('save')->assertHasErrors(['contact.email' => 'required']);
    expect($visit->refresh()->details['email'])->toBe($original);

    $assisted = paidAppointment('cash');
    $assisted->recordActivity('Booking created for customer', 'Administrator');
    $assisted->saveOrFail();
    $oldLink = $assisted->accessUrl();
    manageVisit($assisted, 'edit')->set('contact.email', '')->call('save')->assertHasNoErrors();
    expect($assisted->refresh()->details['email'])->toBe('');
    auth()->logout();
    $this->get($oldLink)->assertRedirect();
    Livewire::test(Booking::class, ['reference' => $assisted->reference])
        ->assertDontSeeText($assisted->job['address'])->call('resendBookingLink')->assertHasNoErrors();
    Notification::assertNothingSent();
});

test('address corrections before approval require travel review and price confirmation', function () {
    $visit = BookingRequest::factory()->create(['travel_fee' => 15]);
    $form = manageVisit($visit, 'edit')->set('address', '5 Example Street, Geelong VIC')
        ->call('save')->assertHasErrors('address');

    $page = HTMLDocument::createFromString($form->html(), LIBXML_NOERROR);
    $address = $page->querySelector('input[name="address"]');
    expect(trim($page->getElementById($address->getAttribute('aria-describedby'))->textContent))->toBe('Check travel for the new address before saving.');

    expect(trim($page->querySelector('#travel-hint[role="status"]')->textContent))->toBeEmpty();
    $form->call('checkTravel');
    $page = HTMLDocument::createFromString($form->html(), LIBXML_NOERROR);
    expect($page->querySelector('#travel-hint[role="status"]')->textContent)->toContain('Enter a custom travel fee.');

    $form->set('travel', 10)
        ->call('save')->assertHasErrors('confirmPrice')->set('confirmPrice', true)->call('save')->assertHasNoErrors();

    expect($visit->refresh()->travel_fee)->toBe(10)->and($visit->job['address'])->toBe('5 Example Street, Geelong VIC');
});

test('a paid visit requires cancellation and rebooking for another address', function () {
    $visit = paidAppointment();
    $original = $visit->job['address'];
    $edit = manageVisit($visit, 'edit')
        ->assertSeeText('Cancel this visit at the customer’s request')
        ->assertDontSee('wire:model.live.blur="address"', false)
        ->set('address', '5 Example Street, Geelong VIC')
        ->assertDontSeeText('Check travel')
        ->set('travel', 0)->set('confirmPrice', true)
        ->call('save')->assertHasErrors('management');

    $edit->call('checkTravel')->assertForbidden();
    expect($visit->refresh()->job['address'])->toBe($original)
        ->and($visit->travel_fee)->toBe(15)->and($visit->stage)->toBe(BookingStage::Confirmed);
    Notification::assertNothingSent();
});

test('correcting an email on a confirmed visit invalidates its old link and preserves the address and travel fee', function () {
    $visit = paidAppointment();
    $address = $visit->job['address'];
    $old = $visit->accessUrl();
    $this->get($old);
    manageVisit($visit, 'edit')->set('contact.email', 'updated@example.com')->set('travel', 0)
        ->call('save')->assertHasNoErrors();

    expect($visit->refresh()->travel_fee)->toBe(15)->and($visit->job['address'])->toBe($address)
        ->and($visit->details['email'])->toBe('updated@example.com');
    auth()->logout();
    $url = route('bookings.show', $visit->reference);
    $this->get($url)->assertDontSeeText($address);
    $this->get($old);
    $this->get($url)->assertDontSeeText($address);
    $this->get($visit->accessUrl());
    $this->get($url)->assertSeeText($address);
});

test('the original quote cannot open a booking after its email is corrected', function () {
    $visit = paidAppointment();
    $quote = QuoteRequest::factory()->create([
        'stage' => QuoteStage::Accepted, 'booking_request_id' => $visit->id, 'details' => $visit->details,
    ]);
    $originalLink = $quote->accessUrl();
    $bookingUrl = route('booking', ['reference' => $visit->reference]);
    $quoteUrl = route('quotes.show', $quote->reference);
    $this->get($originalLink)->assertRedirect($quoteUrl);
    $this->get($quoteUrl)->assertSeeText('View booking');
    $this->get($bookingUrl)->assertOk()->assertSeeText($visit->customerReference());

    manageVisit($visit, 'edit')->set('contact.email', 'updated@example.com')
        ->set('description', 'Updated private job details')->call('save')->assertHasNoErrors();
    auth()->logout();
    $this->get($originalLink)->assertRedirect($quoteUrl);
    $this->get($bookingUrl)->assertForbidden()->assertDontSeeText('Updated private job details');
    $this->get($quoteUrl)->assertOk()->assertSeeText($quote->customerReference())
        ->assertDontSeeText('View booking')->assertDontSeeText($visit->customerReference())->assertDontSee($bookingUrl);

    $this->get($visit->refresh()->accessUrl())->assertRedirect();
    $this->get($bookingUrl)->assertOk()->assertSeeText('Updated private job details');
});
