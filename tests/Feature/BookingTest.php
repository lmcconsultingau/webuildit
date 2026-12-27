<?php

use App\Livewire\Booking;
use App\Models\BookingRequest;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

use function Pest\Laravel\get;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    config(['services.google.places_key' => null, 'services.google.routes_key' => null]);
});

test('visitors can start a booking from the home and pricing pages', function () {
    get(route('home'))->assertOk()->assertSee(route('booking'));
    get(route('pricing'))->assertOk()->assertSee(route('booking'));

    get(route('booking'))->assertOk()
        ->assertHeader('Permissions-Policy', 'payment=(self "https://js.stripe.com" "https://checkout.stripe.com")')
        ->assertSeeLivewire(Booking::class)
        ->assertSeeTextInOrder(['Your job', 'Date and time', 'Your details', 'Review and pay'])
        ->assertSee(route('home').'#faqs')
        ->assertDontSeeText('Ready to get your');
});

test('only a verified booking can hold a time and the deposit step does not ask again', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-12 08:00', 'Australia/Melbourne'));
    app()->detectEnvironment(fn (): string => 'local');
    config([
        'services.turnstile.site_key' => 'site-key',
        'services.turnstile.secret_key' => 'test-secret',
    ]);
    $this->fakeStripeCheckout();
    Http::preventStrayRequests();
    $host = parse_url(config('app.url'), PHP_URL_HOST);
    Http::fakeSequence('https://challenges.cloudflare.com/turnstile/v0/siteverify')
        ->push(['success' => true, 'action' => 'quote', 'hostname' => $host])
        ->push(['success' => true, 'action' => 'booking', 'hostname' => 'other.example'])
        ->push(['success' => true, 'action' => 'booking', 'hostname' => $host]);

    $visit = Livewire::test(Booking::class)
        ->set('travelScenario', 'free')->set('services', ['flatpack'])
        ->set('description', 'A desk')->set('address', '1 Example Street, Geelong VIC 3220')
        ->call('continueToDateAndTime')->assertDontSee('data-action="booking"', false)
        ->set('startTime', '10:00')->assertDontSee('data-action="booking"', false)
        ->set('startTime', '13:00')
        ->assertSee('data-action="booking"', false)->assertDontSee('test-secret')
        ->call('continueToDetails')->assertHasErrors('verification')
        ->call('continueToDetails', 'quote-token')->assertHasErrors('verification')
        ->call('continueToDetails', 'wrong-host')->assertHasErrors('verification')
        ->assertSet('step', 2)->assertSet('holdId', null)->assertSet('startTime', '13:00');

    $visit->call('continueToDetails', 'valid-token')->assertHasNoErrors()
        ->assertSet('step', 3)->assertSet('holdUntil', now()->addMinutes(15)->timestamp)
        ->set('details.firstName', 'Alex')->set('details.lastName', 'Taylor')
        ->set('details.email', 'alex@example.com')->set('details.mobile', '0491570006')
        ->call('continueToReview')->assertDontSee('data-action="booking"', false)
        ->call('submitBooking')->assertSeeText('Pay your deposit');

    Http::assertSentCount(3);
    Http::assertSent(fn (Request $request): bool => $request['secret'] === 'test-secret' && $request['response'] === 'valid-token');
});

test('manual bookings require verification at submission and keep the job available for a retry', function () {
    config(['services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'test-secret']);
    Http::preventStrayRequests();
    Http::fakeSequence('https://challenges.cloudflare.com/turnstile/v0/siteverify')
        ->push(['success' => false])
        ->push(['success' => true, 'action' => 'booking', 'hostname' => parse_url(config('app.url'), PHP_URL_HOST)]);

    $visit = Livewire::test(Booking::class)
        ->set('services', ['setup'])->set('description', 'Set up a monitor')
        ->set('address', '1 Example Street, Geelong VIC 3220')
        ->call('continueToDateAndTime')->set('needsHelp', true)
        ->assertDontSee('data-action="booking"', false)
        ->call('continueToDetails')->assertSet('holdId', null)
        ->set('details.firstName', 'Alex')->set('details.lastName', 'Taylor')
        ->set('details.email', 'alex@example.com')->set('details.mobile', '0491570006')
        ->call('continueToReview')->assertSee('data-action="booking"', false)
        ->call('submitBooking')->assertHasErrors('verification')
        ->call('submitBooking', 'expired-token')->assertHasErrors('verification')
        ->assertSet('step', 4)->assertSeeText('Set up a monitor')
        ->assertSeeText('The security check didn’t go through. Please try again.');

    $this->assertDatabaseCount('booking_requests', 0);
    $visit->call('submitBooking', 'fresh-token')->assertHasNoErrors()->assertSeeText('Request received');
    expect(BookingRequest::sole()->status)->toBe('requested');
    Http::assertSentCount(2);
});

test('a job requires a service, a description and an address', function () {
    Livewire::test(Booking::class)
        ->call('continueToDateAndTime')
        ->assertHasErrors(['services' => 'required', 'description' => 'required', 'address' => 'required'])
        ->assertSeeTextInOrder(['Choose one or both services.', 'Flatpack assembly'])
        ->assertSeeText('Tell us what you need assembled or set up.')
        ->assertSeeText('Enter the address for your visit.')
        ->assertNotDispatched('modal-show');
});

test('a visitor can preview a job with either or both services and no optional fields', function (array $services) {
    Livewire::test(Booking::class)
        ->set('services', $services)
        ->set('description', 'Please help with my new desk.')
        ->set('address', '1 Example Street, Geelong VIC 3220')
        ->call('continueToDateAndTime')
        ->assertHasNoErrors()
        ->assertSeeText('Choose a date')
        ->assertSeeText('Choose a start time')
        ->assertNotDispatched('modal-show');
})->with([
    'assembly' => [['flatpack']],
    'setup' => [['setup']],
    'both' => [['flatpack', 'setup']],
]);

test('an unknown service and invalid product link cannot be submitted', function () {
    Livewire::test(Booking::class)
        ->set('services', ['unknown'])
        ->set('productLinks.0', 'invalid')
        ->call('continueToDateAndTime')
        ->assertHasErrors(['services' => 'in', 'productLinks.0' => 'url'])
        ->assertSeeText('Enter a complete product link starting with https:// or http://.');
});

test('removing one product link keeps the other links', function () {
    Livewire::test(Booking::class)
        ->set('productLinks.0', 'https://example.com/table')
        ->call('addLink')
        ->set('productLinks.1', 'https://example.com/desk')
        ->call('addLink')
        ->set('productLinks.2', 'https://example.com/chair')
        ->call('removeLink', 1)
        ->assertSet('productLinks', [0 => 'https://example.com/table', 2 => 'https://example.com/chair']);
});

test('a booking needs a street number and name before checking travel', function (string $address) {
    config(['services.google.routes_key' => 'test-key', 'services.google.booking_base' => 'Private origin']);
    Http::preventStrayRequests();

    Livewire::test(Booking::class)
        ->set('services', ['flatpack'])
        ->set('description', 'One dining table')
        ->set('address', $address)
        ->call('continueToDateAndTime')
        ->assertSet('step', 1)
        ->assertHasErrors(['address' => 'regex'])
        ->assertSeeText('Include the street number and street name.');

    Http::assertNothingSent();
})->with(['Geelong', 'Geelong VIC 3220', 'Example Street, Geelong VIC 3220', '12']);

test('manual entry requires a suburb and four digit postcode and skips Google', function () {
    Http::preventStrayRequests();
    config(['services.google.places_key' => 'test-key']);

    Livewire::test(Booking::class)
        ->set('manualAddress', true)
        ->set('address', '1 Example Street')
        ->set('description', 'One table')
        ->set('services', ['flatpack'])
        ->call('continueToDateAndTime')
        ->assertHasErrors(['suburb' => 'required', 'postcode' => 'required'])
        ->assertSeeText('Enter your suburb.')
        ->assertSeeText('Enter your postcode.')
        ->set('suburb', '3220')
        ->call('continueToDateAndTime')
        ->assertHasErrors(['suburb' => 'regex'])
        ->assertSeeText('Enter the name of your suburb.')
        ->set('suburb', 'Geelong')
        ->set('postcode', '123')
        ->call('continueToDateAndTime')
        ->assertSeeText('Enter a four digit postcode.')
        ->set('postcode', '3220')
        ->call('continueToDateAndTime')
        ->assertHasNoErrors();
});

test('switching to manual entry separates the locality without losing the street or unit', function (string $address, string $street, string $suburb, string $postcode) {
    Livewire::test(Booking::class)
        ->set('address', $address)
        ->set('manualAddress', true)
        ->assertSet('address', $street)
        ->assertSet('suburb', $suburb)
        ->assertSet('postcode', $postcode);
})->with([
    'full address' => ['1 Example Street, Geelong VIC 3220, Australia', '1 Example Street', 'Geelong', '3220'],
    'unit and multiword suburb' => ['Unit 2, 1 Example Street, North Geelong VIC 3215', 'Unit 2, 1 Example Street', 'North Geelong', '3215'],
    'suggestion without a postcode' => ['1 Example Street, Geelong VIC, Australia', '1 Example Street', 'Geelong', ''],
    'typed address' => ['1 Example Street, Geelong 3220', '1 Example Street', 'Geelong', '3220'],
    'street only' => ['Unit 2, 1 Example Street', 'Unit 2, 1 Example Street', '', ''],
]);

test('unfinished manual addresses survive switching to one field and back', function (string $street, string $suburb, string $postcode) {
    Livewire::test(Booking::class)
        ->set('manualAddress', true)
        ->set('address', $street)
        ->set('suburb', $suburb)
        ->set('postcode', $postcode)
        ->set('manualAddress', false)
        ->set('manualAddress', true)
        ->assertSet('address', $street)
        ->assertSet('suburb', $suburb)
        ->assertSet('postcode', $postcode);
})->with([
    'missing suburb' => ['1 Example Street', '', '3220'],
    'partial postcode' => ['1 Example Street', 'Geelong', '32'],
    'missing street' => ['', 'Geelong', '3220'],
]);

test('switching address entry keeps corrections and sends one complete address for travel', function () {
    config(['services.google.routes_key' => 'test', 'services.google.booking_base' => 'Private origin']);
    Http::preventStrayRequests();
    Http::fake(['https://routes.googleapis.com/directions/v2:computeRoutes' => Http::response([
        'geocodingResults' => [
            'origin' => ['type' => ['street_address']],
            'destination' => ['type' => ['premise']],
        ],
        'routes' => [['distanceMeters' => 15000]],
    ])]);

    Livewire::test(Booking::class)
        ->set('services', ['flatpack'])
        ->set('description', 'One table')
        ->set('address', '1 Example Street, Geelong VIC 3220, Australia')
        ->set('manualAddress', true)
        ->set('suburb', 'North Geelong')
        ->set('postcode', '3215')
        ->set('manualAddress', false)
        ->assertSet('address', '1 Example Street, North Geelong VIC 3215, Australia')
        ->set('manualAddress', true)
        ->call('continueToDateAndTime')
        ->assertHasNoErrors()
        ->assertSet('travelFee', 15);

    Http::assertSent(fn (Request $request) => $request['destination']['address'] === '1 Example Street, North Geelong VIC 3215, Australia');
});

test('changing the single address clears the previous suburb, postcode and manual errors', function () {
    Livewire::test(Booking::class)
        ->set('manualAddress', true)
        ->set('address', '1 Example Street')
        ->set('suburb', 'Geelong')
        ->call('continueToDateAndTime')
        ->assertHasErrors('postcode')
        ->set('manualAddress', false)
        ->assertHasNoErrors('postcode')
        ->assertHasErrors('description')
        ->assertSet('address', '1 Example Street, Geelong VIC, Australia')
        ->set('address', '2 New Street')
        ->set('manualAddress', true)
        ->assertSet('address', '2 New Street')
        ->assertSet('suburb', '')
        ->assertSet('postcode', '');
});

test('Google suggestions are restricted to Australia and the key stays on the server', function () {
    config(['services.google.places_key' => 'private-test-key']);
    Http::preventStrayRequests();
    Http::fake(['https://places.googleapis.com/v1/places:autocomplete' => Http::response([
        'suggestions' => [
            ['placePrediction' => ['text' => ['text' => '1 Example Street, Geelong VIC, Australia']]],
        ],
    ])]);

    Livewire::test(Booking::class)
        ->set('address', '1 E')
        ->set('address', '1 Example')
        ->assertSeeText('1 Example Street, Geelong VIC, Australia')
        ->assertSeeText('Google Maps')
        ->assertDontSee('private-test-key')
        ->set('address', '')
        ->assertDontSeeText('1 Example Street, Geelong VIC, Australia');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request['input'] === '1 Example'
        && $request['includedRegionCodes'] === ['au']
        && $request->hasHeader('X-Goog-Api-Key', 'private-test-key'));
});

test('address entry remains available when Google cannot return suggestions', function (bool $offline) {
    config(['services.google.places_key' => 'test-key']);
    Http::preventStrayRequests();
    Http::fake(['https://places.googleapis.com/v1/places:autocomplete' => $offline ? Http::failedConnection() : Http::response([], 429)]);

    Livewire::test(Booking::class)
        ->set('address', '1 Example Street')
        ->assertSet('address', '1 Example Street')
        ->assertSeeText('Enter address manually')
        ->assertDontSeeText('Google Maps');

    Http::assertSentCount(1);
})->with(['connection failure' => true, 'quota reached' => false]);

test('ten photos up to 10 MB each are accepted and extra photos can be removed', function () {
    $photos = array_map(fn (int $index) => UploadedFile::fake()->image("table-$index.jpg")->size(10240), range(1, 10));

    Livewire::test(Booking::class)
        ->set('photos', $photos)
        ->assertHasNoErrors()
        ->assertSeeText('table-10.jpg')
        ->set('photos', [UploadedFile::fake()->image('extra.jpg')])
        ->assertHasErrors(['photos' => 'max'])
        ->assertSeeText('Choose up to 10 photos.')
        ->assertSee('aria-describedby="photos-error"', false)
        ->call('removePhoto', 10)
        ->assertHasNoErrors()
        ->assertDontSee('aria-describedby="photos-error"', false)
        ->assertDontSeeText('extra.jpg');
});

test('server validation still protects mixed uploads and keeps the valid photos after removing an oversized one', function () {
    Livewire::test(Booking::class)
        ->set('photos', [
            UploadedFile::fake()->image('chair.jpg'),
            UploadedFile::fake()->image('kitchen.jpg')->size(10241),
            UploadedFile::fake()->image('table.jpg')->size(10240),
        ])
        ->assertHasErrors(['photos.1' => 'max'])
        ->assertHasNoErrors(['photos.0', 'photos.2'])
        ->assertSeeText('Check your photos. Some couldn’t be attached.')
        ->assertDontSeeText('3 photos attached')
        ->call('removePhoto', 1)
        ->assertHasNoErrors()
        ->assertDontSeeText('Check your photos. Some couldn’t be attached.')
        ->assertCount('photos', 2)
        ->assertSeeTextInOrder(['chair.jpg', 'table.jpg', '2 photos attached', 'Continue to date and time'])
        ->assertDontSeeText('kitchen.jpg');
});

test('invalid photos are flagged and can be removed', function (string $name, int $size, string $message) {
    Livewire::test(Booking::class)
        ->set('photos', [UploadedFile::fake()->create($name, $size)])
        ->assertHasErrors('photos.0')
        ->assertSeeText($message)
        ->assertSee('aria-describedby="photos-error"', false)
        ->call('removePhoto', 0)
        ->assertHasNoErrors()
        ->assertSet('photos', []);
})->with([
    'too large' => ['table.jpg', 10241, 'Each photo must be 10 MB or smaller.'],
    'wrong format' => ['invoice.pdf', 100, 'Please choose an image file.'],
]);
