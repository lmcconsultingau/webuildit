<?php

use App\Actions\BookingHolds;
use App\Actions\EnquiryLifecycle;
use App\Actions\MaintainEnquiries;
use App\Actions\VerifyTurnstile;
use App\Livewire\Contact;
use App\Livewire\ManageEnquiry;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\Enquiry;
use App\Models\EnquiryStage;
use App\Models\QuoteRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(now()->subWeek()->startOfMinute());
    Http::preventStrayRequests();
    config(['app.owner.email' => 'owner@example.test', 'services.google.routes_key' => null]);
    $this->mock(VerifyTurnstile::class)->shouldReceive('__invoke')->andReturnNull();
});

function enquiryForm(): Testable
{
    return Livewire::test(Contact::class)
        ->set('details.firstName', 'Alex')->set('details.lastName', 'Taylor')
        ->set('details.email', 'alex@example.test')->set('subject', 'Desk setup')
        ->set('message', 'Can you set up my monitor?');
}

function conversationPage(Enquiry $enquiry): Testable
{
    return Livewire::test(ManageEnquiry::class, ['reference' => $enquiry->reference]);
}

test('a private link requires confirmation and can be renewed independently of the account', function () {
    Notification::fake();
    enquiryForm()->call('submit', 'test')->assertHasNoErrors()->assertSeeText('confirm your enquiry within 24 hours');
    $request = Enquiry::sole();
    expect($request->user_id)->toBeNull()->and(User::count())->toBe(0);
    Notification::assertCount(1);
    $this->get($request->accessUrl().'x')->assertRedirect();
    conversationPage($request)->assertDontSeeText('Desk setup')->call('verifyEmail')->assertForbidden();
    $this->get($request->accessUrl())->assertRedirect(route('enquiries.show', $request->reference));
    conversationPage($request)->assertSeeText('Confirm my enquiry')->call('verifyEmail')->assertRedirect();
    conversationPage($request)->call('verifyEmail');
    Notification::assertCount(3);
    $this->travel(24)->hours();
    conversationPage($request)->assertDontSeeText('Desk setup')->call('resend')->assertSet('sent', true);
    Notification::assertCount(4);
    $this->get($request->refresh()->accessUrl());
    conversationPage($request)->assertSeeText('Desk setup');
    $this->flushSession();
    $user = User::factory()->create(['email' => 'alex@example.test']);
    enquiryForm()->call('submit', 'test');
    event(new Verified($user));
    expect($user->enquiries()->sole()->is($request))->toBeTrue();
    $this->actingAs($user);
    conversationPage($request)->assertSeeText('Desk setup');
    $this->actingAs(User::factory()->create());
    conversationPage($request)->assertDontSeeText('Desk setup')->call('resolve')->assertForbidden();
    conversationPage($request)->set('message', 'Other user')->call('reply')->assertForbidden();
});

test('unverified enquiries and photos disappear at 24 hours even after a resend', function () {
    Notification::fake();
    Storage::fake('local');
    $this->actingAs(User::factory()->create());
    enquiryForm()->set('photos', [UploadedFile::fake()->image('desk.jpg')])->call('submit', 'test')->assertHasNoErrors();
    $request = Enquiry::sole();
    expect($request->stage)->toBe(EnquiryStage::Verification)->and($request->user_id)->toBeNull();
    $photo = $request->conversation[0]['photos'][0];
    $this->travel(23)->hours();
    conversationPage($request)->call('resend');
    app(MaintainEnquiries::class)();
    Storage::disk()->assertExists($photo);
    $this->travel(1)->hour();
    $this->get($request->accessUrl());
    conversationPage($request)->call('verifyEmail')->assertForbidden();
    app(MaintainEnquiries::class)();
    Storage::disk()->assertMissing($photo);
    $this->assertDatabaseCount('enquiries', 0);
    Notification::assertCount(2);
});

test('enquiry submission limits repeated requests to one email address', function () {
    Notification::fake();
    for ($i = 0; $i < 5; $i++) {
        enquiryForm()->call('submit', 'token')->assertHasNoErrors();
    }
    enquiryForm()->set('details.email', 'ALEX@example.test')->call('submit', 'token')->assertHasErrors('submission');
    Notification::assertCount(5);
});

test('business replies stay private and unread until the customer opens the conversation', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $enquiry = Enquiry::factory()->create(['user_id' => $user->id]);
    EnquiryLifecycle::reply($enquiry, 'What size is your <monitor>?');
    $email = Mail::mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage();
    expect($email->getHtmlBody())->toContain('View and reply', $enquiry->customerReference())->not->toContain('What size', $enquiry->subject);
    $this->get(route('dashboard', ['tab' => 'enquiries']))->assertSeeText('New reply')->assertSeeText('Awaiting your reply');
    $this->travel(2)->hours();
    conversationPage($enquiry)->assertSee('What size is your <monitor>?')->assertDontSee('<monitor>', false)
        ->set('message', 'It’s a 27 inch monitor.')->set('productLinks.0', 'javascript:alert(1)')
        ->call('reply')->assertHasErrors('productLinks.0');
    expect($enquiry->fresh()->unread)->toBeFalse()->and($enquiry->fresh()->updated_at->equalTo($enquiry->updated_at))->toBeTrue();
    $this->get(route('dashboard'))->assertDontSeeText('New reply');
    conversationPage($enquiry)->set('message', 'It’s a 27 inch monitor.')->set('productLinks.0', 'https://example.test/screen')
        ->call('reply')->assertHasNoErrors()->assertRedirect();
    $alert = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
    expect($alert->getHtmlBody())->toContain('27 inch monitor', 'https://example.test/screen');
    expect($enquiry->refresh()->stage)->toBe(EnquiryStage::AwaitingUs)
        ->and($enquiry->deadline_at)->toBeNull()->and($enquiry->getRawOriginal('conversation'))->not->toContain('monitor');
    conversationPage($enquiry)->assertSeeText('It’s a 27 inch monitor.')->assertSee('https://example.test/screen');
    $this->travel(10)->days();
    app(MaintainEnquiries::class)();
    expect($enquiry->refresh()->stage)->toBe(EnquiryStage::AwaitingUs);
});

test('an enquiry awaiting the customer gets one reminder then closes after seven days', function () {
    Notification::fake();
    $this->actingAs($user = User::factory()->create());
    $enquiry = Enquiry::factory()->create(['user_id' => $user->id]);
    $old = conversationPage($enquiry);
    EnquiryLifecycle::reply($enquiry, 'Which day suits you?');
    $old->call('resolve')->assertHasErrors('submission');
    $this->travel(3)->days();
    app(MaintainEnquiries::class)();
    app(MaintainEnquiries::class)();
    Notification::assertCount(2);
    $this->travel(4)->days();
    app(MaintainEnquiries::class)();
    expect($enquiry->refresh()->stage)->toBe(EnquiryStage::Resolved);
    $this->travel(29)->days();
    conversationPage($enquiry)->assertSeeText('Reply and reopen')->set('message', 'Friday')->call('reply')->assertRedirect();
    expect($enquiry->refresh()->stage)->toBe(EnquiryStage::AwaitingUs);
    conversationPage($enquiry)->call('resolve')->assertRedirect();
    expect($enquiry->refresh()->stage)->toBe(EnquiryStage::Resolved);
    $this->travel(30)->days();
    conversationPage($enquiry)->assertSeeText('Send a new enquiry')->assertDontSeeText('Reply and reopen')
        ->set('message', 'Saturday')->call('reply')->assertForbidden();
});

test('individual photos expire from upload and spam blocks the original links silently', function () {
    Notification::fake();
    Storage::fake('local');
    $this->actingAs(User::factory()->create(['email' => 'alex@example.test']));
    enquiryForm()->set('photos', [UploadedFile::fake()->image('desk.jpg')])->call('submit', 'test')->assertHasNoErrors();
    $enquiry = Enquiry::sole();
    $this->travel(2)->days();
    conversationPage($enquiry)->set('message', 'Here is the screen.')->set('photos', [UploadedFile::fake()->image('screen.jpg')])
        ->call('reply')->assertHasNoErrors()->assertRedirect();
    $first = $enquiry->refresh()->conversation[0]['photos'][0];
    $second = $enquiry->conversation[1]['photos'][0];
    $this->travel(88)->days();
    app(MaintainEnquiries::class)();
    Storage::disk()->assertMissing($first);
    Storage::disk()->assertExists($second);
    $photo = URL::temporarySignedRoute('job-photos.show', now()->addMinutes(10), ['path' => $second]);
    $this->get($photo)->assertOk();
    EnquiryLifecycle::spam($enquiry);
    $this->get($photo)->assertNotFound();
    $this->get($enquiry->accessUrl());
    conversationPage($enquiry)->assertDontSeeText('Here is the screen.')->call('resend');
    Notification::assertCount(3);
    $this->travel(2)->days();
    app(MaintainEnquiries::class)();
    Storage::disk()->assertMissing($second);
    expect($enquiry->refresh()->conversation[1]['text'])->toBe('Here is the screen.');
});

test('a typed reference grants no access to another customer’s quote', function () {
    $this->actingAs($user = User::factory()->create());
    $quote = QuoteRequest::factory()->create();
    $enquiry = Enquiry::factory()->create(['user_id' => $user->id, 'related_reference' => $quote->customerReference()]);
    conversationPage($enquiry)->assertSeeText($quote->customerReference())->assertDontSee($quote->reference);
    $quote->user_id = $user->id;
    $quote->save();
    conversationPage($enquiry)->assertSee(route('quotes.show', $quote->reference));
    $this->get(route('dashboard'))->assertSee(route('quotes.show', $quote->reference));
});

test('only the specific change enquiry closes when a booking decision is made', function (string $change, bool $approve) {
    Notification::fake();
    $this->actingAs($user = User::factory()->create());
    $booking = BookingRequest::factory()->create([
        'user_id' => $user->id, 'status' => 'paid', 'starts_at' => now()->addDays(4)->setTime(1, 0),
        'minutes' => 90, 'labour' => 85, 'travel_fee' => 0,
    ]);
    $general = Enquiry::factory()->create(['user_id' => $user->id, 'related_reference' => $booking->customerReference()]);
    Livewire::withQueryParams(['booking' => $booking->reference, 'change' => $change])->test(Contact::class)
        ->set('message', 'Please change this visit.')->call('submit', 'test')->assertHasNoErrors();
    $enquiry = Enquiry::latest('id')->first();
    conversationPage($enquiry)->assertSee(route('booking', ['reference' => $booking->reference]))->call('resolve');
    $booking->refresh();
    expect($booking->stage)->toBe($change === 'cancel' ? BookingStage::CancellationRequested : BookingStage::RescheduleRequested);
    conversationPage($enquiry)->set('message', 'One more thing.')->call('reply');
    if (! $approve && $change === 'reschedule') {
        expect(fn () => $booking->declineChange())->toThrow(LogicException::class);
        $booking->confirmCancellation('business', 'No replacement available.');
    } elseif (! $approve) {
        $booking->declineChange();
    } elseif ($change === 'cancel') {
        $booking->confirmCancellation('customer', 'Requested');
    } else {
        expect(app(BookingHolds::class)->confirmReschedule($booking, CarbonImmutable::instance($booking->released_start_at)->addDay()))->toBeTrue();
    }
    expect($enquiry->refresh()->stage)->toBe(EnquiryStage::Resolved)->and($enquiry->pending_change_id)->toBeNull()
        ->and($general->refresh()->stage)->toBe(EnquiryStage::AwaitingUs);
})->with([['cancel', true], ['cancel', false], ['reschedule', true], ['reschedule', false]]);
