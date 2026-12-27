<?php

use App\Livewire\Booking;
use App\Livewire\Contact;
use App\Livewire\Settings\DeleteUserForm;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\Enquiry;
use App\Models\EnquiryStage;
use App\Models\User;
use App\Notifications\BookingAccessLink;
use App\Notifications\BookingUpdate;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Stripe\Checkout\Session;
use Stripe\Service\Checkout\SessionService;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-20 00:00:00 UTC');
    Notification::fake();
    Http::preventStrayRequests();
    config(['services.turnstile.site_key' => 'example', 'services.turnstile.secret_key' => 'example']);
    Http::fake(['challenges.cloudflare.com/*' => Http::response([
        'success' => true, 'action' => 'contact', 'hostname' => parse_url(config('app.url'), PHP_URL_HOST),
    ])]);
    $this->visit = BookingRequest::factory()->create([
        'status' => 'paid', 'starts_at' => now()->addDays(3), 'minutes' => 90, 'labour' => 85, 'travel_fee' => 0,
    ]);
});

test('the email received on deletion opens only that visit and keeps change requests available', function (string $change, BookingStage $stage) {
    $this->actingAs($user = User::factory()->create());
    $visit = $this->visit;
    $visit->update(['user_id' => $user->id]);
    $other = BookingRequest::factory()->create();
    Livewire::test(DeleteUserForm::class)->set('password', 'password')->call('deleteUser')->assertRedirect('/');
    $url = null;
    Notification::assertSentOnDemand(BookingAccessLink::class, function (BookingAccessLink $link, array $channels, object $recipient) use (&$url): bool {
        $url = $link->toMail($recipient)->actionUrl;

        return filled($url);
    });
    $query = ['booking' => $visit->reference, 'change' => $change];
    $this->get(route('contact', $query))->assertNotFound();
    $this->get($url)->assertRedirect(route('bookings.show', $visit->reference));
    $this->get(route('bookings.show', $visit->reference))->assertOk()
        ->assertSee('<meta name="robots" content="noindex">', false)
        ->assertSeeText($visit->customerReference())->assertSee(route('contact', $query));
    $this->get(route('bookings.show', $other->reference))->assertDontSeeText($other->customerReference());
    $this->get(route('contact', ['booking' => $other->reference]))->assertNotFound();

    $form = Livewire::withQueryParams($query)->test(Contact::class)
        ->assertSet('details.email', $visit->details['email'])->set('message', 'Please help with this visit.');
    $form->set('details.email', 'different@example.test')->call('submit', 'test-token')->assertHasErrors('details.email');
    $form->set('details.email', $visit->details['email'])->call('submit', 'test-token')->assertHasNoErrors();
    expect($visit->refresh()->stage)->toBe($stage)
        ->and($visit->status)->toBe('paid')
        ->and(Enquiry::sole()->stage)->toBe(EnquiryStage::AwaitingUs)
        ->and(Enquiry::sole()->user_id)->toBeNull()
        ->and(Enquiry::sole()->pendingChange->is($visit))->toBeTrue();
})->with([
    ['cancel', BookingStage::CancellationRequested],
    ['reschedule', BookingStage::RescheduleRequested],
]);

test('logging in during a guest cancellation keeps the original booking email and message', function () {
    $visit = $this->visit;
    $user = User::factory()->create();
    $this->get($visit->accessUrl())->assertRedirect(route('bookings.show', $visit->reference));

    Livewire::withQueryParams(['booking' => $visit->reference, 'change' => 'cancel'])->test(Contact::class)
        ->set('message', 'Please cancel my visit.')->call('loginForEnquiry')->assertRedirect(route('login'));
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('contact'));

    Livewire::withQueryParams([])->test(Contact::class)
        ->assertSet('change', 'cancel')->assertSet('bookingReference', $visit->reference)
        ->assertSet('details.email', $visit->details['email'])->assertSet('message', 'Please cancel my visit.');
});

test('altered and expired links hide details and can only be renewed at the original address', function () {
    $visit = $this->visit;
    $url = $visit->accessUrl();
    $show = route('bookings.show', $visit->reference);
    $this->get($url.'&edited=1')->assertRedirect($show);
    $this->get($show)->assertSeeText('Email a new link')->assertDontSeeText($visit->job['address']);
    $this->get($url);
    $page = Livewire::test(Booking::class, ['reference' => $visit->reference])->assertSeeText($visit->job['address']);
    $form = Livewire::withQueryParams(['booking' => $visit->reference, 'change' => 'cancel'])->test(Contact::class)
        ->set('message', 'Please cancel my visit.');
    $this->travel(24)->hours();
    $this->get($url)->assertRedirect($show);
    $page->call('refreshDeposit')->assertDontSeeText($visit->job['address'])->assertSeeText('Email a new link');
    $form->call('submit', 'test-token')->assertHasErrors('submission');
    expect($visit->refresh()->stage)->toBe(BookingStage::Confirmed);
    $this->assertDatabaseCount('enquiries', 0);
    $page->call('resendBookingLink')->assertHasNoErrors();
    Notification::assertSentOnDemand(BookingAccessLink::class, fn (BookingAccessLink $link, array $channels, object $recipient): bool => $recipient->routes['mail'] === $visit->details['email'] && $link->booking->is($visit));
    $this->get($show)->assertDontSeeText($visit->job['address']);
    $this->get($visit->accessUrl());
    $this->get($show)->assertSeeText($visit->job['address']);
});

test('queued customer links and updates are withheld if the booking email changes before delivery', function () {
    $visit = $this->visit;
    BookingAccessLink::sendFor($visit);
    BookingUpdate::sendFor($visit);
    $visit->update(['details' => [...$visit->details, 'email' => 'corrected@example.test']]);

    foreach ([BookingAccessLink::class, BookingUpdate::class] as $notification) {
        Notification::assertSentOnDemand($notification, function ($mail, array $channels, object $recipient): bool {
            $mail->booking->refresh();

            return ! $mail->shouldSend($recipient, 'mail');
        });
    }
    Notification::assertSentOnDemand(BookingUpdate::class, fn ($mail, $channels, $recipient) => $mail->forOwner && $mail->shouldSend($recipient, 'mail'));
    BookingAccessLink::sendFor($visit);
    Notification::assertSentOnDemand(BookingAccessLink::class, fn ($mail, $channels, $recipient) => $recipient->routes['mail'] === 'corrected@example.test' && $mail->shouldSend($recipient, 'mail'));
});

test('a guest can confirm the latest reviewed offer once using the existing booking', function () {
    $this->fakeStripeCheckout();
    $visit = $this->visit;
    $visit->update(['status' => 'requested', 'stage' => BookingStage::AwaitingCustomerResponse, 'approved_at' => now()]);
    $this->get($visit->accessUrl());
    $page = Livewire::test(Booking::class, ['reference' => $visit->reference])->assertSeeText('Confirm booking');
    $page->call('confirmVisit', 'outdated')->assertHasErrors('confirmation');
    $page->call('confirmVisit', $visit->offerVersion())->assertHasNoErrors()->assertRedirect(route('bookings.show', $visit->reference));
    expect($visit->refresh()->stage)->toBe(BookingStage::AwaitingDeposit)
        ->and($visit->payment_due_at->equalTo(now()->addMinutes(30)))->toBeTrue();
    $this->get(route('bookings.show', $visit->reference))->assertSeeText('Pay your deposit')->assertSeeText('choose PayTo')->assertDontSeeText('Confirm booking');
    $this->assertDatabaseCount('booking_requests', 1);
});

test('private access resumes the same embedded Stripe deposit without extending its deadline', function () {
    config(['services.stripe.secret' => 'sk_test_example', 'services.stripe.key' => 'pk_test_example']);
    $visit = $this->visit;
    $deadline = now()->addMinutes(21);
    $visit->update(['status' => 'pending', 'checkout_id' => 'cs_test_existing', 'payment_method' => 'stripe', 'payment_due_at' => $deadline]);
    $checkout = $this->mock(SessionService::class);
    $checkout->shouldNotReceive('create');
    $checkout->shouldReceive('retrieve')->once()->andReturn(Session::constructFrom([
        'id' => 'cs_test_existing', 'mode' => 'payment', 'client_reference_id' => $visit->reference, 'livemode' => false,
        'currency' => 'aud', 'amount_total' => 2000, 'payment_status' => 'unpaid', 'status' => 'open', 'client_secret' => 'cs_test_existing_secret_example',
    ]));
    $this->get(route('booking', ['reference' => $visit->reference]))->assertDontSee('cs_test_existing_secret_example');
    $this->get($visit->accessUrl());
    $this->get(route('bookings.show', $visit->reference))->assertSeeText('Pay your deposit')->assertSee('cs_test_existing_secret_example');
    expect($visit->refresh()->payment_due_at->equalTo($deadline))->toBeTrue();
});

test('the private booking route cannot grant guest access to a booking attached to an account', function () {
    $visit = $this->visit;
    $visit->update(['user_id' => User::factory()->create()->id]);
    $this->get($visit->accessUrl());
    Livewire::test(Booking::class, ['reference' => $visit->reference])
        ->assertDontSeeText($visit->job['address'])->call('resendBookingLink')->assertHasNoErrors();
    Notification::assertNothingSent();
    $this->get(route('contact', ['booking' => $visit->reference]))->assertNotFound();
});
