<?php

use App\Actions\BookingTravelDistance;
use App\Livewire\Booking;
use App\Livewire\Contact;
use App\Livewire\Dashboard;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\Enquiry;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Stripe\Checkout\Session;
use Stripe\Service\Checkout\SessionService;

uses(RefreshDatabase::class);

test('guests are redirected to the login page', function () {
    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

test('authenticated users can visit the dashboard', function () {
    $user = User::factory()->create(['first_name' => 'Mary Jane']);
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk()->assertSeeText('Welcome, Mary Jane.')
        ->assertSeeText('You’re all set.')->assertSee(route('booking'))->assertSee(route('quote'))
        ->assertSee(route('profile.edit'))->assertSee(route('logout'));
});

test('a customer sees upcoming visits in local time and can contact us about the right booking', function () {
    $this->travelTo('2026-12-20 00:00:00 UTC');
    $user = User::factory()->create();
    $visit = BookingRequest::factory()->create([
        'user_id' => $user->id, 'status' => 'paid', 'starts_at' => '2026-12-21 23:00:00',
        'minutes' => 90, 'labour' => 85, 'travel_fee' => 15,
    ]);
    $request = BookingRequest::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->get(route('dashboard'))->assertOk()
        ->assertSeeTextInOrder(['Upcoming visits', $visit->customerReference(), 'Confirmed', 'Tuesday 22 December 2026, 10:00 am', '11:30 am', '$100', '$20 deposit paid', 'Bookings', 'Active bookings', $request->customerReference(), 'Awaiting our review'])
        ->assertSee(route('contact', ['booking' => $visit->reference, 'change' => 'reschedule']))
        ->assertSee(route('contact', ['booking' => $visit->reference, 'change' => 'cancel']))
        ->assertDontSeeText('Book again');

    Livewire::withQueryParams(['booking' => $visit->reference])->test(Contact::class)
        ->assertSet('relatedReference', $visit->customerReference())
        ->assertSet('details.email', $user->email);
    $this->get(route('booking', ['repeat' => $visit->reference]))->assertNotFound();
    $this->assertDatabaseCount('enquiries', 0);
});

test('quotes and enquiries show the original text, references and dates', function () {
    $this->travelTo('2026-12-21 23:00:00 UTC');
    $user = User::factory()->create();
    $quote = QuoteRequest::factory()->create(['user_id' => $user->id]);
    $enquiry = Enquiry::factory()->create([
        'user_id' => $user->id, 'related_reference' => $quote->customerReference(),
        'subject' => 'Table dimensions', 'message' => 'The table is <strong>two metres</strong> long.',
    ]);

    $this->actingAs($user)->get(route('dashboard'))->assertOk()
        ->assertSeeTextInOrder(['Active quotes', $quote->customerReference(), 'Flatpack assembly', '22 December 2026', 'A dining table',
            'Table dimensions', $enquiry->customerReference(), '22 December 2026', $quote->customerReference()])
        ->assertSee($enquiry->message)->assertDontSee($enquiry->message, false);
});

test('account actions identify their own records even when a quote links to a booking', function () {
    $user = User::factory()->create();
    $booking = BookingRequest::factory()->create(['user_id' => $user->id, 'status' => 'paid']);
    $quote = QuoteRequest::factory()->create([
        'user_id' => $user->id, 'stage' => QuoteStage::Booked, 'booking_request_id' => $booking->id,
    ]);
    $enquiry = Enquiry::factory()->create(['user_id' => $user->id]);

    $page = HTMLDocument::createFromString($this->actingAs($user)->get(route('dashboard'))->assertOk()->content(), LIBXML_NOERROR);

    foreach ([
        route('booking', ['reference' => $booking->reference]) => $booking->customerReference(),
        route('contact', ['booking' => $booking->reference]) => $booking->customerReference(),
        route('quotes.show', $quote->reference) => $quote->customerReference(),
        route('enquiries.show', $enquiry->reference) => $enquiry->customerReference(),
    ] as $url => $reference) {
        expect($page->querySelector('article a[href="'.$url.'"] .sr-only')->textContent)->toContain($reference);
    }
});

test('account history and action links exclude other customers and guests even with a matching email', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    foreach ([null, User::factory()->create()->id] as $userId) {
        $attributes = ['user_id' => $userId, 'details' => ['email' => $user->email]];
        $booking = BookingRequest::factory()->create($attributes + ['status' => 'expired']);
        $quote = QuoteRequest::factory()->create($attributes);
        $enquiry = Enquiry::factory()->create($attributes);

        $this->get(route('dashboard'))->assertOk()->assertSeeText('You’re all set.')
            ->assertDontSee($booking->customerReference())->assertDontSee($quote->customerReference())
            ->assertDontSee($enquiry->customerReference());

        $this->get(route('booking', ['repeat' => $booking->reference]))->assertNotFound();
        $this->get(route('contact', ['booking' => $booking->reference]))->assertNotFound();
        $this->get(route('booking', ['reference' => $booking->reference]))->assertDontSee($booking->customerReference());
    }
});

test('book again starts an editable job with fresh availability, prices and photos', function (string $status) {
    $this->travelTo('2026-12-20 00:00:00 UTC');
    $this->partialMock(BookingTravelDistance::class)->shouldReceive('__invoke')
        ->once()->with('1 Example Street, Geelong VIC')->andReturn(15000);
    $user = User::factory()->create();
    $booking = BookingRequest::factory()->create([
        'user_id' => $user->id, 'status' => $status, 'starts_at' => now()->subDay(),
        'stage' => $status === 'paid' ? BookingStage::Completed : BookingStage::Expired,
        'final_paid_at' => $status === 'paid' ? now() : null,
        'minutes' => 90, 'labour' => 99, 'travel_fee' => 25,
        'job' => [
            'description' => 'Office desk', 'services' => ['flatpack', 'setup'], 'address' => '1 Example Street, Geelong VIC',
            'accessNotes' => 'Across the road', 'photos' => ['bookings/private.jpg'], 'productLinks' => ['https://example.com/desk'],
        ],
    ]);

    $this->actingAs($user)->get(route('dashboard'))->assertOk()
        ->assertSee(route('booking', ['repeat' => $booking->reference]))->assertDontSee('bookings/private.jpg');
    $form = Livewire::withQueryParams(['repeat' => $booking->reference])->test(Booking::class)
        ->assertSet('step', 1)->assertSet('description', 'Office desk')
        ->assertSet('services', ['flatpack', 'setup'])->assertSet('accessNotes', 'Across the road')
        ->assertSet('address', '1 Example Street, Geelong VIC')->assertSet('minutes', 90)
        ->assertSet('productLinks', ['https://example.com/desk'])->assertSet('photos', [])
        ->assertSet('details.email', $user->email)->assertSet('travelFee', null)
        ->assertSet('visitDate', null)->assertSet('startTime', null)->assertSet('holdId', null)
        ->set('description', 'New desk');

    expect($form->get('reference'))->not->toBe($booking->reference);
    Livewire::withQueryParams(['draft' => $form->get('reference')])->test(Booking::class)
        ->assertSet('description', 'New desk')
        ->call('continueToDateAndTime')
        ->assertSet('step', 2)->assertSet('travelFee', 15)
        ->assertSet('labourPrice', 85)->assertSet('startTime', null);
    expect($booking->refresh()->job['description'])->toBe('Office desk');
    $this->assertDatabaseCount('booking_requests', 1);
})->with(['expired', 'paid']);

test('only the verified customer can resume the original Stripe checkout in another browser before expiry', function () {
    $this->freezeSecond();
    config(['services.stripe.secret' => 'sk_test_example', 'services.stripe.key' => 'pk_test_example']);
    $user = User::factory()->create();
    $deadline = now()->addMinutes(20);
    $booking = BookingRequest::factory()->create([
        'user_id' => $user->id, 'status' => 'pending', 'starts_at' => now()->addDay(), 'minutes' => 60,
        'payment_method' => 'stripe', 'payment_due_at' => $deadline, 'checkout_id' => 'cs_test_existing',
        'labour' => 60, 'travel_fee' => 0,
    ]);
    $checkout = $this->mock(SessionService::class);
    $checkout->shouldReceive('retrieve')->once()->with('cs_test_existing', ['expand' => ['payment_intent']])
        ->andReturn(Session::constructFrom([
            'id' => 'cs_test_existing', 'mode' => 'payment', 'client_reference_id' => $booking->reference,
            'livemode' => false, 'currency' => 'aud', 'amount_total' => 2000, 'payment_status' => 'unpaid',
            'status' => 'open', 'client_secret' => 'cs_test_existing_secret',
        ]));
    $url = route('booking', ['reference' => $booking->reference]);

    $this->actingAs(User::factory()->create())->get($url)->assertOk()->assertDontSee('cs_test_existing_secret');
    $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee($url)->assertSeeText('Pay deposit');
    $this->get($url)->assertOk()->assertSeeText('Pay your deposit')->assertSee('cs_test_existing_secret');

    expect($booking->refresh()->payment_due_at->equalTo($deadline))->toBeTrue();
    $this->travelTo($deadline);
    $this->get(route('dashboard'))->assertOk()->assertDontSeeText('Pay deposit')->assertDontSeeText('Book again');
});

test('customers can page through older requests in each tab', function () {
    $user = User::factory()->create();
    $quotes = QuoteRequest::factory()->count(6)->create(['user_id' => $user->id]);

    $dashboard = Livewire::actingAs($user)->test(Dashboard::class)
        ->assertDontSee($quotes->first()->customerReference())
        ->set('tab', 'quotes')->call('nextPage', 'quotes')
        ->assertSet('tab', 'quotes')->assertSee($quotes->first()->customerReference());

    $page = HTMLDocument::createFromString($dashboard->html(), LIBXML_NOERROR);
    $list = $page->getElementById('quotes-list');
    expect($list->querySelector('h2[tabindex="-1"]')->getAttribute('data-pagination-heading'))->toBe('quotes');
    expect($list->querySelector('button[aria-label="Previous"]:not([disabled])'))->not->toBeNull();
    expect($list->querySelector('button[aria-label="Next"][disabled]'))->not->toBeNull();
});
