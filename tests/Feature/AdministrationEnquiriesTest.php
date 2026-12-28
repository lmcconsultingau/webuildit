<?php

use App\Actions\EnquiryLifecycle;
use App\Livewire\AdministrationEnquiries;
use App\Livewire\AdministrationEnquiryDetails;
use App\Livewire\ManageEnquiry;
use App\Models\BookingRequest;
use App\Models\Enquiry;
use App\Models\EnquiryStage;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Notifications\EnquiryReceived;
use Database\Seeders\AdministrationSeeder;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

function signInToEnquiries(): User
{
    test()->seed(AdministrationSeeder::class);
    $admin = User::factory()->create()->assignRole('administrator');
    test()->actingAs($admin);

    return $admin;
}

test('only verified administrators can open and search enquiries', function () {
    $url = route('administration.enquiries');
    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
    $details = route('administration.enquiries.show', Enquiry::factory()->create(['stage' => EnquiryStage::Spam]));
    $this->get($details)->assertForbidden();
    $admin = signInToEnquiries();
    $unverified = User::factory()->unverified()->create()->assignRole('administrator');
    $this->actingAs($unverified)->get($url)->assertRedirect(route('verification.notice'));
    $this->get($details)->assertRedirect(route('verification.notice'));
    $this->actingAs($admin)->get($url)->assertOk()->assertSeeText('No enquiries need attention.');
    $page = Livewire::test(AdministrationEnquiries::class);
    $admin->removeRole('administrator');
    $page->call('searchEnquiries')->assertForbidden();
});

test('enquiries separate the three stages and exclude active booking changes even during a search', function () {
    signInToEnquiries();
    $change = Enquiry::factory()->create(['pending_change_id' => BookingRequest::factory()->create()->id]);
    $open = Enquiry::factory()->create(['related_reference' => 'WBI-Q-00014']);
    $waiting = Enquiry::factory()->create(['stage' => EnquiryStage::AwaitingCustomer]);
    $resolved = Enquiry::factory()->create(['stage' => EnquiryStage::Resolved]);
    $spam = Enquiry::factory()->create(['stage' => EnquiryStage::Spam]);
    $unverified = Enquiry::factory()->create(['stage' => EnquiryStage::Verification]);
    $this->get(route('administration.enquiries.show', $change))->assertNotFound();

    Livewire::test(AdministrationEnquiries::class)->assertSet('tab', 'attention')
        ->assertSeeText($open->customerReference())->assertSeeText('WBI-Q-00014')->assertSeeText($open->message)
        ->assertDontSeeText($change->customerReference())->assertDontSeeText($waiting->customerReference())
        ->set('tab', 'waiting')->assertSeeText($waiting->customerReference())->assertDontSeeText($resolved->customerReference())
        ->set('tab', 'resolved')->assertSeeText($resolved->customerReference())->assertDontSeeText($open->customerReference())
        ->set('search', 'service area')->call('searchEnquiries')->assertSeeText('3 enquiries')
        ->assertDontSeeText($change->customerReference())->assertDontSeeText($spam->customerReference())
        ->assertDontSeeText($unverified->customerReference())
        ->set('filter', 'spam')->assertSeeText($spam->customerReference())->assertDontSeeText($open->customerReference())
        ->set('filter', 'verification')->assertSeeText($unverified->customerReference())->assertDontSeeText($spam->customerReference());
});

test('enquiry details show the conversation and matching administration link without marking anything read', function () {
    signInToEnquiries();
    Notification::fake();
    $quote = QuoteRequest::factory()->create();
    $booking = BookingRequest::factory()->create();
    $enquiry = Enquiry::factory()->create(['related_reference' => $quote->customerReference(), 'unread' => true]);
    $enquiry->appendMessage('business', 'We cover that suburb.');
    $enquiry->appendMessage('customer', '<b>Thanks!</b>', ['https://example.test/desk', 'javascript:alert(1)']);
    $enquiry->save();
    $url = route('administration.enquiries.show', $enquiry);
    $this->get(route('administration.enquiries'))->assertSee($url)->assertSeeText('View enquiry');
    $this->get($url)->assertOk()->assertSeeTextInOrder([$enquiry->subject, $enquiry->message, 'We cover that suburb.'])
        ->assertSeeText($enquiry->customerName())->assertSeeText($enquiry->details['email'])
        ->assertSee('<b>Thanks!</b>')->assertDontSee('<b>Thanks!</b>', false)
        ->assertSee('https://example.test/desk')->assertDontSee('javascript:alert')
        ->assertSee(route('administration.quotes.show', $quote));
    expect($enquiry->refresh()->unread)->toBeTrue();
    $enquiry->update(['related_reference' => $booking->customerReference()]);
    $this->get($url)->assertSee(route('administration.bookings.show', $booking));
    $enquiry->update(['related_reference' => 'WBI-Q-99999']);
    $this->get($url)->assertSeeText('No matching booking or quote found.');
    Notification::assertNothingSent();
});

test('an administrator can preview a reply and send the customer a private link', function (bool $resolve) {
    $this->freezeTime();
    Notification::fake();
    signInToEnquiries();
    $enquiry = Enquiry::factory()->create(['stage' => EnquiryStage::AwaitingUs]);
    $reply = 'Yes, we can assemble the desk.';
    $page = Livewire::test(AdministrationEnquiryDetails::class, ['enquiry' => $enquiry])
        ->assertSeeText('Reply to customer')->call('replyToCustomer')
        ->set('message', 'Draft')->call('previewReview')->call('editReview')->assertSet('message', 'Draft')
        ->set('message', $reply)->call('previewReview')->assertHasNoErrors()
        ->assertSeeTextInOrder(['Reply preview', $enquiry->details['email'], $reply, 'Send reply', 'Send and resolve', 'Edit reply']);
    Notification::assertNothingSent();
    $url = route('administration.enquiries.show', $enquiry);
    $page->call('sendReview', $resolve)->assertHasNoErrors()->assertRedirect($url);
    session()->save();

    $response = $this->get($url)->assertOk();
    $confirmation = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR)
        ->querySelector('[role="status"][tabindex="-1"][autofocus]');
    expect($confirmation?->textContent)->toContain('Reply saved');
    $this->get($url)->assertOk()->assertDontSee('Reply saved');

    expect($enquiry->refresh()->stage)->toBe($resolve ? EnquiryStage::Resolved : EnquiryStage::AwaitingCustomer)
        ->and($enquiry->unread)->toBeTrue()
        ->and($enquiry->conversation[1]['text'])->toBe($reply)
        ->and($enquiry->remind_at?->timestamp)->toBe($resolve ? null : now()->addDays(3)->timestamp)
        ->and($enquiry->deadline_at?->timestamp)->toBe($resolve ? null : now()->addDays(7)->timestamp)
        ->and($enquiry->resolved_at?->timestamp)->toBe($resolve ? now()->timestamp : null);
    Livewire::test(AdministrationEnquiries::class)->assertSet('tab', $resolve ? 'resolved' : 'waiting')
        ->assertSeeText($enquiry->customerReference());
    Notification::assertSentOnDemandTimes(EnquiryReceived::class, 1);
    Notification::assertSentOnDemand(EnquiryReceived::class, function (EnquiryReceived $notification, array $channels, object $recipient) use ($enquiry, $reply): bool {
        expect($notification->toMail($recipient)->actionUrl)->toBe($enquiry->accessUrl())
            ->and($notification->notice)->not->toContain($reply);

        return $recipient->routes['mail'] === $enquiry->details['email'];
    });
    auth()->logout();
    $this->get($enquiry->accessUrl())->assertRedirect(route('enquiries.show', $enquiry->reference));
    $this->get(route('enquiries.show', $enquiry->reference))->assertOk()->assertSeeText($reply);
})->with(['send reply' => false, 'send and resolve' => true]);

test('only the current validated preview can be sent and cancelling clears the reply', function () {
    Notification::fake();
    signInToEnquiries();
    $enquiry = Enquiry::factory()->create(['stage' => EnquiryStage::AwaitingCustomer]);
    $form = Livewire::test(AdministrationEnquiryDetails::class, ['enquiry' => $enquiry])
        ->call('replyToCustomer')->set('message', '   ')->call('previewReview')->assertHasErrors(['message' => 'required']);

    $page = HTMLDocument::createFromString($form->html(), LIBXML_NOERROR);
    $reply = $page->querySelector('textarea[name="message"]');
    expect(trim($page->getElementById($reply->getAttribute('aria-describedby'))->textContent))->toBe('Enter a reply to the customer.');

    $form->set('message', str_repeat('a', 5001))->call('previewReview')->assertHasErrors(['message' => 'max'])
        ->set('message', 'Draft')->call('previewReview')->assertSet('preview', 'Draft')
        ->set('message', 'Changed')->call('sendReview', true)->assertHasErrors('review')
        ->call('cancelReview')->assertSet('message', '')->assertSet('preview', null)
        ->assertSet('reviewVersion', null)->assertSeeText('Reply to customer');
    expect($enquiry->refresh()->stage)->toBe(EnquiryStage::AwaitingCustomer);
    Notification::assertNothingSent();
});

test('a newer message stops a stale reply from resolving an enquiry', function () {
    Notification::fake();
    signInToEnquiries();
    $enquiry = Enquiry::factory()->create(['stage' => EnquiryStage::AwaitingUs]);
    $page = Livewire::test(AdministrationEnquiryDetails::class, ['enquiry' => $enquiry])
        ->call('replyToCustomer')->set('message', 'Yes.')->call('previewReview')->assertHasNoErrors();
    $enquiry->appendMessage('customer', 'What about a chair?');
    $enquiry->save();
    $page->call('sendReview', true)->assertHasErrors('submission')->assertSeeText('This enquiry has changed.');
    expect($enquiry->refresh()->stage)->toBe(EnquiryStage::AwaitingUs)
        ->and($enquiry->conversation)->toHaveCount(2);
    Notification::assertNothingSent();
});

test('resolving without a reply requires confirmation and sends one private link', function (EnquiryStage $stage) {
    $this->freezeTime();
    Notification::fake();
    signInToEnquiries();
    $enquiry = Enquiry::factory()->create([
        'stage' => $stage,
        'remind_at' => $stage === EnquiryStage::AwaitingCustomer ? now()->addDays(3) : null,
        'deadline_at' => $stage === EnquiryStage::AwaitingCustomer ? now()->addDays(7) : null,
    ]);
    $page = Livewire::test(AdministrationEnquiryDetails::class, ['enquiry' => $enquiry])
        ->assertSeeTextInOrder(['Reply to customer', 'Mark as resolved'])
        ->call('markAsResolved')->assertDontSeeText('Reply to customer')
        ->assertSeeTextInOrder(['Mark this enquiry as resolved?', $enquiry->details['email'], 'within 30 days', 'Resolve and notify customer', 'Cancel'])
        ->call('cancelReview')->assertSet('reviewVersion', null)->assertDontSeeText('Resolve and notify customer');
    expect($enquiry->refresh()->stage)->toBe($stage);
    Notification::assertNothingSent();

    $page->call('markAsResolved')->call('confirmResolution')->assertHasNoErrors()
        ->assertRedirect(route('administration.enquiries.show', $enquiry));
    expect($enquiry->refresh()->stage)->toBe(EnquiryStage::Resolved)
        ->and($enquiry->resolved_at->timestamp)->toBe(now()->timestamp)
        ->and($enquiry->remind_at)->toBeNull()->and($enquiry->deadline_at)->toBeNull()
        ->and($enquiry->unread)->toBeFalse()
        ->and(array_column($enquiry->conversation, 'from'))->toBe(['customer', 'system']);
    $this->get(route('administration.enquiries.show', $enquiry))->assertOk()
        ->assertSeeText('Enquiry resolved. Email queued for '.$enquiry->details['email'])
        ->assertSeeText('We marked this enquiry as resolved.')->assertDontSeeText('Mark as resolved');
    Notification::assertSentOnDemandTimes(EnquiryReceived::class, 1);
    Notification::assertSentOnDemand(EnquiryReceived::class, function (EnquiryReceived $notification, array $channels, object $recipient) use ($enquiry): bool {
        expect($notification->notice)->toContain('resolved', 'within 30 days')
            ->and($notification->toMail($recipient)->actionUrl)->toBe($enquiry->accessUrl());

        return $recipient->routes['mail'] === $enquiry->details['email'];
    });
})->with([EnquiryStage::AwaitingUs, EnquiryStage::AwaitingCustomer]);

test('a customer follow up prevents an outdated confirmation from closing the enquiry', function () {
    Notification::fake();
    signInToEnquiries();
    $enquiry = Enquiry::factory()->create(['stage' => EnquiryStage::AwaitingUs]);
    $page = Livewire::test(AdministrationEnquiryDetails::class, ['enquiry' => $enquiry])->call('markAsResolved');
    $enquiry->appendMessage('customer', 'Can you also assemble my chair?');
    $enquiry->save();
    $page->call('confirmResolution')->assertHasErrors('submission')->assertSeeText('This enquiry has changed.');
    expect($enquiry->refresh()->stage)->toBe(EnquiryStage::AwaitingUs);
    Notification::assertNothingSent();
});

test('an administrator cannot skip confirmation or confirm after losing access', function () {
    Notification::fake();
    $admin = signInToEnquiries();
    $enquiry = Enquiry::factory()->create(['stage' => EnquiryStage::AwaitingUs]);
    Livewire::test(AdministrationEnquiryDetails::class, ['enquiry' => $enquiry])
        ->call('replyToCustomer')->assertDontSeeText('Mark as resolved')->call('confirmResolution')->assertForbidden();
    $page = Livewire::test(AdministrationEnquiryDetails::class, ['enquiry' => $enquiry])->call('markAsResolved');
    $admin->removeRole('administrator');
    $page->call('confirmResolution')->assertForbidden();
    expect($enquiry->refresh()->stage)->toBe(EnquiryStage::AwaitingUs);
    Notification::assertNothingSent();
});

test('administrators cannot reply to or resolve inactive enquiries', function (EnquiryStage $stage) {
    signInToEnquiries();
    $enquiry = Enquiry::factory()->create(['stage' => $stage]);
    Livewire::test(AdministrationEnquiryDetails::class, ['enquiry' => $enquiry])
        ->assertDontSeeText('Reply to customer')->call('replyToCustomer')->assertForbidden();
    Livewire::test(AdministrationEnquiryDetails::class, ['enquiry' => $enquiry])
        ->assertDontSeeText('Mark as resolved')->call('markAsResolved')->assertForbidden();
})->with([EnquiryStage::Resolved, EnquiryStage::Spam, EnquiryStage::Verification]);

test('spam blocks customer access and stops reminders until the enquiry is reviewed again', function () {
    $this->freezeTime();
    Notification::fake();
    $admin = signInToEnquiries();
    $customer = User::factory()->create();
    $enquiry = Enquiry::factory()->create([
        'user_id' => $customer->id, 'stage' => EnquiryStage::AwaitingCustomer, 'verified_at' => now(),
        'remind_at' => now()->addDays(3), 'deadline_at' => now()->addDays(7),
    ]);
    $enquiry->appendMessage('business', 'Which suburb are you in?');
    $enquiry->save();
    $link = $enquiry->accessUrl();
    $details = route('administration.enquiries.show', $enquiry);
    $reference = $enquiry->customerReference();
    $page = Livewire::test(AdministrationEnquiryDetails::class, ['enquiry' => $enquiry])
        ->assertSeeText('Mark as spam')->call('markAsSpam')->assertSeeText('Move this enquiry to Spam?')
        ->assertSeeText('No email will be sent.')->assertDontSeeText('Reply to customer')
        ->call('cancelReview')->assertSeeText('Reply to customer');
    expect($enquiry->refresh()->stage)->toBe(EnquiryStage::AwaitingCustomer)
        ->and($enquiry->remind_at)->not->toBeNull();
    $page->call('markAsSpam')->call('confirmSpamChange')->assertHasNoErrors()->assertRedirect($details);
    expect($enquiry->refresh()->stage)->toBe(EnquiryStage::Spam)
        ->and($enquiry->remind_at)->toBeNull()->and($enquiry->deadline_at)->toBeNull();
    $this->get($details)->assertSeeText('Enquiry moved to Spam.')->assertDontSeeText('Mark as resolved');
    Livewire::test(AdministrationEnquiries::class)->set('tab', 'waiting')->assertDontSeeText($reference)
        ->set('filter', 'spam')->assertSeeText($reference);
    $this->actingAs($customer)->get(route('dashboard'))->assertDontSeeText($reference);
    $this->get($link)->assertRedirect(route('enquiries.show', $enquiry->reference));
    Livewire::test(ManageEnquiry::class, ['reference' => $enquiry->reference])
        ->assertDontSeeText('Which suburb are you in?')->call('resend');

    $this->actingAs($admin);
    $restore = Livewire::test(AdministrationEnquiryDetails::class, ['enquiry' => $enquiry])
        ->assertSeeText('Restore enquiry')->call('restoreFromSpam')->assertSeeText('Restore this enquiry?')
        ->assertSeeText('No email will be sent.')->call('cancelReview');
    expect($enquiry->refresh()->stage)->toBe(EnquiryStage::Spam);
    $restore->call('restoreFromSpam')->call('confirmSpamChange')->assertHasNoErrors()->assertRedirect($details);
    $this->get($details)->assertSeeText('Enquiry restored to Needs attention.')->assertSeeText('Reply to customer');
    Livewire::test(AdministrationEnquiries::class)->assertSeeText($reference)
        ->set('filter', 'spam')->assertDontSeeText($reference);
    $this->actingAs($customer)->get(route('enquiries.show', $enquiry->reference))->assertSeeText('Which suburb are you in?');
    expect($enquiry->refresh()->stage)->toBe(EnquiryStage::AwaitingUs)
        ->and($enquiry->remind_at)->toBeNull()->and($enquiry->deadline_at)->toBeNull();
    Notification::assertNothingSent();
});

test('restoring a resolved enquiry preserves the original reopening deadline', function () {
    $this->freezeTime();
    Notification::fake();
    signInToEnquiries();
    $enquiry = Enquiry::factory()->create(['stage' => EnquiryStage::Resolved, 'resolved_at' => now()->subDays(29)]);
    Livewire::test(AdministrationEnquiryDetails::class, ['enquiry' => $enquiry])
        ->call('markAsSpam')->call('confirmSpamChange')->assertHasNoErrors();
    Livewire::test(AdministrationEnquiryDetails::class, ['enquiry' => $enquiry->refresh()])
        ->call('restoreFromSpam')->assertSeeText('original reopening deadline')->call('confirmSpamChange')->assertHasNoErrors();
    expect($enquiry->refresh()->stage)->toBe(EnquiryStage::Resolved)->and($enquiry->canReply())->toBeTrue();
    $this->travel(1)->day();
    expect($enquiry->canReply())->toBeFalse();
    Notification::assertNothingSent();
});

test('spam actions require confirmation, current details and administrator access', function () {
    Notification::fake();
    $admin = signInToEnquiries();
    $enquiry = Enquiry::factory()->create(['stage' => EnquiryStage::AwaitingUs]);
    Livewire::test(AdministrationEnquiryDetails::class, ['enquiry' => $enquiry])->call('confirmSpamChange')->assertForbidden();
    Livewire::test(AdministrationEnquiryDetails::class, ['enquiry' => $enquiry])->call('restoreFromSpam')->assertForbidden();
    $page = Livewire::test(AdministrationEnquiryDetails::class, ['enquiry' => $enquiry])->call('markAsSpam');
    $enquiry->appendMessage('customer', 'Another question.');
    $enquiry->save();
    $page->call('confirmSpamChange')->assertHasErrors('submission');
    expect($enquiry->refresh()->stage)->toBe(EnquiryStage::AwaitingUs);
    $unverified = Enquiry::factory()->create(['stage' => EnquiryStage::Verification]);
    Livewire::test(AdministrationEnquiryDetails::class, ['enquiry' => $unverified])
        ->assertDontSeeText('Mark as spam')->call('markAsSpam')->assertForbidden();
    $spam = Enquiry::factory()->create(['stage' => EnquiryStage::Spam]);
    $restore = Livewire::test(AdministrationEnquiryDetails::class, ['enquiry' => $spam])->call('restoreFromSpam');
    $admin->removeRole('administrator');
    $restore->call('confirmSpamChange')->assertForbidden();
    expect($spam->refresh()->stage)->toBe(EnquiryStage::Spam);
    Notification::assertNothingSent();
});

test('administrator photo previews require a valid signature, a current attachment and authorised access', function () {
    $this->freezeTime();
    $admin = signInToEnquiries();
    $disk = Storage::fake();
    $enquiry = Enquiry::factory()->make(['stage' => EnquiryStage::AwaitingUs]);
    $directory = 'enquiries/'.$enquiry->reference;
    $first = $directory.'/first.jpg';
    $second = $directory.'/second.jpg';
    $other = $directory.'/unattached.jpg';
    foreach ([$first, $second, $other] as $path) {
        $disk->put($path, 'sample');
    }
    $enquiry->appendMessage('customer', $enquiry->message, [], [$first, 'enquiries/other/other.jpg']);
    $enquiry->save();
    $enquiry->appendMessage('customer', 'Another photo', [], [$second]);
    $enquiry->save();
    $page = $this->get(route('administration.enquiries.show', $enquiry))->assertOk()->assertDontSee('other.jpg');
    $photos = HTMLDocument::createFromString($page->getContent())->querySelectorAll('img[alt="View job photo 1"]');
    expect($photos->length)->toBe(2);
    $url = $photos->item(0)->getAttribute('src');
    $this->get($url)->assertOk();
    $this->get($photos->item(1)->getAttribute('src'))->assertOk();
    $this->get(route('job-photos.show', ['path' => $first]))->assertForbidden();
    $this->get(URL::temporarySignedRoute('job-photos.show', now()->addMinutes(10), ['path' => $other]))->assertNotFound();
    $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
    $this->actingAs($admin);
    $this->travel(11)->minutes();
    $this->get($url)->assertForbidden();
});

test('search on submission finds customer details, references and older replies while showing only a short preview', function () {
    $this->freezeTime();
    signInToEnquiries();
    $enquiry = Enquiry::factory()->create([
        'stage' => EnquiryStage::Resolved,
        'details' => ['firstName' => 'Eva', 'lastName' => 'Jones', 'email' => 'eva@example.test', 'mobile' => '+61491570006'],
        'related_reference' => 'WBI-00043', 'subject' => 'Indoor assembly', 'message' => 'Can you assemble a bunk bed?',
    ]);
    $enquiry->appendMessage('business', 'Yes, we can assemble that model.');
    $enquiry->appendMessage('customer', '<b>Thanks</b> '.str_repeat('More text ', 20).'End of the long message');
    $enquiry->appendMessage('system', 'We marked this enquiry as resolved.');
    $enquiry->save();
    $other = Enquiry::factory()->create(['related_reference' => 'WBI-Q-00058']);

    $page = Livewire::test(AdministrationEnquiries::class)->set('search', 'bunk bed')
        ->assertSeeText($other->customerReference())->assertDontSeeText($enquiry->customerReference());
    foreach (['bunk bed', 'ASSEMBLE THAT', 'eva jones', 'eva@example.test', '0491 570 006', '+61 491 570 006',
        'WBI 00043', 'Indoor assembly', $enquiry->customerReference()] as $term) {
        $page->set('search', $term)->call('searchEnquiries')->assertSeeText($enquiry->customerReference())
            ->assertDontSeeText($other->customerReference());
    }
    $page->assertSeeText('Eva Jones')->assertSeeText('Indoor assembly')
        ->assertSee('<b>Thanks</b>')->assertDontSee('<b>Thanks</b>', false)
        ->assertDontSeeText('End of the long message')->assertDontSeeText('We marked this enquiry as resolved.')
        ->assertDontSeeText('eva@example.test')->assertDontSeeText('+61491570006')
        ->set('search', 'wbiq58')->call('searchEnquiries')->assertSeeText($other->customerReference())
        ->set('search', 'no match here')->call('searchEnquiries')->assertSeeText('No enquiries match your search.')
        ->call('clearSearch')->assertSet('search', '')->assertSeeText($other->customerReference());
});

test('follow ups keep their place in line and switching sides starts a new wait', function () {
    $this->freezeTime();
    Notification::fake();
    signInToEnquiries();
    $first = Enquiry::factory()->create(['stage' => EnquiryStage::AwaitingUs]);
    $this->travel(1)->hour();
    $second = Enquiry::factory()->create(['stage' => EnquiryStage::AwaitingUs]);
    $this->travel(1)->hour();
    $first->appendMessage('customer', 'I can send photos too.');
    $first->save();
    Livewire::test(AdministrationEnquiries::class)->assertSeeTextInOrder([$first->customerReference(), $second->customerReference()])
        ->set('sort', 'activity')->assertSeeTextInOrder([$first->customerReference(), $second->customerReference()]);
    EnquiryLifecycle::reply($second, 'Could you send some more details?');
    $this->travel(1)->hour();
    EnquiryLifecycle::reply($first, 'Please send the photos.');
    $this->travel(1)->hour();
    EnquiryLifecycle::reply($second, 'A photo also helps.');

    $page = Livewire::test(AdministrationEnquiries::class)->assertSet('tab', 'waiting')
        ->assertSeeTextInOrder([$second->customerReference(), $first->customerReference()])
        ->assertSeeText('A photo also helps.')->assertDontSeeText('Could you send some more details?');
    EnquiryLifecycle::resolve($second);
    $this->travel(1)->hour();
    EnquiryLifecycle::resolve($first);
    $page->set('tab', 'resolved')->assertSeeTextInOrder([$first->customerReference(), $second->customerReference()]);
});

test('enquiries paginate ten at a time and reset the page when sorting and searching', function () {
    $this->freezeTime();
    signInToEnquiries();
    $oldest = Enquiry::factory()->create(['details' => ['firstName' => 'Zoe', 'lastName' => 'Lee', 'email' => 'lee@example.test']]);
    $this->travel(1)->hour();
    Enquiry::factory()->count(9)->create(['details' => ['firstName' => 'Max', 'lastName' => 'Smith', 'email' => 'smith@example.test']]);
    $this->travel(1)->hour();
    $latest = Enquiry::factory()->create(['details' => ['firstName' => 'Alice', 'lastName' => 'Park', 'email' => 'park@example.test']]);

    Livewire::test(AdministrationEnquiries::class)->assertSeeText('11 enquiries')
        ->assertSeeText($oldest->customerReference())->assertDontSeeText($latest->customerReference())
        ->call('nextPage')->assertSeeText($latest->customerReference())->assertDontSeeText($oldest->customerReference())
        ->set('sort', 'name')->assertSeeTextInOrder(['Alice Park', 'Max Smith'])->assertDontSeeText('Zoe Lee')
        ->set('sort', 'oldest')->assertSeeText('Zoe Lee')->assertDontSeeText('Alice Park')
        ->set('sort', 'newest')->assertSeeText('Alice Park')->assertDontSeeText('Zoe Lee')
        ->call('nextPage')->set('search', 'service area')->call('searchEnquiries')
        ->assertSeeText('Alice Park')->assertDontSeeText('Zoe Lee');
});
