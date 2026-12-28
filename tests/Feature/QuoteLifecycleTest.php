<?php

use App\Actions\BookingDeposit;
use App\Actions\MaintainQuotes;
use App\Actions\PruneJobPhotos;
use App\Actions\QuoteLifecycle;
use App\Actions\VerifyTurnstile;
use App\Livewire\Booking;
use App\Livewire\ManageQuote;
use App\Livewire\Quote;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use App\Models\User;
use App\Notifications\QuoteReceived;
use App\Notifications\QuoteUpdate;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(now('Australia/Melbourne')->subWeek()->setTime(7, 0)->utc());
    Notification::fake();
    Http::preventStrayRequests();
    Storage::fake('local');
    config([
        'app.owner.email' => 'owner@example.test', 'services.google.routes_key' => null,
        'services.google.places_key' => null,
    ]);
    $this->fakeStripeCheckout();
    $this->mock(VerifyTurnstile::class)->shouldReceive('__invoke')->andReturnNull();
    $this->review = app(QuoteLifecycle::class);
});

function newGuestRequest(string $email = 'alex@example.test'): Testable
{
    return Livewire::test(Quote::class)->set('services', ['flatpack'])
        ->set('description', 'Assemble my desk')->set('address', '1 Example Street, Geelong VIC 3220')
        ->set('details.firstName', 'Alex')->set('details.lastName', 'Taylor')
        ->set('details.email', $email)->set('details.mobile', '0491 570 006');
}

function manageRequest(QuoteRequest $quote): Testable
{
    return Livewire::test(ManageQuote::class, ['reference' => $quote->reference]);
}

function reviewedQuote(): QuoteRequest
{
    $user = User::factory()->create();
    test()->actingAs($user);

    return QuoteRequest::factory()->create(['user_id' => $user->id, 'verified_at' => now()])->refresh();
}

test('guest verification needs the signed link and a deliberate confirmation before any alerts', function () {
    newGuestRequest()->call('submit', 'test')->assertHasNoErrors()->assertSeeText('confirm your request within 24 hours');
    $quote = QuoteRequest::sole();
    expect($quote->stage)->toBe(QuoteStage::Verification)->and(User::count())->toBe(0);
    Notification::assertCount(1);
    Notification::assertSentOnDemand(QuoteUpdate::class);
    $this->get($quote->accessUrl().'x')->assertRedirect();
    manageRequest($quote)->assertDontSeeText('Assemble my desk')->call('verifyEmail')->assertForbidden();
    $this->get($quote->accessUrl())->assertRedirect(route('quotes.show', $quote->reference));
    $this->get(route('quotes.show', $quote->reference))->assertOk()->assertSeeText('Confirm my request');
    Notification::assertCount(1);
    manageRequest($quote)->call('verifyEmail')->assertRedirect();
    manageRequest($quote)->call('verifyEmail');
    Notification::assertSentOnDemandTimes(QuoteReceived::class, 2);
    expect($quote->refresh()->stage)->toBe(QuoteStage::Review)->and($quote->user_id)->toBeNull();
    $this->get(route('quotes.show', $quote->reference))->assertOk()->assertSeeText('Assemble my desk');
    $this->travel(24)->hours();
    manageRequest($quote)->assertDontSeeText('Assemble my desk')->call('resend')->assertSet('sent', true);
    Notification::assertSentOnDemandTimes(QuoteUpdate::class, 2);
    $this->get($quote->accessUrl());
    manageRequest($quote)->assertSeeText('Assemble my desk');
});

test('resending never extends verification and abandoned requests lose their own photos after one day', function () {
    newGuestRequest()->set('photos', [UploadedFile::fake()->image('job.jpg')])->call('submit', 'test');
    $quote = QuoteRequest::sole();
    $path = $quote->job['photos'][0];
    $this->travel(23)->hours();
    manageRequest($quote)->call('resend');
    app(MaintainQuotes::class)();
    Storage::disk()->assertExists($path);
    $this->travel(1)->hour();
    $this->get($quote->accessUrl());
    manageRequest($quote)->call('verifyEmail')->assertForbidden();
    app(MaintainQuotes::class)();
    Storage::disk()->assertMissing($path);
    $this->assertDatabaseCount('quote_requests', 0);
    Notification::assertSentOnDemandTimes(QuoteReceived::class, 0);
});

test('verified accounts bypass email checks only for their own address and inherit only verified guest requests', function () {
    newGuestRequest()->call('submit', 'test');
    $guest = QuoteRequest::sole();
    $this->get($guest->accessUrl());
    manageRequest($guest)->call('verifyEmail');
    newGuestRequest()->call('submit', 'test');
    $user = User::factory()->create(['email' => 'alex@example.test']);
    event(new Verified($user));
    expect($user->quoteRequests()->sole()->is($guest))->toBeTrue();
    newGuestRequest('Alex@Example.test')->call('submit', 'test');
    $existingAccountQuote = QuoteRequest::latest('id')->first();
    expect($existingAccountQuote->user_id)->toBeNull();
    $this->get($existingAccountQuote->accessUrl());
    manageRequest($existingAccountQuote)->call('verifyEmail');
    expect($existingAccountQuote->refresh()->user_id)->toBe($user->id);
    $this->actingAs($user);
    newGuestRequest()->call('submit', 'test');
    expect($user->quoteRequests()->count())->toBe(3);
    newGuestRequest('other@example.test')->call('submit', 'test');
    expect(QuoteRequest::latest('id')->first()->user_id)->toBeNull();
    $this->flushSession();
    $this->actingAs(User::factory()->create());
    manageRequest($guest)->assertDontSeeText('Assemble my desk')->call('start', 'withdraw')->assertForbidden();
});

test('repeated submissions for one mailbox are limited before a sixth email is queued', function () {
    for ($i = 0; $i < 5; $i++) {
        newGuestRequest()->call('submit', 'test')->assertHasNoErrors();
    }
    newGuestRequest('ALEX@example.test')->call('submit', 'test')->assertHasErrors('submission');
    Notification::assertCount(5);
});

test('information requests keep the original job, record replies and cancel the seven day deadline', function () {
    $quote = reviewedQuote();
    $this->review->requestInformation($quote, 'What size is the desk?');
    $this->travel(3)->days();
    app(MaintainQuotes::class)();
    app(MaintainQuotes::class)();
    Notification::assertCount(2);
    manageRequest($quote)->assertSeeText('What size is the desk?')->call('start', 'respond')
        ->call('submit')->assertHasErrors(['message' => 'required'])->assertSeeText('Enter your reply.')
        ->set('message', 'Two metres wide.')->set('productLinks.0', 'https://example.test/desk')
        ->set('photos', [UploadedFile::fake()->image('extra.jpg')])->call('submit')->assertHasNoErrors()->assertRedirect();
    $this->travel(5)->days();
    app(MaintainQuotes::class)();
    expect($quote->refresh()->stage)->toBe(QuoteStage::Review)->and($quote->expires_at)->toBeNull()
        ->and($quote->job['description'])->toBe('A dining table')
        ->and($quote->conversation[1]['text'])->toBe('Two metres wide.');
    Storage::disk()->assertExists($quote->job['photos'][0]);
    manageRequest($quote)->assertSeeText('Two metres wide.')->assertSee('https://example.test/desk');
    Notification::assertSentOnDemand(QuoteReceived::class, function (QuoteReceived $email, array $channels, object $recipient): bool {
        expect((string) $email->toMail($recipient)->render())->toContain('Two metres wide.', 'https://example.test/desk', 'View photo 1');

        return $recipient->routes['mail'] === 'owner@example.test';
    });
});

test('a quote can be withdrawn or declined with optional feedback', function (string $action, QuoteStage $stage) {
    $quote = reviewedQuote();
    if ($action === 'decline') {
        $this->review->provide($quote, 90, 15);
    }
    $form = manageRequest($quote)->call('start', $action);
    if ($action === 'decline') {
        $form->set('reason', 'Too expensive')->set('message', 'Over budget.');
    }
    $form->call('submit')->assertHasNoErrors()->assertRedirect();
    expect($quote->refresh()->stage)->toBe($stage);
    if ($action === 'decline') {
        expect($quote->feedback['comment'])->toBe('Over budget.');
    }
    $this->get(route('dashboard'))->assertSeeTextInOrder(['Quote history', $quote->customerReference(), $stage->label()]);
    manageRequest($quote)->call('start', 'accept')->assertForbidden();
})->with([['withdraw', QuoteStage::Withdrawn], ['decline', QuoteStage::Declined]]);

test('business declines require an explanation and spam closes silently', function () {
    $quote = reviewedQuote();
    $this->review->unableToAssist($quote, 'Outside our service area.');
    manageRequest($quote)->assertSeeText('Unable to assist')->assertSeeText('Outside our service area.');
    $spam = reviewedQuote();
    $this->review->spam($spam);
    Notification::assertCount(1);
    $this->get(route('dashboard'))->assertDontSeeText($spam->customerReference());
});

test('questions preserve deadlines and a revision invalidates the old estimate while retaining its history', function () {
    $quote = reviewedQuote();
    $this->review->provide($quote, 90, 15);
    $deadline = $quote->expires_at;
    $old = manageRequest($quote)->call('start', 'accept');
    $this->travel(2)->days();
    manageRequest($quote)->call('start', 'ask')
        ->call('submit')->assertHasErrors(['message' => 'required'])->assertSeeText('Enter your question.')
        ->set('message', 'Does that include travel?')->call('submit')->assertRedirect();
    $this->review->reply($quote, 'Yes, it does.');
    expect($quote->expires_at->equalTo($deadline))->toBeTrue();
    manageRequest($quote)->assertSeeText('Yes, it does.')->call('start', 'revise')
        ->set('manualAddress', true)->set('address', '2 Example Street')->set('suburb', 'Geelong')->set('postcode', '3220')
        ->set('description', 'Two desks')->call('submit')->assertHasNoErrors()->assertRedirect();
    expect($quote->refresh()->total())->toBeNull();
    $this->review->provide($quote, 120, 15);
    expect($quote->total())->toBe(125)->and($quote->expires_at->equalTo(now()->addDays(14)))->toBeTrue();
    $old->call('submit')->assertHasErrors('submission');
    manageRequest($quote)->assertSeeText('Two desks')->assertSeeText('Previous estimates')->assertSeeText('A dining table');
});

test('photos in the initial request, a reply and a later revision each last 90 days from upload', function () {
    $start = now('Australia/Melbourne')->subDays(100)->setTime(4, 0)->toImmutable();
    $this->travelTo($start);
    $customer = User::factory()->create();
    $this->actingAs($customer);
    newGuestRequest($customer->email)->set('photos', [UploadedFile::fake()->image('room.jpg')])
        ->call('submit', 'test')->assertHasNoErrors();
    $quote = QuoteRequest::sole();
    $this->review->requestInformation($quote, 'Can we see the desk?');
    $this->travelTo($start->addDays(2));
    manageRequest($quote)->call('start', 'respond')->set('message', 'Here it is.')
        ->set('photos', [UploadedFile::fake()->image('desk.jpg')])->call('submit')->assertHasNoErrors();
    $this->review->provide($quote->refresh(), 60, 0);

    $this->travelTo($start->addDays(89));
    manageRequest($quote)->call('start', 'revise')->set('manualAddress', true)
        ->set('address', '1 Example Street')->set('suburb', 'Geelong')->set('postcode', '3220')
        ->set('photos', [UploadedFile::fake()->image('chair.jpg')])->call('submit')->assertHasNoErrors();
    [$room, $desk, $chair] = $quote->refresh()->job['photos'];

    $this->travelTo($start->addDays(90));
    app(PruneJobPhotos::class)();
    Storage::disk()->assertMissing($room);
    Storage::disk()->assertExists([$desk, $chair]);

    $this->travelTo($start->addDays(92));
    app(PruneJobPhotos::class)();
    Storage::disk()->assertMissing($desk);
    Storage::disk()->assertExists($chair);
    expect($quote->refresh()->job['photos'])->toBe([$chair])
        ->and($quote->stage)->toBe(QuoteStage::Review)->and($quote->version())->toBe(1);

    $this->travelTo($start->addDays(179));
    app(PruneJobPhotos::class)();
    Storage::disk()->assertMissing($chair);
    expect($quote->refresh()->job['photos'])->toBeEmpty();
});

test('unused estimates and unanswered questions expire and can be reopened for review', function (int $days) {
    $quote = reviewedQuote();
    if ($days === 14) {
        $this->review->provide($quote, 60, 0);
        $this->travel(7)->days();
        app(MaintainQuotes::class)();
        Notification::assertCount(2);
        $this->travel(7)->days();
    } else {
        $this->review->requestInformation($quote, 'What model?');
        $this->travel(7)->days();
    }
    app(MaintainQuotes::class)();
    expect($quote->refresh()->stage)->toBe(QuoteStage::Expired);
    manageRequest($quote)->call('start', 'revise')->set('manualAddress', true)
        ->set('address', '1 Example Street')->set('suburb', 'Geelong')->set('postcode', '3220')
        ->call('submit')->assertHasNoErrors()->assertRedirect();
    expect($quote->refresh()->stage)->toBe(QuoteStage::Review);
})->with([7, 14]);

test('a guest can accept and book only the reviewed details and a paid deposit closes the quote once', function () {
    newGuestRequest()->set('photos', [UploadedFile::fake()->image('desk.jpg')])->call('submit', 'test');
    $quote = QuoteRequest::sole();
    $this->get($quote->accessUrl());
    manageRequest($quote)->call('verifyEmail');
    $this->review->provide($quote->refresh(), 120, 35);
    $expiry = $quote->expires_at;
    manageRequest($quote)->call('start', 'accept')->assertSeeText('$145')->call('submit')
        ->assertRedirect(route('booking', ['quote' => $quote->reference]));
    expect($quote->refresh()->expires_at->equalTo($expiry))->toBeTrue();
    $this->assertDatabaseCount('booking_requests', 0);
    $form = Livewire::withQueryParams(['quote' => $quote->reference])->test(Booking::class)
        ->assertSet('step', 2)->assertSet('minutes', 120)->assertSet('travelFee', 35)
        ->assertSet('details.email', 'alex@example.test')->assertSet('description', 'Assemble my desk')
        ->call('adjustDuration', -30)->assertSet('minutes', 120)
        ->call('backToJob')->set('accessNotes', 'Side gate')->call('continueToDateAndTime')
        ->set('startTime', '13:00')->call('continueToDetails', 'token')->assertSet('step', 3)
        ->call('continueToReview')->call('submitBooking')->assertHasNoErrors();
    $booking = BookingRequest::sole();
    Storage::disk()->assertExists([$booking->job['photos'][0], $quote->job['photos'][0]]);
    expect($booking->job['photos'][0])->toStartWith('bookings/'.$booking->reference.'/');
    expect($quote->refresh()->currentStage())->toBe(QuoteStage::AwaitingDeposit)
        ->and($booking->labour)->toBe(110)->and($booking->travel_fee)->toBe(35)
        ->and($booking->job['accessNotes'])->toBe('Side gate')
        ->and($booking->payment_due_at->equalTo(now()->addMinutes(30)))->toBeTrue();
    $booking->update(['status' => 'paid']);
    manageRequest($quote)->assertSeeText('Booked')->assertSeeText('View booking')->assertDontSeeText('Continue booking');
    $this->flushSession();
    $this->get(route('booking', ['reference' => $booking->reference]))->assertDontSeeText($booking->customerReference());
    $this->get($quote->accessUrl());
    $this->get(route('booking', ['reference' => $booking->reference]))->assertSeeText($booking->customerReference());
    $this->get(route('booking', ['quote' => $quote->reference]))->assertRedirect(route('quotes.show', $quote->reference));
    $this->assertDatabaseCount('booking_requests', 1);
});

test('booking from an accepted quote still requires review after two missed visits', function () {
    $quote = reviewedQuote();
    $this->review->provide($quote, 90, 15);
    manageRequest($quote)->call('start', 'accept')->call('submit')->assertHasNoErrors();
    foreach ([1, 2] as $weeks) {
        BookingRequest::factory()->create(['user_id' => $quote->user_id, 'stage' => BookingStage::NoShow,
            'status' => 'paid', 'starts_at' => now()->subWeeks($weeks)]);
    }
    Livewire::withQueryParams(['quote' => $quote->reference])->test(Booking::class)
        ->set('startTime', '13:00')->call('continueToDetails', 'test')
        ->call('continueToReview')->assertSeeText('Submit request')->call('submitBooking')->assertHasNoErrors();
    expect($quote->refresh()->currentStage())->toBe(QuoteStage::VisitReview)
        ->and($quote->booking->stage)->toBe(BookingStage::AwaitingReview)
        ->and($quote->booking->checkout_id)->toBeNull();
    manageRequest($quote)->assertSeeText('Booking under review')->assertDontSeeText('Continue booking');
});

test('a customer booking from a quote keeps the expired offer in history with the replacement reference', function () {
    $quote = reviewedQuote();
    $this->review->provide($quote, 90, 15);
    manageRequest($quote)->call('start', 'accept')->call('submit')->assertHasNoErrors();
    $original = BookingRequest::factory()->create([
        'stage' => BookingStage::Expired, 'job' => [...$quote->job, 'quote' => $quote->customerReference()],
    ]);
    $quote->refresh()->booking()->associate($original)->save();

    Livewire::withQueryParams(['quote' => $quote->reference])->test(Booking::class)
        ->set('startTime', '13:00')->call('continueToDetails', 'test')
        ->call('continueToReview')->call('submitBooking')->assertHasNoErrors();

    $replacement = $quote->refresh()->booking;
    expect($replacement->stage)->toBe(BookingStage::AwaitingDeposit)
        ->and($original->refresh()->stage)->toBe(BookingStage::Expired)
        ->and($original->activity[0]['message'])->toBe($replacement->customerReference());
});

test('the agreed labour and travel prices follow a customer through booking and deposit review', function () {
    $quote = reviewedQuote();
    $this->review->provide($quote, 90, 15, labour: 75);
    manageRequest($quote)->call('start', 'accept')->assertSeeText('$90')->call('submit')
        ->assertRedirect(route('booking', ['quote' => $quote->reference]));

    $form = Livewire::withQueryParams(['quote' => $quote->reference])->test(Booking::class)
        ->assertSeeTextInOrder(['$75', '$15', '$90']);
    Livewire::withQueryParams(['draft' => $form->get('reference')])->test(Booking::class)
        ->assertSeeTextInOrder(['$75', '$15', '$90'])
        ->set('startTime', '13:00')->call('continueToDetails', 'test')->assertSet('step', 3)
        ->call('continueToReview')->assertHasNoErrors()->assertSeeTextInOrder(['$75', '$15', '$90', '$20', '$70'])
        ->call('submitBooking')->assertHasNoErrors();

    $booking = BookingRequest::sole();
    expect($booking->labour)->toBe(75)->and($booking->travel_fee)->toBe(15)->and($booking->minutes)->toBe(90);
});

test('a revised quote and a protected address cannot be changed through an old booking form', function () {
    $quote = reviewedQuote();
    $this->review->provide($quote, 90, 15);
    manageRequest($quote)->call('start', 'accept')->call('submit');
    $form = Livewire::withQueryParams(['quote' => $quote->reference])->test(Booking::class);
    Livewire::withQueryParams(['quote' => $quote->reference])->test(Booking::class)
        ->call('backToJob')->set('address', '3 Another Street')->assertForbidden();
    manageRequest($quote)->call('start', 'revise')->set('manualAddress', true)
        ->set('address', '3 Another Street')->set('suburb', 'Geelong')->set('postcode', '3220')
        ->call('submit')->assertHasNoErrors();
    $form->set('startTime', '13:00')->call('continueToDetails', 'test')->assertHasErrors('submission');
    $this->assertDatabaseCount('booking_requests', 0);
});

test('an unpaid booking returns to the estimate and bank processing only preserves it during the payment window', function () {
    $quote = reviewedQuote();
    $this->review->provide($quote, 60, 0);
    $deadline = $quote->expires_at;
    manageRequest($quote)->call('start', 'accept')->call('submit');
    Livewire::withQueryParams(['quote' => $quote->reference])->test(Booking::class)
        ->set('startTime', '13:00')->call('continueToDetails', 'test')->call('continueToReview')
        ->call('submitBooking')->assertHasNoErrors();
    $this->travel(30)->minutes();
    app(BookingDeposit::class)->check(BookingRequest::sole());
    expect($quote->refresh()->currentStage())->toBe(QuoteStage::Accepted)
        ->and($quote->expires_at->equalTo($deadline))->toBeTrue();
    Livewire::withQueryParams(['quote' => $quote->reference])->test(Booking::class)
        ->set('startTime', '14:00')->call('continueToDetails', 'test')->call('continueToReview')
        ->call('submitBooking')->assertHasNoErrors();
    $payment = $quote->refresh()->booking;
    $payment->update(['stage' => BookingStage::PaymentProcessing]);
    expect($quote->refresh()->currentStage())->toBe(QuoteStage::Processing);
    $this->travelTo($payment->payment_due_at);
    expect($quote->refresh()->currentStage())->toBe(QuoteStage::Accepted);
    $this->travelTo($deadline);
    expect(QuoteRequest::closed()->whereKey($quote->id)->exists())->toBeTrue();
    app(MaintainQuotes::class)();
    expect($quote->refresh()->stage)->toBe(QuoteStage::Expired);
    $this->get(route('dashboard'))->assertOk()->assertSeeTextInOrder(['Quote history', $quote->customerReference(), 'Expired']);
});
