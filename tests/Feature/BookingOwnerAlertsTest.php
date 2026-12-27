<?php

use App\Models\BookingRequest;
use App\Notifications\BookingUpdate;
use Aws\MockHandler;
use Aws\PinpointSMSVoiceV2\PinpointSMSVoiceV2Client;
use Aws\Result;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    config([
        'app.owner.email' => 'owner@example.com',
        'app.owner.mobile' => '0491 570 007',
        'services.sms.identity' => 'TestSender',
        'mail.from.address' => 'sender@example.com',
    ]);
});

test('production routes booking alerts to the owner without sending customer details by SMS', function (string $status, string $text) {
    $handler = new MockHandler([new Result(['MessageId' => 'test-message'])]);
    app()->instance(PinpointSMSVoiceV2Client::class, new PinpointSMSVoiceV2Client([
        'region' => config('services.sms.region'),
        'version' => '2022-03-31',
        'credentials' => ['key' => 'test', 'secret' => 'test'],
        'handler' => $handler,
        'retries' => 0,
    ]));
    $booking = BookingRequest::factory()->make([
        'status' => $status,
        'starts_at' => '2026-12-21 02:00:00',
        'minutes' => 60,
        'payment_method' => 'stripe',
        'payment_due_at' => now()->addMinutes(15),
    ]);
    $booking->details = [...$booking->details, 'email' => 'alex+visit@example.com'];
    $booking->save();
    app()->detectEnvironment(fn (): string => 'production');

    BookingUpdate::sendFor($booking);

    $sms = $handler->getLastCommand();
    expect($sms->getName())->toBe('SendTextMessage')
        ->and($sms['DestinationPhoneNumber'])->toBe('+61491570007')
        ->and($sms['OriginationIdentity'])->toBe('TestSender')
        ->and($sms['MessageBody'])->toContain($booking->customerReference(), $text)
        ->not->toContain($booking->job['address'], $booking->details['email'], $booking->details['mobile']);
    $emails = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($emails)->toHaveCount($status === 'pending' ? 1 : 2);
    $owner = $emails->last()->getOriginalMessage();
    expect($owner->getTo()[0]->getAddress())->toBe('owner@example.com');
    expect($owner->getReplyTo())->toBeEmpty();
    $reply = 'mailto:alex%2Bvisit@example.com?subject=We%20Build%20It%20booking%20'.$booking->customerReference();
    expect($owner->getHtmlBody())->toContain('Reply to customer', 'href="'.$reply.'"');
    expect($owner->getTextBody())->toContain($reply);
})->with([
    'review' => ['requested', 'New booking request'],
    'confirmed' => ['paid', 'Booking confirmed for Mon 21 Dec, 1:00 pm'],
    'unpaid' => ['pending', '$20 deposit is still pending. Check Stripe'],
]);

test('only the owner gets access notes, product links and temporary photo links', function (string $status, int $daysBeforeExpiry) {
    $this->travelTo(now('Australia/Melbourne')->setTime(10, 0));
    config(['filesystems.default' => 'job-photos']);
    $disk = Storage::fake('job-photos');
    $booking = BookingRequest::factory()->make([
        'status' => $status,
        'starts_at' => now()->addDays(12),
        'minutes' => 60,
    ]);
    $directory = 'bookings/'.$booking->reference;
    $product = 'https://example.com/table?size=large&colour=oak';
    $booking->job = [
        ...$booking->job,
        'accessNotes' => 'Use the side gate. <b>Unit 2</b>',
        'productLinks' => [$product, 'https://example.org/chairs'],
        'photos' => [
            $disk->putFile($directory, UploadedFile::fake()->image('table.jpg')),
            $disk->putFile($directory, UploadedFile::fake()->image('chairs.jpg')),
        ],
    ];
    $booking->save();

    BookingUpdate::sendFor($booking);

    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    $customer = $messages->first()->getOriginalMessage();
    $owner = $messages->last()->getOriginalMessage();
    expect($customer->getHtmlBody().$customer->getTextBody())->not->toContain('side gate', 'example.org/chairs', 'signature=', 'Reply to customer');
    expect($owner->getAttachments())->toBeEmpty();
    expect($owner->getHtmlBody())->toContain('Use the side gate.')->not->toContain('<b>Unit 2</b>');
    $email = HTMLDocument::createFromString($owner->getHtmlBody(), LIBXML_NOERROR);
    $links = collect($email->querySelectorAll('a'))->map(fn ($link) => $link->getAttribute('href'));
    expect($links->all())->toContain($product, 'https://example.org/chairs');
    $photos = $links->filter(fn (string $url) => str_contains($url, 'signature='))->values();
    expect($photos)->toHaveCount(2);
    expect($owner->getTextBody())->toContain('Use the side gate.', $product, $photos[0], $photos[1]);

    $this->travel($daysBeforeExpiry)->days();
    foreach ($photos as $index => $url) {
        expect($url)->toContain($booking->job['photos'][$index]);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertStreamedContent($disk->get($booking->job['photos'][$index]));
    }
    $this->get(strtok($photos[0], '?'))->assertForbidden();
    $this->get(strtok($photos[1], '?').'?'.parse_url($photos[0], PHP_URL_QUERY))->assertForbidden();
    $this->travel(1)->day();
    $this->travel(1)->minute();
    $this->get($photos[0])->assertForbidden();
})->with(['quote request' => ['requested', 6], 'confirmed visit' => ['paid', 12]]);

test('local owner SMS stays in the log even when an Amazon sender is configured', function () {
    $booking = BookingRequest::factory()->create();
    app()->detectEnvironment(fn (): string => 'local');
    Log::spy();
    $this->mock(PinpointSMSVoiceV2Client::class)->shouldNotReceive('sendTextMessage');

    BookingUpdate::sendFor($booking);

    Log::shouldHaveReceived('info')->once()->with('Owner SMS preview', Mockery::on(
        fn (array $context): bool => str_contains($context['message'], $booking->customerReference())
    ));
});

test('production never sends private booking details to the sender when owner contacts are missing', function () {
    config(['app.owner.email' => null, 'app.owner.mobile' => null]);
    $booking = BookingRequest::factory()->create();
    app()->detectEnvironment(fn (): string => 'production');
    $this->mock(PinpointSMSVoiceV2Client::class)->shouldNotReceive('sendTextMessage');

    BookingUpdate::sendFor($booking);

    $message = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    expect($message->getTo()[0]->getAddress())->toBe($booking->details['email']);
    expect($message->getReplyTo())->toBeEmpty();
});

test('an invalid owner mobile fails before contacting Amazon', function () {
    config(['app.owner.mobile' => '04123']);
    $booking = BookingRequest::factory()->create();
    app()->detectEnvironment(fn (): string => 'production');
    $this->mock(PinpointSMSVoiceV2Client::class)->shouldNotReceive('sendTextMessage');

    expect(fn () => BookingUpdate::sendFor($booking))->toThrow(InvalidArgumentException::class);
});

test('production queues only booking emails when the Amazon sender is missing', function (string $status) {
    config(['services.sms.identity' => null, 'queue.default' => 'database']);
    $booking = BookingRequest::factory()->create([
        'status' => $status,
        'starts_at' => now()->addDay(),
        'minutes' => 60,
        'payment_method' => 'stripe',
        'payment_due_at' => now()->addMinutes(15),
    ]);
    app()->detectEnvironment(fn (): string => 'production');
    $this->mock(PinpointSMSVoiceV2Client::class)->shouldNotReceive('sendTextMessage');

    BookingUpdate::sendFor($booking);

    $this->assertDatabaseCount('jobs', $status === 'pending' ? 1 : 2);
    $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 512])->assertSuccessful();
    $recipients = Mail::mailer('array')->getSymfonyTransport()->messages()
        ->map(fn ($message) => $message->getOriginalMessage()->getTo()[0]->getAddress());
    expect($recipients->all())->toBe($status === 'pending'
        ? ['owner@example.com']
        : [$booking->details['email'], 'owner@example.com']);
})->with([
    'manual review' => 'requested',
    'confirmed booking' => 'paid',
    'deposit reminder' => 'pending',
]);
