<?php

use App\Livewire\AdministrationBookingDetails;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\Enquiry;
use App\Models\EnquiryStage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\AdministrationSeeder;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

function bookingDetailsAdministrator(): User
{
    test()->seed(AdministrationSeeder::class);

    return User::factory()->create()->assignRole('administrator');
}

test('booking details only open for verified administrators with a valid booking', function () {
    $customer = User::factory()->create();
    $booking = BookingRequest::factory()->create(['user_id' => $customer->id]);
    $url = route('administration.bookings.show', $booking);
    $admin = bookingDetailsAdministrator();

    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs($customer)->get($url)->assertForbidden();
    $this->actingAs(User::factory()->unverified()->create()->assignRole('administrator'))
        ->get($url)->assertRedirect(route('verification.notice'));
    $this->actingAs($admin)->get(route('administration.bookings.show', 999))->assertNotFound();
});

test('dashboard and list cards open the selected visit with Melbourne times and the balance after deposit', function () {
    $this->actingAs(bookingDetailsAdministrator());
    $day = CarbonImmutable::parse('2027-01-22 09:00', 'Australia/Melbourne');
    $this->travelTo($day);
    $visit = BookingRequest::factory()->create([
        'starts_at' => $day->utc(), 'minutes' => 90, 'labour' => 85, 'travel_fee' => 15, 'status' => 'paid',
        'details' => ['firstName' => 'Sam', 'lastName' => 'Nguyen', 'mobile' => '+61491570006', 'email' => 'sam@example.com'],
        'job' => ['address' => '2 Example St, Geelong VIC', 'services' => ['flatpack', 'setup'],
            'accessNotes' => 'Use side gate', 'description' => 'Desk and monitor', 'productLinks' => ['https://example.com/desk']],
    ]);
    $next = BookingRequest::factory()->create(['starts_at' => $day->addDay()->utc(), 'status' => 'paid']);
    $url = route('administration.bookings.show', $visit);

    $this->get(route('administration'))->assertOk()->assertSee($url)->assertSee(route('administration.bookings.show', $next));
    $this->get(route('administration.bookings'))->assertOk()->assertSee($url);
    $page = $this->get($url)->assertOk()
        ->assertSeeText([$visit->customerReference(), 'Confirmed', 'Sam Nguyen', '0491 570 006', 'sam@example.com',
            'Friday 22 January 2027', '9:00 am to 10:30 am', '1 hour 30 minutes', '2 Example St, Geelong VIC',
            'Use side gate', 'Flatpack assembly and Product setup', 'Desk and monitor'])
        ->assertSeeTextInOrder(['Labour', '$85', 'Travel', '$15', 'Estimated total', '$100', 'Deposit paid', '$20', 'Estimated balance', '$80'])
        ->assertSeeTextInOrder(['Deposit method', 'Not recorded'])
        ->assertDontSeeText('Deposit unpaid')
        ->assertSee('tel:+61491570006')->assertSee('mailto:sam@example.com')
        ->assertDontSee($next->customerReference());
    $link = HTMLDocument::createFromString($page->content())->querySelector('a[href="https://example.com/desk"]');
    expect($link?->getAttribute('target'))->toBe('_blank');
});

test('an unscheduled request shows its review reason without inventing charges or exposing unsafe content', function () {
    $this->actingAs(bookingDetailsAdministrator());
    $request = BookingRequest::factory()->create([
        'job' => ['address' => 'Geelong', 'services' => ['setup'], 'description' => '<b>A TV</b>',
            'reviewReasons' => ['Travel distance unknown.'], 'productLinks' => ['javascript:alert(1)']],
    ]);

    $this->get(route('administration.bookings.show', $request))->assertOk()
        ->assertSeeText(['Not scheduled', 'Awaiting our review', 'Deposit unpaid', 'Travel distance unknown.', 'No payment due', 'To confirm'])
        ->assertSee('<b>A TV</b>')->assertDontSee('<b>A TV</b>', false)->assertDontSee('javascript:alert(1)')
        ->assertSeeTextInOrder(['Booking activity', 'Booking received'])
        ->assertDontSeeText(['Estimated balance', 'Deposit paid', 'The job photos expired', 'Show all (']);
});

test('pending booking changes show the linked conversation and private photos without enquiry actions', function (string $change) {
    $this->travelTo('2027-01-22 00:00:00 UTC');
    $this->actingAs(bookingDetailsAdministrator());
    $storage = Storage::fake();
    $booking = BookingRequest::factory()->create([
        'status' => 'paid', 'starts_at' => now()->addDays(3), 'minutes' => 60, 'labour' => 60, 'travel_fee' => 0,
    ]);
    $booking->requestChange($change);
    $enquiry = Enquiry::factory()->make([
        'pending_change_id' => $booking->id, 'stage' => EnquiryStage::AwaitingUs,
        'message' => 'The furniture arrived damaged.',
    ]);
    $first = 'enquiries/'.$enquiry->reference.'/box.jpg';
    $second = 'enquiries/'.$enquiry->reference.'/desk.jpg';
    $storage->put($first, 'box photo');
    $storage->put($second, 'desk photo');
    $enquiry->appendMessage('customer', $enquiry->message, ['https://example.test/desk'], [$first]);
    $enquiry->saveOrFail();
    $this->travel(5)->minutes();
    $enquiry->appendMessage('customer', 'The replacement arrives next week.', ['https://example.test/replacement'], [$second]);
    $enquiry->saveOrFail();
    Enquiry::factory()->create(['related_reference' => $booking->customerReference(), 'message' => 'Separate enquiry']);

    $page = $this->get(route('administration.bookings.show', $booking))->assertOk()
        ->assertSeeTextInOrder(['Customer request', '22 January 2027, 11:00 am', $enquiry->message, 'https://example.test/desk',
            '22 January 2027, 11:05 am', 'The replacement arrives next week.', 'https://example.test/replacement'])
        ->assertDontSeeText(['Separate enquiry', 'Reply to customer', 'Mark as resolved']);
    $photos = HTMLDocument::createFromString($page->content())->querySelectorAll('img[alt="View job photo 1"]');
    expect($photos)->toHaveCount(2);
    $this->get($photos->item(0)->getAttribute('src'))->assertOk()->assertStreamedContent('box photo');
    $this->get($photos->item(1)->getAttribute('src'))->assertOk()->assertStreamedContent('desk photo');
})->with(['cancel', 'reschedule']);

test('administrators can expand private booking activity in reverse order with Melbourne times', function () {
    $this->travelTo('2027-01-22 00:00:00 UTC');
    $this->actingAs(bookingDetailsAdministrator());
    $customer = User::factory()->create();
    $booking = BookingRequest::factory()->create(['user_id' => $customer->id]);
    $booking->recordActivity('Request information', 'Alex Taylor', 'Check the model number.');
    $booking->recordActivity('Information reminder sent', 'system');
    $booking->recordActivity('Customer provided more information', 'customer', 'Two desks');
    $booking->recordActivity('Appointment offered', 'Alex Taylor');
    $booking->recordActivity('Offer accepted', 'customer');
    $this->travel(10)->seconds();
    $booking->recordActivity('Booking details corrected', 'Alex Taylor', '<b>Private booking note</b>');
    $booking->save();

    Livewire::test(AdministrationBookingDetails::class, ['booking' => $booking->refresh()])
        ->assertSeeTextInOrder(['Booking activity', 'Show all (7)', 'Booking details corrected', 'Alex Taylor',
            '22 Jan 2027, 11:00:10 am', 'Offer accepted', 'Customer', 'Appointment offered',
            'Customer provided more information', 'Two desks', 'Information reminder sent', 'System'])
        ->assertSee('<b>Private booking note</b>')->assertDontSee('<b>Private booking note</b>', false)
        ->assertDontSeeText('Booking received')
        ->toggle('showAllActivity')
        ->assertSeeTextInOrder(['Show latest five', 'Information requested', 'Check the model number.', 'Booking received'])
        ->toggle('showAllActivity')->assertDontSeeText('Check the model number.');

    $this->actingAs($customer)->get(route('booking', ['reference' => $booking->reference]))
        ->assertOk()->assertDontSee(['Private booking note', 'Booking activity']);
    $this->get(route('dashboard'))->assertOk()->assertDontSee('Private booking note');
});

test('an unpaid deposit shows the requested amount, method and local deadline', function () {
    $this->actingAs(bookingDetailsAdministrator());
    $this->travelTo('2027-01-22 00:00:00 UTC');
    $booking = BookingRequest::factory()->create([
        'status' => 'pending', 'payment_method' => 'payid', 'payment_due_at' => now()->addMinutes(30),
    ]);

    $this->get(route('administration.bookings.show', $booking))->assertOk()
        ->assertSeeTextInOrder(['Deposit unpaid', 'Deposit requested', '$20', 'Deposit method', 'PayID', 'Payment deadline', '22 Jan 2027, 11:30 am'])
        ->assertDontSeeText(['Deposit paid', 'Estimated balance']);
});

test('processing deposits are distinguished from unpaid deposits', function () {
    $this->actingAs(bookingDetailsAdministrator());
    $booking = BookingRequest::factory()->create([
        'status' => 'pending', 'stage' => BookingStage::PaymentProcessing, 'payment_method' => 'stripe',
    ]);

    $this->get(route('administration.bookings.show', $booking))->assertOk()
        ->assertSeeTextInOrder(['Payment status', 'Deposit processing', 'Deposit method', 'Stripe'])
        ->assertDontSeeText(['Deposit unpaid', 'Deposit paid']);
});

test('cancelled bookings show the refund and expired photo notice without an outstanding balance', function () {
    $this->actingAs(bookingDetailsAdministrator());
    $booking = BookingRequest::factory()->make(['stage' => BookingStage::Cancelled, 'status' => 'paid',
        'labour' => 60, 'travel_fee' => 0, 'refund_amount' => 10, 'refund_status' => 'refunded']);
    $booking->job = [...$booking->job, 'photosExpired' => true];
    $booking->save();

    $this->get(route('administration.bookings.show', $booking))->assertOk()
        ->assertSeeText(['Cancelled', 'Free', '$10 refunded', 'The job photos expired after 90 days'])
        ->assertDontSeeText('Estimated balance');
});

test('the photo gallery signs only this booking’s photos and the links expire', function () {
    $this->freezeTime();
    $this->actingAs(bookingDetailsAdministrator());
    $storage = Storage::fake();
    $booking = BookingRequest::factory()->make();
    $path = 'bookings/'.$booking->reference.'/first.jpg';
    $storage->put($path, 'photo');
    $booking->job = [...$booking->job, 'photos' => [$path, 'bookings/'.$booking->reference.'/second.jpg', 'bookings/another/other.jpg']];
    $booking->save();

    $response = $this->get(route('administration.bookings.show', $booking))->assertOk()
        ->assertSee('View job photo 2')->assertSeeText(['Previous', 'Next'])->assertDontSee('other.jpg');
    $url = HTMLDocument::createFromString($response->content())->querySelector('img[alt="View job photo 1"]')->getAttribute('src');
    $this->get($url)->assertOk()->assertStreamedContent('photo');
    $this->travel(11)->minutes();
    $this->get($url)->assertForbidden();
});
