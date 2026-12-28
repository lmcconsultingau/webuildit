<?php

use App\Livewire\ManageQuote;
use App\Livewire\Quote;
use App\Models\BookingRequest;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Notifications\QuoteReceived;
use Aws\PinpointSMSVoiceV2\PinpointSMSVoiceV2Client;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\get;
use function Pest\Laravel\mock;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    config([
        'app.owner.email' => 'owner@example.com',
        'services.google.places_key' => null,
        'services.google.routes_key' => 'route-key',
        'services.google.booking_base' => 'Private origin',
        'services.turnstile.site_key' => 'site-key',
        'services.turnstile.secret_key' => 'test-secret',
    ]);
});

function guestQuote(): Testable
{
    return Livewire::test(Quote::class)
        ->set('services', ['flatpack', 'setup'])
        ->set('description', 'Build a desk and set up a monitor')
        ->set('address', '1 Example Street, Geelong VIC 3220')
        ->set('details.firstName', 'Alex')
        ->set('details.lastName', 'Taylor')
        ->set('details.mobile', '0491 570 006')
        ->set('details.email', 'alex@example.com');
}

function successfulQuoteCheck(): array
{
    return ['success' => true, 'action' => 'quote', 'hostname' => parse_url(config('app.url'), PHP_URL_HOST)];
}

test('home and pricing link to a separate single page for quotes', function () {
    get(route('home'))->assertOk()->assertSee(route('quote'));
    get(route('pricing'))->assertOk()->assertSee(route('quote'));
    get(route('quote'))->assertOk()->assertSeeLivewire(Quote::class)
        ->assertSeeTextInOrder(['Flatpack assembly', 'Product setup', 'Product links', 'Photos', 'Street address', 'Your details', 'Mobile number', 'Request a free quote'])
        ->assertSee('site-key')->assertDontSee('test-secret')
        ->assertDontSeeText('Choose a date')->assertDontSeeText('Deposit')->assertDontSeeText('$60')
        ->assertSee(route('home').'#faqs');
});

test('an incomplete request shows all required fields before using any external service', function () {
    Livewire::test(Quote::class)->set('manualAddress', true)->call('submit')
        ->assertHasErrors(['services', 'description', 'address', 'suburb', 'postcode', 'details.firstName', 'details.lastName', 'details.email', 'details.mobile'])
        ->assertSeeText('Enter the address for the job.')
        ->assertSeeText('Please check the highlighted fields above.')
        ->set('services', ['other'])->set('details.mobile', '123')->set('details.email', 'invalid')
        ->set('productLinks.0', 'javascript:alert(1)')->set('postcode', 'ABC')
        ->call('submit')->assertHasErrors(['services', 'productLinks.0', 'details.mobile', 'details.email', 'postcode']);

    Http::assertNothingSent();
    expect(QuoteRequest::count())->toBe(0);
});

test('invalid quote fields point to their own error messages for screen readers', function () {
    $quote = Livewire::test(Quote::class)
        ->set('manualAddress', true)
        ->call('addLink')
        ->set('productLinks.1', 'invalid')
        ->call('submit');

    $document = HTMLDocument::createFromString($quote->html(), LIBXML_NOERROR);
    foreach ([
        'description' => 'Tell us what you need assembled or set up.',
        'productLinks.1' => 'Enter a complete product link starting with https:// or http://.',
        'address' => 'Enter the address for the job.',
        'suburb' => 'Enter your suburb.',
        'postcode' => 'Enter your postcode.',
        'details.firstName' => 'Enter your first name.',
        'details.lastName' => 'Enter your last name.',
        'details.email' => 'Enter your email address.',
        'details.mobile' => 'Enter your mobile number.',
    ] as $name => $message) {
        $field = $document->querySelector('[name="'.$name.'"]');
        $error = $document->getElementById($field->getAttribute('aria-describedby'));
        expect(trim($error->textContent))->toBe($message);
    }
});

test('a suburb or a street without a number cannot be submitted as the job address', function (string $address) {
    guestQuote()->set('address', $address)->call('submit', 'valid-token')
        ->assertHasErrors('address')->assertSeeText('Include the street number and street name.');

    Http::assertNothingSent();
    expect(QuoteRequest::count())->toBe(0);
})->with(['Geelong', 'Geelong VIC 3220', 'Example Street, Geelong VIC 3220', '12']);

test('an unconfirmed address keeps the street and suburb and asks for the missing postcode', function () {
    Http::fake([
        'challenges.cloudflare.com/*' => Http::response(successfulQuoteCheck()),
        'routes.googleapis.com/*' => Http::failedConnection(),
    ]);

    $form = guestQuote()->set('address', 'Unit 2, 1 Example Street, North Geelong VIC, Australia')
        ->call('submit', 'valid-token')->assertSet('manualAddress', true)
        ->assertSet('address', 'Unit 2, 1 Example Street')->assertSet('suburb', 'North Geelong')
        ->assertHasErrors(['postcode' => 'required'])->assertSeeText('Enter your postcode.');
    expect(QuoteRequest::count())->toBe(0)
        ->and(Mail::mailer('array')->getSymfonyTransport()->messages())->toBeEmpty();

    $form->set('postcode', '3215')->call('submit', 'new-token')
        ->assertHasNoErrors()->assertSeeText('Your quote request has been received.');
    $quote = QuoteRequest::sole();
    expect($quote->job['address'])->toBe('Unit 2, 1 Example Street, North Geelong VIC 3215, Australia')
        ->and($quote->job['metres'])->toBeNull();
});

test('manual quote entry requires a street, a suburb name and a four digit postcode', function () {
    guestQuote()->set('manualAddress', true)->set('address', 'Geelong')
        ->set('suburb', '3220')->set('postcode', '123')
        ->call('submit', 'valid-token')->assertHasErrors(['address', 'suburb', 'postcode']);
    Http::assertNothingSent();
});

test('a confirmed street address can be quoted without reentering a postcode', function () {
    Http::fake([
        'challenges.cloudflare.com/*' => Http::response(successfulQuoteCheck()),
        'routes.googleapis.com/*' => Http::response([
            'geocodingResults' => ['origin' => ['type' => ['premise']], 'destination' => ['type' => ['street_address']]],
            'routes' => [['distanceMeters' => 8300]],
        ]),
    ]);

    guestQuote()->set('address', '2/12A Example Street, Geelong VIC, Australia')
        ->call('submit', 'valid-token')->assertHasNoErrors()->assertSet('manualAddress', false);
    expect(QuoteRequest::sole()->job['metres'])->toBe(8300);
});

test('the quote form shows photo errors and updates the attachment count before submission', function () {
    Storage::fake('local');

    guestQuote()->set('photos', [
        UploadedFile::fake()->image('desk.jpg'),
        UploadedFile::fake()->image('chair.jpg'),
        UploadedFile::fake()->create('manual.pdf', 120),
    ])->assertHasErrors('photos.2')
        ->assertSeeText('Check your photos. Some couldn’t be attached.')
        ->assertDontSeeText('3 photos attached')
        ->call('removePhoto', 2)->assertHasNoErrors()
        ->assertDontSeeText('Check your photos. Some couldn’t be attached.')
        ->assertSeeTextInOrder(['2 photos attached', 'Request a free quote'])
        ->call('removePhoto', 1)->assertSeeText('1 photo attached')
        ->call('removePhoto', 0)->assertDontSeeText('1 photo attached');
});

test('a submitted quote rejects further edits to the form', function () {
    config(['services.google.routes_key' => null]);
    Http::fake(['challenges.cloudflare.com/*' => Http::response(successfulQuoteCheck())]);

    guestQuote()->call('submit', 'valid-token')->assertHasNoErrors()
        ->set('details.email', 'changed@example.com')->assertForbidden();

    expect(QuoteRequest::sole()->details['email'])->toBe('alex@example.com');
});

test('a failed quote submission keeps the draft and retries without duplicate alerts', function (bool $failDuringQueueing) {
    config([
        'queue.default' => 'database',
        'services.google.routes_key' => null,
        'app.owner.mobile' => '0491 570 007',
    ]);
    $disk = Storage::fake('local');
    Http::fake(['challenges.cloudflare.com/*' => Http::response(successfulQuoteCheck())]);
    $this->actingAs(User::factory()->create(['email' => 'alex@example.com']));
    $form = guestQuote()->set('photos', [UploadedFile::fake()->image('desk.jpg')]);
    $reference = $form->get('reference');
    Exceptions::fake();
    $failure = new RuntimeException('Temporary write failure');
    $writes = 0;
    $failOnce = function () use (&$writes, $failure, $failDuringQueueing): void {
        if (++$writes === ($failDuringQueueing ? 3 : 1)) {
            throw $failure;
        }
    };
    if ($failDuringQueueing) {
        Event::listen(JobQueueing::class, $failOnce);
    } else {
        QuoteRequest::creating($failOnce);
    }

    $form->call('submit', 'valid-token')->assertHasErrors('submission')
        ->assertSeeText('We couldn’t send your quote request. Your details are still here. Please try again.')
        ->assertSet('submitted', null)->assertSeeText('1 photo attached');
    Exceptions::assertReported(fn (RuntimeException $error): bool => $error === $failure);
    $this->assertDatabaseCount('quote_requests', 0);
    $this->assertDatabaseCount('jobs', 0);
    expect($disk->allFiles('quotes'))->toBeEmpty();

    Livewire::withQueryParams(['draft' => $reference])->test(Quote::class)
        ->assertSet('details.email', 'alex@example.com')->assertSeeText('1 photo attached')
        ->call('submit', 'new-token')->assertHasNoErrors()
        ->assertSeeText('Your quote request has been received.')
        ->call('submit', 'new-token');
    $quote = QuoteRequest::sole();
    expect($quote->reference)->toBe($reference);
    $disk->assertExists($quote->job['photos'][0]);
    $this->assertDatabaseCount('jobs', 3);
})->with(['saving the quote' => false, 'queueing the last notification' => true]);

test('a guest receives one printable quote reference and only the owner gets private photos and distance', function () {
    $this->freezeTime();
    config(['filesystems.default' => 'job-photos', 'filesystems.disks.job-photos.driver' => 's3']);
    $disk = Storage::fake('job-photos');
    Http::fake([
        'challenges.cloudflare.com/*' => Http::response(successfulQuoteCheck()),
        'routes.googleapis.com/*' => Http::response([
            'geocodingResults' => ['origin' => ['type' => ['premise']], 'destination' => ['type' => ['street_address']]],
            'routes' => [['distanceMeters' => 34000], ['distanceMeters' => 26300]],
        ]),
    ]);

    guestQuote()->set('manualAddress', true)->set('suburb', 'Geelong')->set('postcode', '3220')
        ->set('description', 'Desk <script>bad()</script>')
        ->set('productLinks.0', 'https://example.com/desk')
        ->set('photos', [UploadedFile::fake()->image('desk.jpg')])
        ->call('submit', 'valid-token')->assertHasNoErrors()
        ->assertSeeText('Your quote request has been received.')
        ->assertSee('aria-label="Quote reference"', false)
        ->assertSeeText('Print details')->assertSeeText('Back to home')
        ->assertSeeText('within one business day')
        ->assertSee('Desk <script>bad()</script>')->assertDontSee('<script>bad()', false)
        ->assertDontSeeText('26.3 km')->assertDontSeeText('Deposit')
        ->call('submit', 'valid-token');

    $quote = QuoteRequest::sole();
    expect($quote->customerReference())->toMatch('/^WBI-Q-\d{5,}$/')
        ->and($quote->user_id)->toBeNull()
        ->and($quote->job['address'])->toBe('1 Example Street, Geelong VIC 3220, Australia')
        ->and($quote->details['mobile'])->toBe('+61491570006')
        ->and($quote->getRawOriginal('details'))->not->toContain('alex@example.com')
        ->and($quote->getRawOriginal('job'))->not->toContain('Example Street')
        ->and(BookingRequest::count())->toBe(0);
    $disk->assertExists($quote->job['photos'][0]);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'siteverify') && $request['secret'] === 'test-secret' && $request['response'] === 'valid-token');
    Http::assertSentCount(2);

    $emails = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($emails)->toHaveCount(1);
    $verification = $emails->first()->getOriginalMessage();
    expect($verification->getTo()[0]->getAddress())->toBe('alex@example.com');
    $link = HTMLDocument::createFromString($verification->getHtmlBody(), LIBXML_NOERROR)
        ->querySelector('a[href*="signature="]')->getAttribute('href');
    get($link)->assertRedirect(route('quotes.show', $quote->reference));
    expect($emails)->toHaveCount(1);
    Livewire::test(ManageQuote::class, ['reference' => $quote->reference])->call('verifyEmail')->assertHasNoErrors();
    expect($emails)->toHaveCount(3);
    $owner = $emails->get(1)->getOriginalMessage();
    $customer = $emails->last()->getOriginalMessage();
    $reply = 'mailto:alex@example.com?subject=We%20Build%20It%20quote%20'.$quote->customerReference();
    expect($owner->getReplyTo())->toBeEmpty();
    expect($owner->getHtmlBody())->toContain('Reply to customer', 'href="'.$reply.'"');
    expect($owner->getTextBody())->toContain($reply);
    expect($customer->getReplyTo()[0]->getAddress())->toBe('owner@example.com');
    expect($customer->getHtmlBody().$customer->getTextBody())->not->toContain('Reply to customer', $reply);
    expect($owner->getTo()[0]->getAddress())->toBe('owner@example.com')
        ->and($owner->getHtmlBody())->toContain('26.3 km', 'View photo 1', 'signature=', 'example.com/desk', 'alex@example.com')
        ->not->toContain('Private origin', '<script>bad()')
        ->and($customer->getTo()[0]->getAddress())->toBe('alex@example.com')
        ->and($customer->getHtmlBody())->toContain($quote->customerReference(), 'within one business day', 'example.com/desk')
        ->toContain('signature=')->not->toContain('26.3 km', '/job-photos/', 'Private origin', '<script>bad()')
        ->and($customer->getTextBody())->toContain('https://example.com/desk')->not->toContain('/job-photos/', '26.3 km');

    $html = HTMLDocument::createFromString($owner->getHtmlBody(), LIBXML_NOERROR);
    $photo = $html->querySelector('a[href*="signature="]')->getAttribute('href');
    expect($owner->getTextBody())->toContain($photo, 'https://example.com/desk');
    $this->travel(6)->days();
    get($photo)->assertOk()->assertHeader('Content-Type', 'image/jpeg')
        ->assertStreamedContent($disk->get($quote->job['photos'][0]));
    $this->travel(2)->days();
    get($photo)->assertForbidden();
});

test('only the owner gets a short SMS when a quote is requested in production', function () {
    config(['app.owner.mobile' => '0491 570 007', 'services.sms.identity' => 'TestSender']);
    $quote = QuoteRequest::factory()->create();
    app()->detectEnvironment(fn (): string => 'production');
    mock(PinpointSMSVoiceV2Client::class)->shouldReceive('sendTextMessage')->once()->with([
        'DestinationPhoneNumber' => '+61491570007',
        'OriginationIdentity' => 'TestSender',
        'MessageType' => 'TRANSACTIONAL',
        'MessageBody' => 'We Build It '.$quote->customerReference().'. New quote request to review.',
    ]);

    QuoteReceived::sendFor($quote);

    expect(Mail::mailer('array')->getSymfonyTransport()->messages())->toHaveCount(2);
});

test('both quote emails still go out when SMS is unavailable or in development', function (string $environment, ?string $mobile, ?string $sender) {
    config(['app.owner.mobile' => $mobile, 'services.sms.identity' => $sender]);
    $quote = QuoteRequest::factory()->create();
    app()->detectEnvironment(fn (): string => $environment);
    mock(PinpointSMSVoiceV2Client::class)->shouldNotReceive('sendTextMessage');

    QuoteReceived::sendFor($quote);

    expect(Mail::mailer('array')->getSymfonyTransport()->messages())->toHaveCount(2);
})->with([
    'no sender' => ['production', '0491 570 007', null],
    'no owner mobile' => ['production', null, 'TestSender'],
    'local preview' => ['local', '0491 570 007', 'TestSender'],
]);

test('refresh restores the unfinished job, manual address, uploaded photos and contact details', function () {
    Storage::fake('local');
    $draft = guestQuote()->set('productLinks.0', 'https://example.com/desk')
        ->set('manualAddress', true)
        ->set('photos', [UploadedFile::fake()->image('desk.jpg')])
        ->call('submit')->assertHasErrors('verification')
        ->get('reference');

    Livewire::withQueryParams(['draft' => $draft])->test(Quote::class)
        ->assertSet('reference', $draft)
        ->assertSet('services', ['flatpack', 'setup'])
        ->assertSet('description', 'Build a desk and set up a monitor')
        ->assertSet('productLinks', ['https://example.com/desk'])
        ->assertSet('manualAddress', true)->assertSet('address', '1 Example Street')
        ->assertSet('suburb', 'Geelong')->assertSet('postcode', '3220')
        ->assertCount('photos', 1)->assertSeeText('desk.jpg')
        ->assertSet('details.firstName', 'Alex')->assertSet('details.lastName', 'Taylor')
        ->assertSet('details.email', 'alex@example.com')->assertSet('details.mobile', '0491 570 006');

    expect(QuoteRequest::count())->toBe(0);
    Http::assertNothingSent();
});

test('separate quote drafts stay private to their original session and expire', function () {
    $draft = guestQuote()->get('reference');
    $other = Livewire::test(Quote::class)->assertNotSet('reference', $draft)
        ->assertSet('details.email', '')->set('description', 'Another job')->get('reference');

    Livewire::withQueryParams(['draft' => $draft])->test(Quote::class)->assertSet('details.email', 'alex@example.com');
    Livewire::withQueryParams(['draft' => $other])->test(Quote::class)->assertSet('description', 'Another job');
    $this->travel(config('session.lifetime') + 1)->minutes();
    Livewire::withQueryParams(['draft' => $draft])->test(Quote::class)
        ->assertNotSet('reference', $draft)->assertSet('details.email', '');

    $fresh = guestQuote()->get('reference');
    session()->invalidate();
    Livewire::withQueryParams(['draft' => $fresh])->test(Quote::class)
        ->assertNotSet('reference', $fresh)->assertSet('description', '')->assertSet('details.email', '');
});

test('a cancelled save keeps the quote editable and a second tab cannot send the retry twice', function () {
    config(['services.google.routes_key' => null]);
    Http::fake(['challenges.cloudflare.com/*' => Http::response(successfulQuoteCheck())]);
    Exceptions::fake();
    $form = guestQuote();
    $otherTab = Livewire::withQueryParams(['draft' => $form->get('reference')])->test(Quote::class);
    $attempts = 0;
    QuoteRequest::creating(function () use (&$attempts): bool {
        return ++$attempts > 1;
    });

    $form->call('submit', 'first-token')->assertHasErrors('submission')
        ->assertSeeText('Your details are still here. Please try again.')
        ->assertSet('details.email', 'alex@example.com')->assertSet('submitted', null);
    Exceptions::assertReported(RuntimeException::class);
    $this->assertDatabaseCount('quote_requests', 0);
    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($messages)->toBeEmpty();

    $form->call('submit', 'second-token')->assertHasNoErrors();
    $quote = QuoteRequest::sole();
    $otherTab->call('submit', 'third-token')->assertHasNoErrors()->assertSeeText($quote->customerReference());
    $this->assertDatabaseCount('quote_requests', 1);
    expect($messages)->toHaveCount(1);
    Http::assertSentCount(2);
});

test('only the submitting session can refresh a confirmation without resending the quote', function () {
    config(['services.google.routes_key' => null]);
    Http::fake(['challenges.cloudflare.com/*' => Http::response(successfulQuoteCheck())]);

    $draft = guestQuote()->get('reference');
    Livewire::withQueryParams(['draft' => $draft])->test(Quote::class)
        ->call('submit', 'valid-token')->assertHasNoErrors();
    $quote = QuoteRequest::sole();
    expect($quote->reference)->toBe($draft);
    Livewire::withQueryParams(['draft' => $draft])->test(Quote::class)
        ->assertNotSet('reference', $draft)->assertSet('description', '')->assertSet('details.email', '');
    $url = route('quote', ['reference' => $quote->reference]);

    get($url)->assertOk()->assertSeeText($quote->customerReference())->assertSeeText('alex@example.com')
        ->assertSeeText('Request another quote')->assertDontSee('id="quote-form"', false);
    get(route('quote'))->assertOk()->assertSee('id="quote-form"', false)->assertDontSeeText($quote->customerReference());
    get($url)->assertOk()->assertSeeText($quote->customerReference());
    $this->flushSession();
    get($url)->assertOk()->assertDontSee($quote->customerReference())->assertDontSee('alex@example.com')
        ->assertDontSee('1 Example Street')->assertSee('id="quote-form"', false);

    expect(QuoteRequest::count())->toBe(1)
        ->and(Mail::mailer('array')->getSymfonyTransport()->messages())->toHaveCount(1);
    Http::assertSentCount(1);
});

test('a quote still reaches the owner for manual review when Google is unavailable', function () {
    $this->actingAs(User::factory()->create(['email' => 'alex@example.com']));
    Http::fake([
        'challenges.cloudflare.com/*' => Http::response(successfulQuoteCheck()),
        'routes.googleapis.com/*' => Http::failedConnection(),
    ]);
    guestQuote()->call('submit', 'valid-token')->assertHasNoErrors()->assertSeeText('WBI-Q-')
        ->assertDontSeeText('Please check the travel distance manually.');
    expect(QuoteRequest::sole()->job['metres'])->toBeNull();
    $emails = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($emails->first()->getOriginalMessage()->getHtmlBody())->toContain('Please check the travel distance manually.')
        ->and($emails->last()->getOriginalMessage()->getHtmlBody())->not->toContain('manually');
});

test('an unsuccessful security check keeps the form available without saving or emailing', function (array $response) {
    Http::fake(['challenges.cloudflare.com/*' => Http::response($response)]);
    guestQuote()->call('submit', 'invalid-token')->assertHasErrors('verification')
        ->assertSet('description', 'Build a desk and set up a monitor');
    expect(QuoteRequest::count())->toBe(0)
        ->and(Mail::mailer('array')->getSymfonyTransport()->messages())->toBeEmpty();
    Http::assertSentCount(1);
})->with([
    'expired' => [['success' => false]],
    'unrelated widget' => [['success' => true, 'action' => 'login', 'hostname' => 'localhost']],
    'another domain' => [['success' => true, 'action' => 'quote', 'hostname' => 'another.example']],
]);

test('local forms require configured Turnstile keys just like production', function () {
    config(['services.turnstile.site_key' => null, 'services.turnstile.secret_key' => null, 'services.google.routes_key' => null]);
    guestQuote()->call('submit', 'invalid-token')->assertHasErrors('verification');
    Http::assertNothingSent();

    app()->detectEnvironment(fn (): string => 'local');
    guestQuote()->assertDontSee('1x00000000000000000000AA')
        ->call('submit', 'dummy-token')->assertHasErrors('verification')
        ->assertSeeText('Verification is unavailable. Please try again later.');
    Http::assertNothingSent();
    expect(QuoteRequest::count())->toBe(0);
});

test('the official Turnstile test response is only accepted locally with both test keys', function () {
    config([
        'services.turnstile.site_key' => '1x00000000000000000000AA',
        'services.turnstile.secret_key' => '1x0000000000000000000000000000000AA',
        'services.google.routes_key' => null,
    ]);
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true, 'hostname' => 'example.com'])]);
    $quote = guestQuote();
    $quote->call('submit', 'XXXX.DUMMY.TOKEN.XXXX')->assertHasErrors('verification');

    app()->detectEnvironment(fn (): string => 'local');
    config(['services.turnstile.site_key' => 'another-key']);
    $quote->call('submit', 'XXXX.DUMMY.TOKEN.XXXX')->assertHasErrors('verification');
    expect(QuoteRequest::count())->toBe(0);

    config(['services.turnstile.site_key' => '1x00000000000000000000AA']);
    $quote->call('submit', 'XXXX.DUMMY.TOKEN.XXXX')->assertHasNoErrors()->assertSeeText('Your quote request has been received.');
    Http::assertSent(fn (Request $request): bool => $request['secret'] === '1x0000000000000000000000000000000AA'
        && $request['response'] === 'XXXX.DUMMY.TOKEN.XXXX');
});

test('login restores the job and photos and fills account details before sending the quote', function () {
    Storage::fake('local');
    $user = User::factory()->create(['name' => 'Chris Brown']);
    guestQuote()->set('photos', [UploadedFile::fake()->image('desk.jpg')])
        ->call('loginForQuote')->assertRedirect(route('login'));
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('quote'));
    $resumed = Livewire::test(Quote::class)->assertSet('details.firstName', 'Chris')->assertSet('details.lastName', 'Brown')
        ->assertSet('details.email', $user->email)->assertSet('details.mobile', '0491 570 006')
        ->assertSet('services', ['flatpack', 'setup'])->assertSeeText('desk.jpg')
        ->assertDontSeeText('Log in');
    Livewire::withQueryParams(['draft' => $resumed->get('reference')])->test(Quote::class)
        ->assertSet('details.email', $user->email)->assertSeeText('desk.jpg');
});
