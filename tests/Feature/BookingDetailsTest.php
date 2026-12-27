<?php

use App\Actions\VerifyTurnstile;
use App\Livewire\Booking;
use App\Models\User;
use Aws\PinpointSMSVoiceV2\PinpointSMSVoiceV2Client;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::yesterday('Australia/Melbourne')->setTime(8, 0));
    Http::preventStrayRequests();
    config([
        'services.google.places_key' => null,
        'services.google.routes_key' => null,
    ]);
});

function visitForDetails(?UploadedFile $photo = null): Testable
{
    test()->partialMock(VerifyTurnstile::class)->shouldReceive('__invoke')->andReturnNull();

    $visit = Livewire::test(Booking::class)
        ->set('services', ['setup'])
        ->set('description', 'New computer')
        ->set('address', '1 Example Street, Geelong VIC 3220');

    if ($photo) {
        $visit->set('photos', [$photo]);
    }

    return $visit->call('continueToDateAndTime')->set('startTime', '13:00');
}

function guestDetails(): Testable
{
    return visitForDetails()->call('continueToDetails')
        ->set('details.firstName', 'Alex')
        ->set('details.lastName', 'Taylor')
        ->set('details.email', 'alex@example.com')
        ->set('details.mobile', '0491 570 006');
}

function confirmTravel(): void
{
    config(['services.google.routes_key' => 'test-key', 'services.google.booking_base' => 'Private origin']);
    Http::fake(['https://routes.googleapis.com/directions/v2:computeRoutes' => Http::response([
        'geocodingResults' => [
            'origin' => ['type' => ['street_address']],
            'destination' => ['type' => ['premise']],
        ],
        'routes' => [['distanceMeters' => 9000]],
    ])]);
}

test('guests must enter their contact details and an Australian mobile number', function () {
    visitForDetails()->call('continueToDetails')
        ->assertSeeText('You can book as a guest.')
        ->assertSet('holdUntil', null)
        ->set('details.mobile', '03 1234 5678')
        ->set('details.email', 'invalid')
        ->call('continueToReview')
        ->assertHasErrors(['details.firstName', 'details.lastName', 'details.email', 'details.mobile'])
        ->assertSeeText('Enter an Australian mobile number starting with 04 or +614.')
        ->assertSeeText('Please check the highlighted fields above.')
        ->assertDontSeeText('Submit request')
        ->assertDontSeeText('Continue to payment');
});

test('guests can review and correct their mobile number directly', function () {
    guestDetails()->call('continueToReview')
        ->assertHasNoErrors()
        ->assertSeeText('Review your request')
        ->assertSeeText('0491 570 006')
        ->call('editBooking', 3)
        ->set('details.mobile', '+61 491 570 007')
        ->call('continueToReview')
        ->assertSeeText('+61 491 570 007')
        ->assertDontSeeText('0491 570 006');
});

test('local bookings go straight to step four without a test code', function () {
    app()->detectEnvironment(fn (): string => 'local');

    guestDetails()->assertDontSeeText('Send code')
        ->assertDontSeeText('Local preview only.')
        ->call('continueToReview')
        ->assertSet('step', 4)->assertSeeText('Review your request');
});

test('an edited phone number is validated before returning to review', function () {
    guestDetails()->call('continueToReview')->call('editBooking', 3)
        ->set('details.mobile', '04123')
        ->call('continueToReview')
        ->assertHasErrors('details.mobile')
        ->assertSet('step', 3);
});

test('a customer can take time to enter details without restarting a valid hold', function () {
    confirmTravel();
    $visit = guestDetails();
    $expires = $visit->get('holdUntil');
    $this->travel(6)->minutes();

    $visit->call('continueToReview')->assertHasNoErrors()
        ->assertSet('holdUntil', $expires)
        ->assertSeeText('Continue to payment');
});

test('refreshing review restores the same reservation, photos and details without extending the hold', function () {
    confirmTravel();
    $visit = visitForDetails(UploadedFile::fake()->image('desk.jpg'))
        ->call('continueToDetails')
        ->set('details.firstName', 'Alex')
        ->set('details.lastName', 'Taylor')
        ->set('details.email', 'alex@example.com')
        ->set('details.mobile', '0491 570 006')
        ->call('continueToReview');

    $this->travel(6)->minutes();
    Livewire::withQueryParams(['draft' => $visit->get('reference')])->test(Booking::class)
        ->assertSet('step', 4)
        ->assertSet('holdId', $visit->get('holdId'))
        ->assertSet('holdUntil', now()->addMinutes(9)->timestamp)
        ->assertSet('startTime', '13:00')
        ->assertSet('details.email', 'alex@example.com')
        ->assertSet('description', 'New computer')
        ->assertCount('photos', 1)
        ->assertSeeText('Continue to payment');
});

test('going back through the booking keeps the draft without restoring a released time on refresh', function () {
    confirmTravel();
    $visit = guestDetails()->call('continueToReview');
    $hold = $visit->get('holdId');

    $visit->call('editBooking', 3)->assertSet('step', 3)->assertSet('holdId', $hold)
        ->call('backToDateAndTime')->assertSet('step', 2)->assertSet('holdId', null)
        ->call('backToJob')->assertSet('step', 1);

    Livewire::withQueryParams(['draft' => $visit->get('reference')])->test(Booking::class)
        ->assertSet('step', 1)
        ->assertSet('description', 'New computer')
        ->assertSet('details.email', 'alex@example.com')
        ->assertSet('holdId', null)
        ->assertSet('holdUntil', null);
});

test('refreshing an expired hold keeps the details but requires another start time', function () {
    confirmTravel();
    $visit = guestDetails()->call('continueToReview');
    $this->travel(15)->minutes();

    Livewire::withQueryParams(['draft' => $visit->get('reference')])->test(Booking::class)
        ->assertSet('step', 2)
        ->assertSet('startTime', null)
        ->assertSet('holdId', null)
        ->assertSet('holdUntil', null)
        ->assertSet('description', 'New computer')
        ->assertSet('details.mobile', '0491 570 006')
        ->assertSeeText('Your time is no longer held.');
});

test('a booking draft belongs to one session and a fresh booking starts separately', function () {
    $visit = guestDetails();
    $draft = $visit->get('reference');

    Livewire::test(Booking::class)->assertSet('step', 1)->assertSet('description', '');
    Livewire::withQueryParams(['draft' => $draft])->test(Booking::class)
        ->assertSet('step', 3)->assertSet('details.email', 'alex@example.com');

    session()->invalidate();
    Livewire::withQueryParams(['draft' => $draft])->test(Booking::class)
        ->assertSet('step', 1)->assertSet('description', '')->assertSet('details.email', '')
        ->assertNotSet('reference', $draft);
});

test('mobile details cannot be changed directly from the payment step', function () {
    guestDetails()->call('continueToReview')
        ->set('details.mobile', '0491570007')
        ->assertForbidden();
});

test('the mobile number is still required for contact', function () {
    guestDetails()->set('details.mobile', '')
        ->call('continueToReview')
        ->assertHasErrors(['details.mobile' => 'required'])
        ->assertSeeText('Enter your mobile number.');
});

test('review does not contact Amazon even when owner SMS is configured', function () {
    config(['services.sms.identity' => 'TestSender']);
    $this->mock(PinpointSMSVoiceV2Client::class)->shouldNotReceive('sendTextMessage');

    guestDetails()->call('continueToReview')->assertHasNoErrors()
        ->assertSeeText('Review your request')
        ->assertDontSeeText('Verified');
});

test('a hold excludes overlapping visits until released and keeps adjacent times available', function () {
    confirmTravel();
    $visit = visitForDetails()->call('continueToDetails')
        ->assertSet('holdUntil', now()->addMinutes(15)->timestamp)
        ->assertSeeText('We’re holding your time');

    $other = visitForDetails()
        ->assertSee('value="12:00"', false)
        ->assertDontSee('value="12:30"', false)
        ->assertDontSee('value="13:30"', false)
        ->assertSee('value="14:00"', false)
        ->call('continueToDetails')
        ->assertHasErrors('startTime');

    $visit->call('backToDateAndTime')->assertSet('holdUntil', null);
    $other->call('continueToDetails')->assertSet('step', 3);
});

test('editing contact details does not extend the hold and an expired visit must be selected again', function () {
    confirmTravel();
    $visit = guestDetails();
    $this->travel(14)->minutes();
    $visit->set('details.mobile', '0491570007');
    $this->travel(1)->minute();

    $visit->call('continueToReview')
        ->assertSet('step', 2)
        ->assertSet('startTime', null)
        ->assertHasErrors('startTime')
        ->assertDontSeeText('Submit request')
        ->assertDontSeeText('Continue to payment');

    visitForDetails()->call('continueToDetails')->assertSet('step', 3);
});

test('short notice and help requests do not reserve an appointment', function () {
    confirmTravel();
    visitForDetails()->set('startTime', '10:30')->call('continueToDetails')
        ->assertSet('holdUntil', null)->assertSeeText('No deposit is due now.');
    visitForDetails()->set('needsHelp', true)->call('continueToDetails')
        ->assertSet('holdUntil', null)->assertDontSeeText('Estimated total');
});

test('refreshing another booking tab keeps its own job and leaves the login draft available', function () {
    $otherDraft = Livewire::test(Booking::class)->set('description', 'Assemble a bookshelf')->get('reference');
    $visit = guestDetails();
    $visit->call('loginForBooking')->assertRedirect(route('login'));
    $user = User::factory()->create();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('booking'));

    Livewire::withQueryParams(['draft' => $otherDraft])->test(Booking::class)
        ->assertSet('reference', $otherDraft)->assertSet('description', 'Assemble a bookshelf')
        ->assertSet('step', 1);

    Livewire::withQueryParams([])->test(Booking::class)
        ->assertSet('reference', $visit->get('reference'))->assertSet('description', 'New computer')
        ->assertSet('step', 3)->assertSet('details.email', $user->email);
});

test('registering during a booking restores the visit and keeps multiword names in the correct fields', function () {
    Notification::fake();
    confirmTravel();
    guestDetails()->call('loginForBooking')->assertRedirect(route('login'));
    $this->get(route('login'))->assertSee(route('register'));
    $this->get(route('register'))->assertOk();

    $this->post(route('register.store'), [
        'first_name' => 'Mary Jane',
        'last_name' => 'Van Dyke',
        'email' => 'mary@example.com',
        'password' => 'new-password',
        'password_confirmation' => 'new-password',
    ])->assertRedirect(route('booking'));

    Livewire::test(Booking::class)
        ->assertSet('step', 3)->assertSet('description', 'New computer')
        ->assertSet('details.firstName', 'Mary Jane')->assertSet('details.lastName', 'Van Dyke')
        ->assertSet('details.email', 'mary@example.com')->assertSet('details.mobile', '0491 570 006');
});

test('navigation login returns guests to the same unfinished booking step', function (int $step) {
    confirmTravel();
    $user = User::factory()->create();
    $visit = match ($step) {
        1 => Livewire::test(Booking::class)->set('description', 'New computer'),
        2 => visitForDetails(),
        4 => guestDetails()->call('continueToReview'),
    };
    $reference = $visit->get('reference');
    $deadline = $visit->get('holdUntil');
    $visit->assertSee('$wire.loginForBooking()', false)->call('loginForBooking')->assertRedirect(route('login'));

    $this->travel(2)->minutes();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('booking'));

    Livewire::test(Booking::class)
        ->assertSet('reference', $reference)->assertSet('step', $step)
        ->assertSet('description', 'New computer')->assertSet('details.email', $user->email)
        ->assertSet('holdUntil', $deadline)->assertDontSee('$wire.loginForBooking()', false);
})->with([1, 2, 4]);

test('logging in restores the job, photos and original hold with the account details', function () {
    confirmTravel();
    $user = User::factory()->create(['name' => 'Alex Taylor']);
    $expires = now()->addMinutes(15)->timestamp;
    visitForDetails(UploadedFile::fake()->image('desk.jpg'))
        ->call('continueToDetails')
        ->assertHasNoErrors()->assertSet('step', 3)
        ->set('details.mobile', '0491570006')
        ->call('loginForBooking')
        ->assertRedirect(route('login'));

    $this->travel(2)->minutes();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('booking'));

    Livewire::test(Booking::class)
        ->assertSet('step', 3)
        ->assertSet('description', 'New computer')
        ->assertCount('photos', 1)
        ->assertSet('holdUntil', $expires)
        ->assertSet('details.firstName', 'Alex')
        ->assertSet('details.lastName', 'Taylor')
        ->assertSet('details.email', $user->email)
        ->assertSet('details.mobile', '0491570006')
        ->assertDontSeeText('You can book as a guest.');
});
