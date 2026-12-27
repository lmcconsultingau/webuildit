<?php

use App\Livewire\Contact;
use App\Livewire\ManageEnquiry;
use App\Models\BookingRequest;
use App\Models\Enquiry;
use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\get;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    config([
        'app.owner.email' => 'owner@example.com',
        'services.turnstile.site_key' => 'site-key',
        'services.turnstile.secret_key' => 'test-secret',
    ]);
});

function guestEnquiry(): Testable
{
    return Livewire::test(Contact::class)
        ->set('details.firstName', 'Alex')
        ->set('details.lastName', 'Taylor')
        ->set('details.email', 'alex@example.com')
        ->set('subject', 'Assembly question')
        ->set('message', 'Do you assemble garden furniture?');
}

function fakeEnquiryVerification(string $action = 'contact'): void
{
    Http::fake(['challenges.cloudflare.com/*' => Http::response([
        'success' => true,
        'action' => $action,
        'hostname' => parse_url(config('app.url'), PHP_URL_HOST),
    ])]);
}

test('general enquiries have a separate page with direct links to bookings and quotes', function () {
    get(route('home'))->assertSee(route('contact'));
    get(route('contact'))->assertOk()->assertSeeLivewire(Contact::class)
        ->assertSeeTextInOrder(['First name', 'Last name', 'Email address', 'Mobile number (optional)', 'Booking or quote reference (optional)', 'Subject', 'Message', 'Send enquiry', 'Other ways we can help'])
        ->assertSee(route('booking'))->assertSee(route('quote'))
        ->assertSee('data-action="contact"', false)->assertDontSee('test-secret');
});

test('an enquiry validates all fields before contacting Cloudflare', function () {
    Livewire::test(Contact::class)->call('submit')
        ->assertHasErrors(['details.firstName', 'details.lastName', 'details.email', 'subject', 'message'])
        ->assertHasNoErrors(['details.mobile', 'relatedReference'])
        ->set('details.email', 'invalid')->set('details.mobile', '123')
        ->set('relatedReference', str_repeat('a', 101))->set('subject', str_repeat('b', 151))
        ->set('message', str_repeat('c', 5001))->call('submit')
        ->assertHasErrors(['details.email', 'details.mobile', 'relatedReference', 'subject', 'message']);

    guestEnquiry()->set('message', '')->call('submit')
        ->assertHasErrors(['message'])->assertSeeText('Please check the highlighted fields above.');
    Http::assertNothingSent();
});

test('a missing token or a token for another form cannot send an enquiry', function () {
    fakeEnquiryVerification('quote');
    guestEnquiry()->call('submit')->assertHasErrors('verification')
        ->call('submit', 'quote-token')->assertHasErrors('verification')
        ->assertSet('subject', 'Assembly question');

    Http::assertSentCount(1);
    expect(Enquiry::count())->toBe(0)
        ->and(Mail::mailer('array')->getSymfonyTransport()->messages())->toBeEmpty();
});

test('a guest can send an enquiry without a mobile or reference and receives a private acknowledgement', function () {
    fakeEnquiryVerification();
    $form = guestEnquiry();
    $draft = $form->get('reference');
    $secondTab = Livewire::withQueryParams(['draft' => $draft])->test(Contact::class);
    $form->call('submit', 'contact-token')->assertHasNoErrors()->assertSeeText('We’ve received your enquiry.');
    $enquiry = Enquiry::sole();
    $reference = $enquiry->customerReference();
    expect($reference)->toMatch('/^WBI-E-\d{5}$/')
        ->and($enquiry->related_reference)->toBeNull()
        ->and($enquiry->details['mobile'])->toBe('')
        ->and($enquiry->getRawOriginal('details'))->not->toContain('alex@example.com')
        ->and($enquiry->getRawOriginal('message'))->not->toContain('garden furniture');

    $secondTab->call('submit', 'duplicate')->assertSeeText($reference);
    $form->call('submit', 'duplicate')->assertSeeText($reference);
    get(route('contact', ['reference' => $draft]))->assertSeeText($reference);
    expect(Enquiry::count())->toBe(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
        && $request['secret'] === 'test-secret' && $request['response'] === 'contact-token');
    Http::assertSentCount(1);

    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($messages)->toHaveCount(1);
    $verification = $messages->first()->getOriginalMessage();
    expect($verification->getTo()[0]->getAddress())->toBe('alex@example.com')
        ->and($verification->getHtmlBody())->toContain('Review and confirm', $reference)->not->toContain('garden furniture');
    get($enquiry->accessUrl())->assertRedirect(route('enquiries.show', $draft));
    Livewire::test(ManageEnquiry::class, ['reference' => $draft])->call('verifyEmail')->assertRedirect();
    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($messages)->toHaveCount(3);
    $owner = $messages->get(1)->getOriginalMessage();
    $customer = $messages->last()->getOriginalMessage();
    expect($owner->getTo()[0]->getAddress())->toBe('owner@example.com')
        ->and($owner->getHtmlBody())->toContain('Alex Taylor', 'Assembly question', 'garden furniture')
        ->and($customer->getTo()[0]->getAddress())->toBe('alex@example.com')
        ->and($customer->getHtmlBody())->toContain($reference, 'within one business day', 'View and reply')
        ->not->toContain('reply to this email', 'garden furniture');
});

test('an enquiry confirmation cannot be opened by someone with only the link', function () {
    $enquiry = Enquiry::factory()->create();
    get(route('contact', ['reference' => $enquiry->reference]))
        ->assertSeeText('Send enquiry')->assertDontSeeText($enquiry->customerReference())->assertDontSee($enquiry->message);
});

test('only the owner email reports whether a supplied reference matches', function (string $kind, string $label) {
    fakeEnquiryVerification();
    $this->actingAs(User::factory()->create(['email' => 'alex@example.com']));
    $related = match ($kind) {
        'quote' => strtolower(QuoteRequest::factory()->create()->customerReference()),
        'booking' => BookingRequest::factory()->create()->customerReference(),
        'missing' => 'WBI-99999',
        'typo' => 'WBI-Q-OO012',
    };
    guestEnquiry()->set('relatedReference', ' '.$related.' ')->set('details.mobile', '0491 570 006')
        ->call('submit', 'contact-token')->assertHasNoErrors()->assertDontSeeText($label);

    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect(Enquiry::sole()->related_reference)->toBe($related)
        ->and($messages->first()->getOriginalMessage()->getHtmlBody())->toContain($label, $related, '+61491570006')
        ->and($messages->last()->getOriginalMessage()->getHtmlBody())->not->toContain($label, $related);
})->with([
    ['quote', 'Quote reference'],
    ['booking', 'Booking reference'],
    ['missing', 'Unmatched reference'],
    ['typo', 'Unmatched reference'],
]);

test('an enquiry survives login and uses the signed in customer details', function () {
    fakeEnquiryVerification();
    $user = User::factory()->create(['name' => 'Chris Brown']);
    guestEnquiry()->set('details.mobile', '0491 570 006')->set('relatedReference', 'WBI-00009')
        ->call('loginForEnquiry')->assertRedirect(route('login'));
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('contact'));

    Livewire::test(Contact::class)->assertSet('details.firstName', 'Chris')->assertSet('details.lastName', 'Brown')
        ->assertSet('details.email', $user->email)->assertSet('details.mobile', '0491 570 006')
        ->assertSet('relatedReference', 'WBI-00009')->assertSet('subject', 'Assembly question')
        ->assertSet('message', 'Do you assemble garden furniture?')->call('submit', 'token')->assertHasNoErrors();
    expect(Enquiry::sole()->user_id)->toBe($user->id);
});

test('a queue failure preserves the draft for retry without sending a partial notification', function () {
    fakeEnquiryVerification();
    $this->actingAs(User::factory()->create(['email' => 'alex@example.com']));
    config(['queue.default' => 'database']);
    Exceptions::fake();
    $calls = 0;
    Event::listen(JobQueueing::class, function () use (&$calls): void {
        if (++$calls === 2) {
            throw new RuntimeException('Internal queue failure');
        }
    });

    $form = guestEnquiry()->call('submit', 'token')->assertHasErrors('submission')
        ->assertDontSee('Internal queue failure')->assertSet('submitted', null);
    $this->assertDatabaseCount('enquiries', 0)->assertDatabaseCount('jobs', 0);

    Livewire::withQueryParams(['draft' => $form->get('reference')])->test(Contact::class)
        ->assertSet('details.email', 'alex@example.com')->assertSet('subject', 'Assembly question')
        ->assertSet('message', 'Do you assemble garden furniture?')
        ->call('submit', 'new-token')->assertHasNoErrors();
    $this->assertDatabaseCount('enquiries', 1)->assertDatabaseCount('jobs', 2);
});
