<?php

use App\Actions\BookingHolds;
use App\Actions\BookingManagement;
use App\Livewire\AdministrationBookingDetails;
use App\Livewire\AdministrationCreate;
use App\Livewire\Booking;
use App\Models\AssistedDraft;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use App\Models\User;
use App\Notifications\BookingDecision;
use App\Notifications\BookingUpdate;
use Carbon\CarbonImmutable;
use Database\Seeders\AdministrationSeeder;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Stripe\Checkout\Session;
use Stripe\Service\Checkout\SessionService;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-12 08:00', 'Australia/Melbourne'));
    $this->seed(AdministrationSeeder::class);
    $this->actingAs(User::factory()->create()->assignRole('administrator'));
    Notification::fake();
    Http::preventStrayRequests();
    config([
        'services.google.places_key' => null,
        'services.google.routes_key' => null,
        'services.google.booking_base' => 'Private origin',
        'filesystems.default' => 'local',
    ]);
});

function assistedVisitForm(): Testable
{
    return Livewire::test(AdministrationCreate::class, ['booking' => true])
        ->call('enterManually')->set('details.firstName', 'Sam')->set('details.lastName', 'Taylor')
        ->set('details.mobile', '0491 570 006')->call('useCustomer')->assertHasNoErrors()
        ->assertSeeText('Continue to job details')->call('editJob')->assertSeeText('Parking and access')
        ->set('services', ['flatpack'])->set('description', 'Assemble a desk')
        ->set('address', '1 Example Street, Geelong VIC 3220');
}

test('an administrator can prepare and resume a priced visit without reserving a time or contacting anyone', function () {
    $this->travelBack();
    $this->travelTo(CarbonImmutable::yesterday('Australia/Melbourne')->setTime(8, 0));
    config(['services.google.routes_key' => 'test-routes']);
    Http::fake(['routes.googleapis.com/*' => Http::response([
        'geocodingResults' => ['origin' => ['type' => ['premise']], 'destination' => ['type' => ['street_address']]],
        'routes' => [['distanceMeters' => 12500]],
    ])]);
    $disk = Storage::fake('local');
    $form = assistedVisitForm()->set('accessNotes', 'Park near the gate')
        ->set('photos', [UploadedFile::fake()->image('desk.jpg')])
        ->call('prepareSchedule')->assertHasNoErrors()->assertSet('step', 'schedule')
        ->assertSet('travelFee', 15)->call('adjustDuration', 30)->assertSet('minutes', 90)
        ->call('reviewVisit')->assertHasErrors('startTime')
        ->set('startTime', '13:00')->call('reviewVisit')->assertHasNoErrors()->assertSet('step', 'visit')
        ->assertSeeTextInOrder(['1:00 pm to 2:30 pm', '$85', 'Travel (12.5 km)', '$15', '$100', '$20', '$80'])
        ->assertSeeText('Park near the gate')->call('finishLater')->assertRedirectToRoute('administration.bookings');

    $draft = AssistedDraft::sole();
    expect($draft->booking)->toBeTrue()
        ->and($draft->getRawOriginal('payload'))->not->toContain('Park near the gate', 'Assemble a desk');
    $photo = $form->get('draftPhotos')[0];
    $disk->assertExists($photo);
    $this->get(URL::temporarySignedRoute('job-photos.show', now()->addMinutes(10), ['path' => $photo]))->assertOk();
    $this->get(route('administration.bookings.create', ['draft' => $draft->id]))
        ->assertOk()->assertSeeText('Review booking')->assertSeeText('Park near the gate')->assertSeeText('$100');
    $this->get(route('administration.quotes.create', ['draft' => $draft->id]))->assertNotFound();
    $this->assertDatabaseCount('booking_requests', 0);
    expect(Cache::get('booking:holds', []))->toBeEmpty();
    Notification::assertNothingSent();
});

test('job checks, uncertain duration, short notice and unverified travel are handled before booking', function () {
    assistedVisitForm()->set('description', '')->set('address', 'No number')->set('productLinks.0', 'bad')
        ->call('prepareSchedule')->assertHasErrors(['description', 'address', 'productLinks.0'])
        ->set('description', 'Set up a TV')->set('address', '1 Example Street, Geelong VIC 3220')
        ->set('productLinks.0', 'https://example.test/desk')->call('prepareSchedule')->assertHasNoErrors()
        ->assertSeeText('We couldn’t verify the travel distance.')->set('startTime', '10:00')->call('reviewVisit')
        ->assertSeeText('less than 4 hours notice')->assertSeeText('$60 plus travel')->assertDontSeeText('Deposit when booking')
        ->call('editSchedule')->set('needsHelp', true)->assertSet('startTime', null)->call('reviewVisit')
        ->assertSeeText('needs more than 4 hours')->assertDontSeeText('Estimated total');
});

test('availability is checked again when reviewing and reopening a booking draft', function () {
    $form = assistedVisitForm()->call('prepareSchedule')->set('startTime', '13:00');
    $holds = app(BookingHolds::class);
    $holds->reserve('another-visit', CarbonImmutable::parse('2027-01-12 13:00', 'Australia/Melbourne'), 60, 'Other address', false);
    $form->call('reviewVisit')->assertHasErrors('startTime')->assertSet('step', 'schedule')
        ->assertDontSee('value="14:30"', false)->set('startTime', '15:00')->call('reviewVisit')->assertHasNoErrors();
    $holds->reserve('later-visit', CarbonImmutable::parse('2027-01-12 15:00', 'Australia/Melbourne'), 60, 'Other address', false);
    Livewire::withQueryParams(['draft' => $form->get('draftId')])->test(AdministrationCreate::class, ['booking' => true])
        ->assertSeeText('This time is no longer available.')->call('editSchedule')->assertSet('startTime', null);
});

test('accepted quotes carry the agreed job, duration and prices into a draft without granting customer access to the administrator', function () {
    $quote = QuoteRequest::factory()->create([
        'stage' => QuoteStage::Accepted, 'expires_at' => now()->addDays(2),
        'minutes' => 300, 'labour' => 190, 'travel_fee' => 24, 'versions' => [['total' => 214]],
    ]);
    $url = route('administration.bookings.create', ['quote' => $quote->reference]);
    $this->get(route('administration.quotes.show', $quote))->assertSee($url);
    $this->get($url)->assertOk()->assertSeeText('Accepted quote')->assertSeeText('$214');
    $this->assertDatabaseCount('assisted_drafts', 0);
    $form = Livewire::withQueryParams(['quote' => $quote->reference])->test(AdministrationCreate::class, ['booking' => true])
        ->assertSet('minutes', 300)->assertDontSeeText('Edit customer')->set('accessNotes', 'Use side gate')
        ->call('prepareSchedule')->assertDontSeeText('Add 30 minutes')->assertDontSee('value="11:30"', false)
        ->set('startTime', '12:00')->call('reviewVisit')->assertHasNoErrors()
        ->assertSeeTextInOrder(['5 hours', '$190', '$24', '$214', '$20', '$194']);
    expect($quote->refresh()->booking_request_id)->toBeNull()->and(session('quotes.access.'.$quote->reference))->toBeNull();
    $quote->stage = QuoteStage::Declined;
    $quote->save();
    $response = $this->get(route('administration.bookings.create', ['draft' => $form->get('draftId')]))
        ->assertOk()->assertDontSeeText('Review booking');
    $page = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
    $warning = $page->querySelector('main [role="group"][tabindex="-1"]');
    expect(trim($page->getElementById($warning->getAttribute('aria-labelledby'))->textContent))->toBe('This quote is no longer available for booking');
    expect($page->getElementById($warning->getAttribute('aria-describedby'))->textContent)->toContain('Check the quote before continuing.');
    Notification::assertNothingSent();
});

test('an assisted booking cannot use quote pricing controls or change the accepted job', function () {
    assistedVisitForm()->call('preparePricing')->assertForbidden();
    $quote = QuoteRequest::factory()->create(['stage' => QuoteStage::Accepted, 'minutes' => 90, 'travel_fee' => 0]);
    Livewire::withQueryParams(['quote' => $quote->reference])->test(AdministrationCreate::class, ['booking' => true])
        ->set('description', 'Different work')->assertForbidden();
});

test('a private approval covers only the reviewed visit and survives resuming its draft', function () {
    $form = assistedVisitForm()->call('prepareSchedule')->set('needsHelp', true)->call('reviewVisit')
        ->assertDontSeeText('Approve exceptions')->call('adjustVisit')->assertSeeText('Custom labour price')
        ->set('minutes', 300)->set('startTime', '10:00')->set('customLabour', true)->set('labour', '210')
        ->call('previewAdjustment')->assertHasErrors('travel')->assertSeeText('Enter a travel charge.')
        ->set('travel', '25')->call('previewAdjustment')->assertHasNoErrors()
        ->assertSeeTextInOrder(['10:00 am to 3:00 pm', '$210', '$25', '$235'])
        ->assertSeeText('We couldn’t verify the travel distance.')->assertSeeText('less than 4 hours notice')
        ->assertSeeText('longer than 4 hours')->assertSeeText('Standard labour is $260')
        ->call('approveExceptions')->assertHasErrors(['overrideConfirmed', 'overrideReason'])
        ->assertSeeText('Confirm that you approve the exceptions listed above.')
        ->set('overrideConfirmed', true)->set('overrideReason', 'Verified the drive by phone')
        ->call('approveExceptions')->assertHasNoErrors()->assertSeeText('Exceptions approved')
        ->assertSeeText('$215')->assertDontSeeText('Approve exceptions');

    $page = HTMLDocument::createFromString($form->html(), LIBXML_NOERROR);
    $status = $page->querySelector('[role="status"][tabindex="-1"]');
    expect(trim($page->getElementById($status->getAttribute('aria-labelledby'))->textContent))->toBe('Approved by you');
    expect($page->getElementById($status->getAttribute('aria-describedby'))->textContent)->toBe('Editing the visit will clear this approval.');

    $draft = AssistedDraft::sole();
    $approval = $draft->payload['visit']['exceptionApproval'];
    expect($approval['administrator'])->toBe(auth()->id());
    expect($approval['at'])->toBe(now()->toIso8601String());
    expect($draft->getRawOriginal('payload'))->not->toContain('Verified the drive by phone');

    Livewire::withQueryParams(['draft' => $form->get('draftId')])->test(AdministrationCreate::class, ['booking' => true])
        ->assertSeeText('Verified the drive by phone')->assertSeeText('Exceptions approved')
        ->call('adjustVisit')->set('travel', '35')->call('previewAdjustment')
        ->assertSeeText('$245')->assertSeeText('Approve exceptions')->assertDontSeeText('Verified the drive by phone');
    expect($draft->refresh()->payload['visit']['exceptionApproval'])->toBeNull();
    $this->assertDatabaseCount('booking_requests', 0);
    expect(Cache::get('booking:holds', []))->toBeEmpty();
    Notification::assertNothingSent();
});

test('a new clash cannot be approved as a pricing exception', function () {
    $form = assistedVisitForm()->call('prepareSchedule')->call('adjustVisit')
        ->set('startTime', '13:00')->set('travel', '0')->call('previewAdjustment')
        ->assertDontSeeText('Double booking')->set('overrideReason', 'Manually checked distance')->set('overrideConfirmed', true);

    app(BookingHolds::class)->reserve('another-visit', CarbonImmutable::parse('2027-01-12 13:30', 'Australia/Melbourne'), 60, 'Other address', false);
    $form->call('approveExceptions')->assertHasErrors('exceptions')->assertSet('overrideConfirmed', false)
        ->assertSeeText('Double booking. Another visit or hold runs from 1:30 pm to 2:30 pm.')
        ->assertDontSeeText('Approve exceptions')->assertSet('exceptionApproval', null)
        ->set('overrideConfirmed', true)->set('overrideReason', 'Checked again')
        ->call('approveExceptions')->assertHasErrors('exceptions')->assertSet('exceptionApproval', null);
    expect(AssistedDraft::sole()->payload['visit']['exceptionApproval'])->toBeNull();
    expect(array_keys(Cache::get('booking:holds')))->toBe(['another-visit']);
});

test('manual times flag travel, working hours and calendar blocks without changing the agreed quote', function () {
    $quote = QuoteRequest::factory()->create(['stage' => QuoteStage::Accepted, 'minutes' => 90, 'labour' => 70, 'travel_fee' => 12]);
    app(BookingHolds::class)->reserve('first', CarbonImmutable::parse('2027-01-12 13:00', 'Australia/Melbourne'), 60, 'Other address', false);
    DB::table('calendar_blocks')->insert([
        'first_date' => '2027-01-12', 'last_date' => '2027-01-12', 'weekly' => false,
        'start_minute' => 1020, 'end_minute' => 1080, 'reason' => 'Unavailable',
    ]);
    Livewire::withQueryParams(['quote' => $quote->reference])->test(AdministrationCreate::class, ['booking' => true])
        ->call('prepareSchedule')->call('adjustVisit')->assertDontSeeText('Custom labour price')
        ->set('startTime', '14:30')->call('previewAdjustment')->assertSeeText('enough time to prepare and travel')
        ->call('adjustVisit')->set('startTime', '17:00')->call('previewAdjustment')
        ->assertSeeText('outside working hours')->assertSeeText('overlaps blocked time')
        ->assertSeeTextInOrder(['$70', '$12', '$82'])->call('adjustVisit')->set('minutes', 60)->assertForbidden();
});

test('manual visit fields describe their errors alongside any travel instructions', function () {
    $form = assistedVisitForm()->call('prepareSchedule')->call('adjustVisit')
        ->set('visitDate', null)->call('previewAdjustment')->assertHasErrors(['visitDate', 'startTime']);

    $page = HTMLDocument::createFromString($form->html(), LIBXML_NOERROR);
    $date = $page->querySelector('input[name="visitDate"]');
    expect(trim($page->getElementById($date->getAttribute('aria-describedby'))->textContent))->toBe('Choose a date.');

    $form->set('visitDate', '2027-01-12')->set('startTime', '15:00')->set('customLabour', true)
        ->call('previewAdjustment')->assertHasErrors(['labour', 'travel']);

    $page = HTMLDocument::createFromString($form->html(), LIBXML_NOERROR);
    $labour = $page->querySelector('input[name="labour"]');
    $travel = $page->querySelector('input[name="travel"]');
    $descriptions = collect(explode(' ', $travel->getAttribute('aria-describedby')))
        ->map(fn (string $id): string => trim($page->getElementById($id)->textContent));

    expect(trim($page->getElementById($labour->getAttribute('aria-describedby'))->textContent))->toBe('Enter a custom labour price.')
        ->and($descriptions->all())->toContain('Distance unknown. Enter the travel charge.', 'Enter a travel charge. Enter 0 for free travel.');
});

test('manual adjustments reject past times and invalid prices and can return to standard rates', function () {
    assistedVisitForm()->call('prepareSchedule')->call('adjustVisit')->set('startTime', '07:30')
        ->set('travel', '0')->set('customLabour', true)->set('labour', '10')
        ->call('previewAdjustment')->assertHasErrors('labour')->assertSeeText('The total must cover the $20 deposit.')
        ->set('labour', '40')->call('previewAdjustment')->assertHasErrors('startTime')->assertSeeText('Choose a future start time')
        ->set('startTime', '15:00')->call('previewAdjustment')->assertSeeText('$40')
        ->call('adjustVisit')->call('editSchedule')->assertSeeText('$60 plus travel')->assertSet('travelFee', null);
});

test('a travel override is cleared for a different address and long visits stay flagged on returning to standard times', function () {
    config(['services.google.routes_key' => 'test-routes']);
    Http::fake(['routes.googleapis.com/*' => Http::sequence()
        ->push([
            'geocodingResults' => ['origin' => ['type' => ['premise']], 'destination' => ['type' => ['street_address']]],
            'routes' => [['distanceMeters' => 12500]],
        ])->push([
            'geocodingResults' => ['origin' => ['type' => ['premise']], 'destination' => ['type' => ['street_address']]],
            'routes' => [['distanceMeters' => 21500]],
        ])]);

    assistedVisitForm()->call('prepareSchedule')->set('startTime', '12:00')->call('adjustVisit')
        ->set('travel', '0')->call('previewAdjustment')->assertSeeText('Standard travel is $15. You’ve entered $0.')
        ->call('editJob')->set('address', '2 Example Street, Torquay VIC 3228')->call('prepareSchedule')
        ->assertSet('travel', '')->set('travel', '35')->set('minutes', 300)->call('previewAdjustment')
        ->assertSeeText('outside our standard service area')->assertSeeText('$295')
        ->call('adjustVisit')->call('editSchedule')->assertSeeText('Duration and time to confirm')->assertSet('startTime', null);
});

function reviewedAssistedVisit(string $email = '', string $time = '13:00'): Testable
{
    $form = assistedVisitForm();
    if ($email !== '') {
        $form->call('editCustomer')->set('details.email', $email)->call('useCustomer');
    }

    return $form->call('prepareSchedule')->call('adjustVisit')->set('travel', '15')->set('startTime', $time)
        ->call('previewAdjustment')->assertHasNoErrors()->assertDontSeeText('Customer approval and deposit')
        ->set('overrideReason', 'Checked distance privately')->set('overrideConfirmed', true)
        ->call('approveExceptions')->assertHasNoErrors()->assertSeeText('Customer approval and deposit');
}

test('urgent assisted bookings skip the payment window only for deposits already received', function (string $method) {
    $this->mock(SessionService::class)->shouldNotReceive('create');
    $form = reviewedAssistedVisit('sam@example.test', '09:30')
        ->set('bookingAction', 'link')->set('approvalMethod', 'phone')->set('approvalConfirmed', true)
        ->call('issueBooking')->assertHasErrors('schedule')->assertSeeText('Allowing 60 minutes.');
    $this->assertDatabaseCount('booking_requests', 0);
    Notification::assertNothingSent();
    $form->set('bookingAction', $method)->set('approvalMethod', 'phone')->set('approvalConfirmed', true)
        ->set('depositReceived', true)->call('issueBooking')->assertHasNoErrors()->assertRedirect();
    expect(BookingRequest::sole()->status)->toBe('paid');
})->with(['cash', 'payid']);

test('an assisted offer checks the last possible reply before reserving the time', function () {
    $form = reviewedAssistedVisit('sam@example.test', '11:00')
        ->assertSeeHtmlInOrder(['How would you like to proceed?', 'name="replyBy"', 'name="approvalMethod"'])
        ->set('bookingAction', 'offer')
        ->set('replyBy', '2027-01-12T09:01')->call('issueBooking')->assertHasErrors('replyBy');
    $page = HTMLDocument::createFromString($form->html(), LIBXML_NOERROR);
    $deadline = $page->querySelector('input[name="replyBy"]');
    expect($page->getElementById($deadline->getAttribute('aria-describedby'))->textContent)->toContain('9:00 am');

    $form->set('replyBy', '2027-01-12T09:00')->call('issueBooking')->assertHasNoErrors()->assertRedirect();
    expect(BookingRequest::sole()->canConfirm())->toBeTrue();
});

test('switching from cash to PayID requires fresh confirmation of approval and payment', function () {
    reviewedAssistedVisit()->set('bookingAction', 'cash')->set('approvalMethod', 'phone')
        ->set('approvalConfirmed', true)->set('depositReceived', true)
        ->set('bookingAction', 'payid')->set('approvalMethod', 'phone')
        ->call('issueBooking')->assertHasErrors(['approvalConfirmed', 'depositReceived']);

    $this->assertDatabaseCount('booking_requests', 0);
    Notification::assertNothingSent();
});

test('verified manual deposits require customer agreement and a receipt before confirming one visit', function (string $method) {
    config(['app.owner.email' => 'alerts@example.test']);
    $form = reviewedAssistedVisit()->assertDontSeeText('Email a deposit link')
        ->assertDontSee('name="replyBy"', false)->assertSee('name="approvalMethod"', false)
        ->set('bookingAction', 'link')
        ->set('approvalMethod', 'phone')->set('approvalConfirmed', true)->call('issueBooking')->assertHasErrors('bookingAction')
        ->set('bookingAction', $method)->call('issueBooking')
        ->assertHasErrors(['approvalMethod', 'approvalConfirmed', 'depositReceived'])
        ->assertSeeText('Confirm you have received the $20 deposit.')
        ->set('approvalMethod', 'other')->set('approvalConfirmed', true)->set('depositReceived', true)
        ->call('issueBooking')->assertHasErrors('approvalNotes');
    $page = HTMLDocument::createFromString($form->html(), LIBXML_NOERROR);
    $notes = $page->querySelector('textarea[name="approvalNotes"]');
    $descriptions = collect(explode(' ', $notes->getAttribute('aria-describedby')))
        ->map(fn (string $id): string => trim($page->getElementById($id)->textContent));
    expect($descriptions->all())->toContain('Only visible to administrators.', 'Describe how the customer approved the visit.');
    $this->assertDatabaseCount('booking_requests', 0);
    $form->set('approvalNotes', 'Received a signed note')->call('issueBooking')->assertHasNoErrors();
    $booking = BookingRequest::sole();
    $form->assertRedirectToRoute('administration.bookings.show', $booking);
    expect($booking->stage)->toBe(BookingStage::Confirmed)
        ->and($booking->status)->toBe('paid')->and($booking->payment_method)->toBe($method)
        ->and($booking->checkout_id)->toBeNull()->and($booking->payment_due_at)->toBeNull()
        ->and($booking->details['mobile'])->toBe('+61491570006')
        ->and($booking->job)->not->toHaveKey('overrideReason')
        ->and($booking->getRawOriginal('activity'))->not->toContain('Received a signed note');
    $this->assertDatabaseCount('assisted_drafts', 0);
    $this->get(route('administration.bookings.show', $booking))->assertOk()
        ->assertSeeText('Received a signed note')->assertSeeText('Checked distance privately')->assertSeeText('Deposit paid');
    Notification::assertSentOnDemandTimes(BookingUpdate::class, 1);
    Notification::assertSentOnDemand(BookingUpdate::class, fn ($mail) => $mail->forOwner);
    BookingManagement::cancel($booking, 'Unable to attend.');
    $booking->save();
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $booking])->call('begin', 'refund')
        ->assertSeeText($method === 'cash' ? 'returned $20 in cash' : 'through your banking app')
        ->call('save')->assertHasNoErrors();
    expect($booking->refresh()->refund_status)->toBe('refunded');
})->with(['cash', 'payid']);

test('assisted visits can be edited without email while mobile and optional email are validated', function () {
    reviewedAssistedVisit()->set('bookingAction', 'cash')->set('approvalMethod', 'phone')
        ->set('approvalConfirmed', true)->set('depositReceived', true)->call('issueBooking')->assertHasNoErrors();
    $visit = BookingRequest::sole();
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->call('begin', 'edit')->assertSeeText('Email (optional)')
        ->set('contact.email', 'invalid')->set('contact.mobile', '')->call('save')
        ->assertHasErrors(['contact.email' => 'email', 'contact.mobile' => 'required'])
        ->set('contact.email', '')->set('contact.mobile', '0491 570 007')
        ->set('accessNotes', 'Use the side entrance')->call('save')->assertHasNoErrors()->assertRedirect();

    expect($visit->refresh()->details['email'])->toBe('')
        ->and($visit->details['mobile'])->toBe('+61491570007')
        ->and($visit->job['accessNotes'])->toBe('Use the side entrance');
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->call('begin', 'move')->assertHasErrors('management')
        ->assertSeeText('Add an email address in Edit details before sending an offer or request.');
    expect($visit->refresh()->stage)->toBe(BookingStage::Confirmed)->and($visit->replacement_at)->toBeNull();
    Notification::assertSentOnDemandTimes(BookingDecision::class, 0);

    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->call('begin', 'edit')->set('contact.email', 'sam@example.test')->call('save')->assertHasNoErrors();
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit->refresh()])
        ->call('begin', 'move')->assertHasNoErrors()->assertSeeText('Send offer');
});

test('an emailed visit holds the agreed quote until acceptance and only then starts the payment window', function () {
    $this->fakeStripeCheckout();
    $disk = Storage::fake('local');
    $quote = QuoteRequest::factory()->create(['stage' => QuoteStage::Accepted, 'minutes' => 90, 'labour' => 75, 'travel_fee' => 12, 'expires_at' => now()->addDays(2)]);
    $path = 'quotes/'.$quote->reference.'/photo.jpg';
    $disk->put($path, 'private');
    $quote->job = [...$quote->job, 'photos' => [$path]];
    $quote->save();
    Livewire::withQueryParams(['quote' => $quote->reference])->test(AdministrationCreate::class, ['booking' => true])
        ->call('prepareSchedule')->set('startTime', '13:00')->call('reviewVisit')
        ->set('bookingAction', 'offer')->set('replyBy', '2027-01-12T13:00')->call('issueBooking')->assertHasErrors('replyBy')
        ->set('replyBy', '')->call('issueBooking')->assertHasNoErrors()->assertRedirect();
    $booking = BookingRequest::sole();
    expect($booking->canConfirm())->toBeTrue()->and($booking->payment_due_at)->toBeNull()
        ->and($booking->response_due_at->equalTo(now()->addHours(3)))->toBeTrue()
        ->and($quote->refresh()->currentStage())->toBe(QuoteStage::AwaitingVisitApproval);
    $disk->assertExists([$path, 'bookings/'.$booking->reference.'/photo.jpg']);
    $this->get(route('administration.bookings.create', ['quote' => $quote->reference]))->assertSeeText('This quote is no longer available');
    Notification::assertSentOnDemandTimes(BookingDecision::class, 1);
    Notification::assertSentOnDemand(BookingDecision::class, fn ($mail, $channels, $recipient) => $mail->toMail($recipient)->actionUrl === $booking->accessUrl() && str_contains($mail->message, '$87'));
    auth()->logout();
    $this->get($booking->accessUrl())->assertRedirect();
    $this->travel(30)->minutes();
    Livewire::test(Booking::class, ['reference' => $booking->reference])->assertSeeText('Confirm booking')
        ->call('confirmVisit', $booking->offerVersion())->assertHasNoErrors()->assertRedirect();
    expect($booking->refresh()->payment_method)->toBe('stripe')
        ->and($booking->payment_due_at->equalTo(now()->addMinutes(30)))->toBeTrue()
        ->and($quote->refresh()->currentStage())->toBe(QuoteStage::AwaitingDeposit);
});

test('a replacement booking returns a reopened quote offer to history and prevents sending it again', function () {
    $quote = QuoteRequest::factory()->create([
        'stage' => QuoteStage::Accepted, 'minutes' => 90, 'labour' => 75, 'travel_fee' => 12, 'expires_at' => now()->addDays(2),
    ]);
    $original = BookingRequest::factory()->create([
        'stage' => BookingStage::Expired, 'job' => [...$quote->job, 'quote' => $quote->customerReference()],
    ]);
    $quote->booking()->associate($original)->save();
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $original->refresh()])
        ->call('begin', 'reopen')->call('save')->assertHasNoErrors();
    $tab = Livewire::test(AdministrationBookingDetails::class, ['booking' => $original->refresh()])
        ->call('begin', 'approve')->assertHasNoErrors();

    Livewire::withQueryParams(['quote' => $quote->reference])->test(AdministrationCreate::class, ['booking' => true])
        ->call('prepareSchedule')->set('startTime', '13:00')->call('reviewVisit')
        ->set('bookingAction', 'cash')->set('approvalMethod', 'phone')->set('approvalConfirmed', true)
        ->set('depositReceived', true)->call('issueBooking')->assertHasNoErrors()->assertRedirect();

    $tab->call('save')->assertHasErrors('management');
    $replacement = $quote->refresh()->booking;
    expect($replacement->stage)->toBe(BookingStage::Confirmed)
        ->and($original->refresh()->stage)->toBe(BookingStage::Expired);
    $this->get(route('administration.bookings.show', $original))->assertOk()
        ->assertSeeText('Offer replaced')->assertSeeText($replacement->customerReference())->assertDontSeeText('Reopen request');
    Notification::assertSentOnDemandTimes(BookingDecision::class, 0);
});

test('a deposit link uses Stripe and does not confirm payment before the customer pays', function () {
    config(['services.stripe.secret' => 'sk_test_example', 'services.stripe.key' => 'pk_test_example']);
    $this->mock(SessionService::class)->shouldReceive('create')->once()->withArgs(fn ($data) => $data['customer_email'] === 'sam@example.test' && $data['line_items'][0]['price_data']['unit_amount'] === 2000
    )->andReturn(Session::constructFrom(['id' => 'cs_test_link', 'client_secret' => 'cs_test_secret_link', 'livemode' => false]));
    reviewedAssistedVisit('sam@example.test')->set('bookingAction', 'link')
        ->set('approvalMethod', 'phone')->set('approvalConfirmed', true)->call('issueBooking')
        ->assertHasNoErrors()->assertRedirect();
    $booking = BookingRequest::sole();
    expect($booking->stage)->toBe(BookingStage::AwaitingDeposit)->and($booking->checkout_id)->toBe('cs_test_link')
        ->and($booking->payment_due_at->equalTo(now()->addMinutes(30)))->toBeTrue()
        ->and(session('bookings.access.'.$booking->reference))->toBeNull();
    Notification::assertSentOnDemand(BookingDecision::class, fn ($mail, $channels, $recipient) => $recipient->routes['mail'] === 'sam@example.test' && $mail->toMail($recipient)->actionUrl === $booking->accessUrl()
        && ! str_contains($mail->message, 'Checked distance privately') && $mail->shouldSend($recipient, 'mail'));
    Notification::assertSentOnDemandTimes(BookingUpdate::class, 0);
    $this->travel(31)->minutes();
    Notification::assertSentOnDemand(BookingDecision::class, fn ($mail, $channels, $recipient) => ! $mail->shouldSend($recipient, 'mail'));
});

test('approval cannot be reused for a new conflict or a draft changed by another tab', function () {
    $form = reviewedAssistedVisit()->set('bookingAction', 'cash')->set('approvalMethod', 'phone')
        ->set('approvalConfirmed', true)->set('depositReceived', true);
    $draft = $form->get('draftId');
    $other = Livewire::withQueryParams(['draft' => $draft])->test(AdministrationCreate::class, ['booking' => true]);
    $other->assertSet('bookingAction', '')->call('adjustVisit')->assertSet('approvalConfirmed', false);
    $form->call('issueBooking')->assertHasErrors('submission');
    $other->call('previewAdjustment')->set('overrideReason', 'Distance checked')->set('overrideConfirmed', true)
        ->call('approveExceptions')->set('bookingAction', 'cash')->set('approvalMethod', 'phone')
        ->set('approvalConfirmed', true)->set('depositReceived', true);
    app(BookingHolds::class)->reserve('new-hold', CarbonImmutable::parse('2027-01-12 13:00', 'Australia/Melbourne'), 60, 'Other', false);
    $other->call('issueBooking')->assertHasErrors('exceptions')->assertSeeText('Double booking')->assertSet('depositReceived', false);
    $this->assertDatabaseCount('booking_requests', 0);
    $this->assertDatabaseCount('assisted_drafts', 1);
    Notification::assertNothingSent();
});

test('a standard visit is issued once and a second tab cannot record the same deposit', function () {
    config(['services.google.routes_key' => 'test-routes']);
    Http::fake(['routes.googleapis.com/*' => Http::response([
        'geocodingResults' => ['origin' => ['type' => ['premise']], 'destination' => ['type' => ['street_address']]],
        'routes' => [['distanceMeters' => 9000]],
    ])]);
    $first = assistedVisitForm()->call('prepareSchedule')->set('startTime', '13:00')->call('reviewVisit')
        ->assertSeeText('Customer approval and deposit')->assertDontSeeText('Approve exceptions');
    $second = Livewire::withQueryParams(['draft' => $first->get('draftId')])->test(AdministrationCreate::class, ['booking' => true]);
    foreach ([$first, $second] as $tab) {
        $tab->set('bookingAction', 'cash')->set('approvalMethod', 'person')
            ->set('approvalConfirmed', true)->set('depositReceived', true);
    }
    $first->call('issueBooking')->assertHasNoErrors()->assertRedirect();
    $second->call('issueBooking')->assertHasErrors('exceptions')->assertNoRedirect();
    $booking = BookingRequest::sole();
    expect($booking->labour)->toBe(60)->and($booking->travel_fee)->toBe(0);
    Notification::assertSentOnDemandTimes(BookingUpdate::class, 1);
});

test('a failed online checkout preserves the draft without creating a booking or notifying anyone', function () {
    config(['services.stripe.secret' => '']);
    reviewedAssistedVisit('sam@example.test')->set('bookingAction', 'link')->set('approvalMethod', 'phone')
        ->set('approvalConfirmed', true)->call('issueBooking')->assertHasErrors('paymentMethod')
        ->assertSeeText('Online payments are unavailable.')->assertNoRedirect();
    $this->assertDatabaseCount('booking_requests', 0);
    $this->assertDatabaseCount('assisted_drafts', 1);
    Notification::assertNothingSent();
});

test('an assisted booking cannot take a customer hold even with a verified deposit', function () {
    app(BookingHolds::class)->reserve('earlier', CarbonImmutable::parse('2027-01-12 13:00', 'Australia/Melbourne'), 60, 'Other address', false);
    $form = assistedVisitForm()->call('prepareSchedule')->call('adjustVisit')->set('travel', '0')->set('startTime', '13:00')
        ->call('previewAdjustment')->assertSeeText('Double booking')->call('issueBooking')->assertHasErrors('exceptions');
    $this->travel(1)->minute();
    $form->set('overrideReason', 'Checked again')->set('overrideConfirmed', true)->call('approveExceptions')
        ->assertHasErrors('exceptions')->assertSet('exceptionApproval', null)
        ->set('bookingAction', 'payid')->set('approvalMethod', 'phone')->set('approvalConfirmed', true)->set('depositReceived', true)
        ->call('issueBooking')->assertHasErrors('exceptions')->assertSet('depositReceived', false);
    $this->assertDatabaseCount('booking_requests', 0);
    expect(array_keys(Cache::get('booking:holds')))->toBe(['earlier']);
});
