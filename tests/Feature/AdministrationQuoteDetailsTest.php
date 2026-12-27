<?php

use App\Actions\QuoteLifecycle;
use App\Livewire\AdministrationQuoteDetails;
use App\Livewire\AdministrationQuotes;
use App\Livewire\ManageQuote;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use App\Models\User;
use App\Notifications\QuoteUpdate;
use Database\Seeders\AdministrationSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

function estimateAdministrator(): User
{
    test()->seed(AdministrationSeeder::class);
    $admin = User::factory()->create()->assignRole('administrator');
    test()->actingAs($admin);

    return $admin;
}

test('preparing an estimate uses the recorded driving distance and allows a manual price', function (?int $metres, string $travel) {
    estimateAdministrator();
    $quote = QuoteRequest::factory()->make(['stage' => QuoteStage::Review]);
    $quote->job = [...$quote->job, 'metres' => $metres];
    $quote->save();

    Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])
        ->assertSeeText('Prepare estimate')->call('prepareEstimate')
        ->assertSet('travel', $travel)->assertSeeText('Standard labour')->assertSeeText('$60')
        ->set('minutes', 120)->assertSeeText('$110')->set('travel', '22')
        ->call('previewReview')->assertHasNoErrors()->assertSeeTextInOrder(['$110', '$22', '$132', '$20', '$112'])
        ->call('editReview')->assertSet('travel', '22')->call('cancelReview')->assertSeeText('Prepare estimate');
    expect($quote->refresh()->total())->toBeNull();
})->with([[10000, '0'], [10001, '15'], [20000, '15'], [20001, ''], [null, '']]);

test('only the previewed estimate is sent and the customer sees the agreed price and message', function () {
    $this->travelTo('2027-01-22 15:00:00 UTC');
    Notification::fake();
    estimateAdministrator();
    $customer = User::factory()->create();
    $quote = QuoteRequest::factory()->create(['stage' => QuoteStage::Review, 'user_id' => $customer->id]);

    $page = Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])
        ->call('prepareEstimate')->set('minutes', 90)->set('customLabour', true)
        ->assertSeeText('$85')->set('labour', '75')->set('travel', '15')
        ->set('message', 'We can assemble both desks.')->call('previewReview')->assertHasNoErrors()
        ->assertSeeTextInOrder(['Estimate preview', '1 hour 30 minutes', '$75', '$15', '$90', '$20', '$70',
            'We can assemble both desks.', 'Valid until 6 February 2027'])
        ->call('editReview')->assertSet('labour', '75')->assertSet('message', 'We can assemble both desks.')
        ->call('sendReview')->assertHasErrors('review');
    Notification::assertNothingSent();

    $page->call('previewReview')->call('sendReview')->assertHasNoErrors()
        ->assertRedirect(route('administration.quotes.show', $quote));
    Notification::assertSentOnDemandTimes(QuoteUpdate::class, 1);
    expect($quote->refresh()->stage)->toBe(QuoteStage::Provided)
        ->and($quote->expires_at->equalTo(now()->addDays(14)))->toBeTrue()
        ->and($quote->remind_at->equalTo(now()->addDays(7)))->toBeTrue()
        ->and($quote->versions[0]['total'])->toBe(90);
    Livewire::test(AdministrationQuotes::class)->assertSet('tab', 'waiting')->assertSeeText('$90');
    $this->actingAs($customer)->get(route('quotes.show', $quote->reference))->assertOk()
        ->assertSeeTextInOrder(['Your estimate', '$75', '$15', '$90', '$20', '$70', 'We can assemble both desks.']);
});

test('revision requests show the original job and prices until a replacement becomes current', function () {
    $this->travelTo('2027-01-22 15:00:00 UTC');
    Notification::fake();
    $admin = estimateAdministrator();
    $customer = User::factory()->create();
    $quote = QuoteRequest::factory()->create(['stage' => QuoteStage::Review, 'user_id' => $customer->id]);
    $url = route('administration.quotes.show', $quote);
    $this->get($url)->assertDontSeeText('Revision requested')->assertDontSeeText('Previous estimates');

    $lifecycle = app(QuoteLifecycle::class);
    $lifecycle->provide($quote, 90, 15, labour: 75);
    $this->get($url)->assertDontSeeText('Previous estimates');
    $this->actingAs($customer);
    $lifecycle->customer($quote->reference, 1, 'revise', ['job' => [
        'description' => 'A table and four chairs', 'address' => '2 Example Street, Geelong VIC', 'metres' => 7000,
    ]]);

    $this->actingAs($admin);
    Livewire::test(AdministrationQuotes::class)->assertSet('tab', 'attention')
        ->assertSeeText('Revision requested')->assertDontSeeText('A dining table')
        ->set('sort', 'name')->assertSeeText('Revision requested');
    $this->get($url)->assertOk()->assertSeeTextInOrder([
        'Revision requested', 'A table and four chairs', 'Previous estimates', '23 January 2027, 2:00 am',
        'A dining table', '1 Example Street, Geelong VIC', 'Labour (1 hour 30 minutes)', '$75', 'Travel', '$15', '$90',
    ]);

    $this->travel(1)->day();
    $lifecycle->provide($quote->refresh(), 120, 0);
    Livewire::test(AdministrationQuotes::class)->assertSet('tab', 'waiting')->assertDontSeeText('Revision requested');
    $this->get($url)->assertDontSeeText('Revision requested')
        ->assertSeeTextInOrder(['$110', 'Previous estimates', 'A dining table', '$90'])
        ->assertSeeText('A table and four chairs')->assertDontSeeText('24 January 2027, 2:00 am');
});

test('previous estimates show newest first and recover older labour prices from the saved total', function () {
    estimateAdministrator();
    $older = [
        'date' => '2026-12-01T00:00:00Z', 'job' => ['description' => '<b>Single desk</b>', 'address' => '1 Example Street'],
        'minutes' => 60, 'travel' => 15, 'total' => 70, 'note' => '',
    ];
    $newer = [
        'date' => '2026-12-02T00:00:00Z', 'job' => ['description' => 'Two desks', 'address' => '2 Example Street', 'metres' => 12500],
        'minutes' => 120, 'labour' => 100, 'travel' => 15, 'total' => 115, 'note' => '',
    ];
    $quote = QuoteRequest::factory()->create(['stage' => QuoteStage::Review, 'versions' => [$older, $newer]]);

    $this->get(route('administration.quotes.show', $quote))->assertOk()
        ->assertSeeTextInOrder(['Previous estimates', 'Two desks', '$100', 'Travel (12.5 km)', '$15', '$115', '1 Example Street', '$55', '$15', '$70'])
        ->assertSee('<b>Single desk</b>')->assertDontSee('<b>Single desk</b>', false);
});

test('estimates require valid amounts and a total that covers the deposit', function () {
    Notification::fake();
    estimateAdministrator();
    $quote = QuoteRequest::factory()->create(['stage' => QuoteStage::Review]);

    Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])
        ->call('prepareEstimate')->set('customLabour', true)->call('previewReview')
        ->assertHasErrors(['travel' => 'required', 'labour' => 'required'])
        ->set('travel', '-1')->set('labour', '45.75')->set('minutes', 75)->call('previewReview')
        ->assertHasErrors(['travel', 'labour', 'minutes'])
        ->set('minutes', 60)->set('travel', '0')->set('labour', '19')->call('previewReview')
        ->assertSeeText('The total must cover the $20 deposit.')
        ->set('customLabour', false)->call('previewReview')->assertHasNoErrors()
        ->assertSeeText('$60')->assertSeeText('Free')
        ->set('travel', '12')->call('sendReview')->assertHasErrors('review');
    Notification::assertNothingSent();
});

test('changes to a job or administrator access invalidate an open estimate', function () {
    Notification::fake();
    $admin = estimateAdministrator();
    $quote = QuoteRequest::factory()->create(['stage' => QuoteStage::Review]);
    $page = Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])
        ->call('prepareEstimate')->set('travel', '0')->call('previewReview')->assertHasNoErrors();

    $quote->update(['job' => [...$quote->job, 'description' => 'Different desk']]);
    $page->call('sendReview')->assertHasErrors('submission');
    $admin->removeRole('administrator');
    $page->call('sendReview')->assertForbidden();
    Notification::assertNothingSent();
    expect($quote->refresh()->stage)->toBe(QuoteStage::Review);
});

test('a quote that has already been sent cannot be prepared again', function () {
    estimateAdministrator();
    $quote = QuoteRequest::factory()->create(['stage' => QuoteStage::Provided, 'minutes' => 60, 'travel_fee' => 0]);

    Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])->assertDontSeeText('Prepare estimate')
        ->call('prepareEstimate')->assertForbidden();
});

test('an administrator can preview and edit a question and review the guest reply on the same quote', function () {
    $this->travelTo('2025-01-22 15:00:00 UTC');
    Notification::fake();
    Storage::fake();
    $admin = estimateAdministrator();
    $quote = QuoteRequest::factory()->create(['stage' => QuoteStage::Review, 'verified_at' => now()]);
    $question = 'Can you send a photo of the desk and the product link?';

    $page = Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])
        ->assertSeeText('Request information')->call('requestInformation')
        ->assertDontSeeText('Standard labour')->set('message', 'Which desk?')
        ->call('previewReview')->assertHasNoErrors()->call('editReview')->assertSet('message', 'Which desk?')
        ->set('message', $question)->call('previewReview')
        ->assertSeeTextInOrder(['Request preview', $quote->details['email'], $question, 'Response due by 30 January 2025', 'Send request'])
        ->assertDontSeeText('Deposit when booking');
    Notification::assertNothingSent();

    $page->call('sendReview')->assertHasNoErrors()->assertRedirect(route('administration.quotes.show', $quote));
    expect($quote->refresh()->stage)->toBe(QuoteStage::Response)
        ->and($quote->remind_at->equalTo(now()->addDays(3)))->toBeTrue()
        ->and($quote->expires_at->equalTo(now()->addDays(7)))->toBeTrue()
        ->and($quote->version())->toBe(0);
    Notification::assertSentOnDemand(QuoteUpdate::class, function (QuoteUpdate $notification, array $channels, object $recipient) use ($quote): bool {
        $mail = $notification->toMail($recipient);
        expect($mail->actionUrl)->toBe($quote->accessUrl());
        expect($notification->message)->toContain('30 January 2025, 2:00 am');

        return $recipient->routes['mail'] === $quote->details['email'];
    });
    Livewire::test(AdministrationQuotes::class)->assertSet('tab', 'waiting')->assertSeeText($quote->customerReference());
    Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])->assertSeeText('Information requested')
        ->assertDontSeeText('Prepare estimate')->call('requestInformation')->assertForbidden();

    auth()->logout();
    $this->get($quote->accessUrl())->assertRedirect(route('quotes.show', $quote->reference));
    Livewire::test(ManageQuote::class, ['reference' => $quote->reference])->assertSeeText($question)
        ->call('start', 'respond')->set('message', 'Here is the desk.')
        ->set('productLinks.0', 'https://example.test/desk')->set('photos', [UploadedFile::fake()->image('desk.jpg')])
        ->call('submit')->assertHasNoErrors()->assertRedirect();

    $this->actingAs($admin);
    Livewire::test(AdministrationQuotes::class)->assertSet('tab', 'attention')->assertSeeText($quote->customerReference());
    $this->get(route('administration.quotes.show', $quote))->assertOk()
        ->assertSeeTextInOrder([$question, 'Here is the desk.', 'Prepare estimate'])
        ->assertSee('https://example.test/desk')->assertSee('View job photo 1');
});

test('information requests reject blank, changed and stale previews without notifying the customer', function () {
    Notification::fake();
    estimateAdministrator();
    $quote = QuoteRequest::factory()->create(['stage' => QuoteStage::Review]);

    $page = Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])
        ->call('requestInformation')->set('message', '   ')->call('previewReview')
        ->assertHasErrors(['message' => 'required'])->assertSeeText('Tell the customer what information you need.')
        ->set('message', str_repeat('a', 5001))->call('previewReview')->assertHasErrors(['message' => 'max'])
        ->set('message', 'Which desk?')->call('previewReview')->set('message', 'Which model?')
        ->call('sendReview')->assertHasErrors('review')->call('previewReview')->assertHasNoErrors();
    $quote->update(['job' => [...$quote->job, 'description' => 'A new job']]);
    $page->call('sendReview')->assertHasErrors('submission');
    Notification::assertNothingSent();
    expect($quote->refresh()->stage)->toBe(QuoteStage::Review);
});

test('an administrator can edit and preview a decline message before closing a quote once', function () {
    Notification::fake();
    estimateAdministrator();
    $customer = User::factory()->create();
    $quote = QuoteRequest::factory()->create(['stage' => QuoteStage::Review, 'user_id' => $customer->id]);
    $message = 'We can’t install a power point. Please contact a licensed electrician.';

    $page = Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])
        ->assertSeeText('Unable to assist')->call('unableToAssist')
        ->assertSeeText('Specialist tradesperson required')->set('reason', 'trade')
        ->assertSet('message', 'Thanks for your request. This job needs a specialist tradesperson, so we can’t take it on.')
        ->call('previewReview')->call('editReview')->assertSet('reason', 'trade')
        ->set('message', $message)->call('previewReview')->assertHasNoErrors()
        ->assertSeeTextInOrder(['Message preview', $quote->details['email'], 'Send and close request'])
        ->assertSeeText($message)
        ->assertDontSeeText('Valid until')->assertDontSeeText('Response due');
    $secondTab = Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])
        ->call('unableToAssist')->set('reason', 'area')->call('previewReview')->assertHasNoErrors();
    Notification::assertNothingSent();

    $page->call('sendReview')->assertHasNoErrors()->assertRedirect(route('administration.quotes.show', $quote));
    $secondTab->call('sendReview')->assertHasErrors('submission');
    expect($quote->refresh()->stage)->toBe(QuoteStage::Unable)
        ->and($quote->total())->toBeNull()->and($quote->expires_at)->toBeNull();
    Notification::assertSentOnDemandTimes(QuoteUpdate::class, 1);
    Notification::assertSentOnDemand(QuoteUpdate::class, fn (QuoteUpdate $notification, array $channels, object $recipient): bool => $notification->message === $message && $recipient->routes['mail'] === $quote->details['email']);
    Livewire::test(AdministrationQuotes::class)->assertSet('tab', 'history')
        ->assertSeeText($quote->customerReference())->assertSeeText('Unable to assist');
    Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])
        ->assertDontSeeText('Prepare estimate')->call('unableToAssist')->assertForbidden();
    $this->actingAs($customer)->get(route('quotes.show', $quote->reference))
        ->assertSeeText('Unable to assist')->assertSeeText($message)->assertDontSeeText('Specialist tradesperson required');
});

test('declining requires a valid reason and a preview of the current message', function () {
    Notification::fake();
    estimateAdministrator();
    $quote = QuoteRequest::factory()->create(['stage' => QuoteStage::Review]);

    Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])
        ->call('unableToAssist')->call('previewReview')->assertHasErrors(['reason' => 'required'])
        ->set('reason', 'invalid')->set('message', 'We can’t help.')->call('previewReview')->assertHasErrors(['reason' => 'in'])
        ->set('reason', 'scope')->call('previewReview')->assertHasNoErrors()
        ->set('reason', 'other')->assertSet('message', '')->call('sendReview')->assertHasErrors('review')
        ->set('message', '  ')->call('previewReview')->assertHasErrors(['message' => 'required'])
        ->set('message', 'We can’t source a replacement part.')->call('previewReview')->assertHasNoErrors()
        ->call('cancelReview')->call('requestInformation')->assertSet('message', '')->assertSet('reason', '');
    Notification::assertNothingSent();
    expect($quote->refresh()->stage)->toBe(QuoteStage::Review);
});

test('a previewed reply returns a quote to its tab and privately links the customer to the conversation', function (QuoteStage $stage, string $tab) {
    $this->freezeTime();
    Notification::fake();
    $customer = User::factory()->create();
    $this->actingAs($customer);
    $quote = QuoteRequest::factory()->create(['user_id' => $customer->id, 'stage' => QuoteStage::Review]);
    $lifecycle = app(QuoteLifecycle::class);
    $lifecycle->provide($quote, 90, 15, labour: 75);
    if ($stage === QuoteStage::Accepted) {
        $lifecycle->customer($quote->reference, 1, 'accept', []);
    }
    $question = 'Does this include travel?';
    $reply = 'Yes, the $90 includes travel.';
    $lifecycle->customer($quote->reference, 1, 'ask', ['message' => $question]);
    $quote->refresh();
    $deadline = $quote->expires_at;
    $reminder = $quote->remind_at;
    $this->travel(2)->hours();
    Notification::fake();
    estimateAdministrator();

    $page = Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])
        ->assertSeeTextInOrder(['Messages', $question, 'Reply to customer'])
        ->call('replyToCustomer')->set('message', 'Yes.')->call('previewReview')
        ->call('editReview')->assertSet('message', 'Yes.')
        ->set('message', $reply)->call('previewReview')->assertHasNoErrors()
        ->assertSeeTextInOrder(['Reply preview', $quote->details['email'], $reply, 'Send reply', 'Edit reply'])
        ->assertDontSeeText('Send and resolve')
        ->assertDontSeeText('Estimate preview');
    Notification::assertNothingSent();

    $page->call('sendReview')->assertHasNoErrors()->assertRedirect(route('administration.quotes.show', $quote));
    expect($quote->refresh()->stage)->toBe($stage)
        ->and($quote->unanswered_since)->toBeNull()
        ->and($quote->expires_at->equalTo($deadline))->toBeTrue()
        ->and($quote->remind_at->equalTo($reminder))->toBeTrue()
        ->and($quote->total())->toBe(90)->and($quote->version())->toBe(1);
    Livewire::test(AdministrationQuotes::class)->assertSet('tab', $tab)->assertSeeText($quote->customerReference())
        ->set('tab', 'attention')->assertDontSeeText($quote->customerReference());
    Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])->assertDontSeeText('Reply to customer')
        ->assertSeeTextInOrder([$question, $reply])->call('replyToCustomer')->assertForbidden();
    expect(fn () => $lifecycle->reply($quote, $reply))->toThrow(ValidationException::class);
    Notification::assertSentOnDemandTimes(QuoteUpdate::class, 1);
    Notification::assertSentOnDemand(QuoteUpdate::class, function (QuoteUpdate $notification, array $channels, object $recipient) use ($quote, $reply): bool {
        expect($notification->message)->not->toContain($reply)
            ->and($notification->toMail($recipient)->actionUrl)->toBe($quote->accessUrl());

        return $recipient->routes['mail'] === $quote->details['email'];
    });
    auth()->logout();
    $this->get($quote->accessUrl())->assertRedirect(route('quotes.show', $quote->reference));
    $this->get(route('quotes.show', $quote->reference))->assertOk()->assertSeeTextInOrder([$question, $reply]);
})->with([[QuoteStage::Provided, 'waiting'], [QuoteStage::Accepted, 'accepted']]);

test('booking a visit keeps an outstanding question in needs attention until answered', function (BookingStage $stage) {
    Notification::fake();
    $this->actingAs(User::factory()->create());
    $quote = QuoteRequest::factory()->create(['user_id' => auth()->id(), 'stage' => QuoteStage::Review]);
    $lifecycle = app(QuoteLifecycle::class);
    $lifecycle->provide($quote, 90, 15);
    $lifecycle->customer($quote->reference, 1, 'ask', ['message' => 'Do I need to unpack the boxes?']);
    $lifecycle->customer($quote->reference, 1, 'accept', []);
    $booking = BookingRequest::factory()->create([
        'stage' => $stage, 'status' => $stage === BookingStage::Confirmed ? 'paid' : 'pending',
        'payment_due_at' => $stage === BookingStage::Confirmed ? null : now()->addMinutes(30),
        'starts_at' => now()->addDays(3), 'minutes' => 90, 'labour' => 85, 'travel_fee' => 15,
    ]);
    $quote->refresh()->associateBooking($booking);
    $quote->expires_at = now()->subMinute();
    $quote->saveOrFail();
    $original = $booking->refresh()->managementVersion();
    Notification::fake();
    estimateAdministrator();

    Livewire::test(AdministrationQuotes::class)->assertSet('tab', 'attention')
        ->assertSeeText([$quote->customerReference(), $quote->currentStage()->label(), 'Customer question'])
        ->set('tab', 'history')->assertDontSeeText($quote->customerReference());
    Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])
        ->assertSeeTextInOrder(['Do I need to unpack the boxes?', 'Reply to customer'])
        ->call('replyToCustomer')->set('message', 'Please leave the boxes sealed.')
        ->call('previewReview')->call('sendReview')->assertHasNoErrors()->assertRedirect();

    expect($quote->refresh()->unanswered_since)->toBeNull()
        ->and($booking->refresh()->managementVersion())->toBe($original);
    Livewire::test(AdministrationQuotes::class)->set('tab', 'attention')->assertDontSeeText($quote->customerReference())
        ->set('tab', $stage === BookingStage::Confirmed ? 'history' : 'accepted')->assertSeeText($quote->customerReference());
    if ($booking->status === 'pending') {
        $booking->update(['status' => 'paid']);
    }
    Notification::assertSentOnDemand(QuoteUpdate::class, function (QuoteUpdate $notification, array $channels, object $recipient): bool {
        $notification->quote->refresh();

        return $notification->shouldSend($recipient, 'mail');
    });
    auth()->logout();
    $this->get($quote->accessUrl())->assertRedirect(route('quotes.show', $quote->reference));
    $this->get(route('quotes.show', $quote->reference))->assertOk()
        ->assertSeeTextInOrder(['Do I need to unpack the boxes?', 'Please leave the boxes sealed.'])
        ->assertDontSeeText('Ask a question')->assertDontSeeText('Accept quote');
})->with([BookingStage::AwaitingDeposit, BookingStage::PaymentProcessing, BookingStage::Confirmed]);

test('a changed reply or a newer customer question invalidates the preview', function () {
    Notification::fake();
    $admin = estimateAdministrator();
    $customer = User::factory()->create();
    $quote = QuoteRequest::factory()->create([
        'stage' => QuoteStage::Provided, 'user_id' => $customer->id, 'unanswered_since' => now(),
        'minutes' => 60, 'travel_fee' => 0, 'expires_at' => now()->addDay(),
    ]);
    $page = Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])
        ->call('replyToCustomer')->set('message', '   ')->call('previewReview')
        ->assertHasErrors(['message' => 'required'])->assertSeeText('Enter a reply to the customer.')
        ->set('message', 'Yes.')->call('previewReview')->set('message', 'Yes, we can.')
        ->call('sendReview')->assertHasErrors('review')->call('previewReview')->assertHasNoErrors();

    $this->actingAs($customer);
    app(QuoteLifecycle::class)->customer($quote->reference, $quote->version(), 'ask', ['message' => 'Can you also assemble a desk?']);
    $this->actingAs($admin);
    $page->call('sendReview')->assertHasErrors('submission');
    expect($quote->refresh()->unanswered_since)->not->toBeNull();
    Notification::assertSentOnDemandTimes(QuoteUpdate::class, 0);
});

test('confirmed spam hides the request until an administrator restores it without emailing the customer', function () {
    $this->freezeTime();
    Notification::fake();
    $admin = estimateAdministrator();
    $customer = User::factory()->create();
    $quote = QuoteRequest::factory()->create(['stage' => QuoteStage::Review, 'verified_at' => now(), 'user_id' => $customer->id]);
    $link = $quote->accessUrl();
    $details = route('administration.quotes.show', $quote);
    $reference = $quote->customerReference();

    $page = Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])
        ->assertSeeText('Mark as spam')->call('markAsSpam')->assertSeeText('Move this request to Spam?')
        ->assertSeeText('No email will be sent.')->assertDontSeeText('Prepare estimate')
        ->call('cancelReview')->assertSeeText('Prepare estimate');
    expect($quote->refresh()->stage)->toBe(QuoteStage::Review);
    $page->call('markAsSpam')->call('confirmSpamChange')->assertHasNoErrors()->assertRedirect($details);
    expect($quote->refresh()->stage)->toBe(QuoteStage::Spam);
    $this->get($details)->assertSeeText('Request moved to Spam.')->assertDontSeeText('Prepare estimate');
    Livewire::test(AdministrationQuotes::class)->assertDontSeeText($reference)
        ->set('filter', 'spam')->assertSeeText($reference);

    $this->actingAs($customer)->get(route('dashboard'))->assertDontSeeText($reference);
    $this->get($link)->assertRedirect(route('quotes.show', $quote->reference));
    Livewire::test(ManageQuote::class, ['reference' => $quote->reference])
        ->assertDontSeeText($reference)->assertSeeText('Need a new link?')->call('resend');
    Notification::assertNothingSent();

    $this->actingAs($admin);
    $restore = Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])
        ->assertSeeText('Restore request')->call('restoreFromSpam')->assertSeeText('Restore this request?')
        ->call('cancelReview')->assertSeeText('Marked as spam');
    expect($quote->refresh()->stage)->toBe(QuoteStage::Spam);
    $restore->call('restoreFromSpam')->call('confirmSpamChange')->assertHasNoErrors()->assertRedirect($details);
    expect($quote->refresh()->stage)->toBe(QuoteStage::Review);
    $this->get($details)->assertSeeText('Request restored to Needs attention.')->assertSeeText('Prepare estimate');
    Livewire::test(AdministrationQuotes::class)->assertSet('tab', 'attention')->assertSeeText($reference)
        ->set('filter', 'spam')->assertDontSeeText($reference);
    $this->actingAs($customer)->get(route('quotes.show', $quote->reference))
        ->assertSeeText($reference)->assertSeeText($quote->job['description']);
    Notification::assertNothingSent();
});

test('spam actions require confirmation, the correct stage and an unchanged request', function () {
    Notification::fake();
    $admin = estimateAdministrator();
    $quote = QuoteRequest::factory()->create(['stage' => QuoteStage::Review]);
    Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])->call('confirmSpamChange')->assertForbidden();
    Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])->call('restoreFromSpam')->assertForbidden();
    $page = Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])->call('markAsSpam');
    $quote->update(['job' => [...$quote->job, 'description' => 'A different desk']]);
    $page->call('confirmSpamChange')->assertHasErrors('submission');
    expect($quote->refresh()->stage)->toBe(QuoteStage::Review);

    $quote->stage = QuoteStage::Provided;
    $quote->save();
    Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])
        ->assertDontSeeText('Mark as spam')->call('markAsSpam')->assertForbidden();
    $spam = QuoteRequest::factory()->create(['stage' => QuoteStage::Spam]);
    $restore = Livewire::test(AdministrationQuoteDetails::class, ['quote' => $spam])->call('restoreFromSpam');
    $admin->removeRole('administrator');
    $restore->call('confirmSpamChange')->assertForbidden();
    expect($spam->refresh()->stage)->toBe(QuoteStage::Spam);
    Notification::assertNothingSent();
});
