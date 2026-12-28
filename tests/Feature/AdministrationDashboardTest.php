<?php

use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\Enquiry;
use App\Models\EnquiryStage;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\AdministrationSeeder;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

function administrationDashboard(): string
{
    test()->seed(AdministrationSeeder::class);
    $user = User::factory()->create()->assignRole('administrator');

    return test()->actingAs($user)->get(route('administration'))->assertOk()->content();
}

test('an empty administration dashboard has working account and administration links', function () {
    $page = HTMLDocument::createFromString(administrationDashboard());
    $main = $page->querySelector('main')->textContent;
    expect($main)->toContain('No visits scheduled for today.', 'You’re all caught up.', 'No visits scheduled for the next seven days.')
        ->not->toContain('Bookings awaiting approval', 'Payments requiring attention');

    $sidebar = $page->querySelector('[data-flux-sidebar]');
    expect($sidebar->querySelector('button[disabled]'))->toBeNull();
    foreach (['administration', 'administration.bookings', 'administration.quotes', 'administration.enquiries', 'administration.calendar', 'home', 'dashboard'] as $route) {
        expect($sidebar->querySelector('a[href="'.route($route).'"]'))->not->toBeNull();
    }
    expect($sidebar->querySelector('form[method="POST"]')->getAttribute('action'))->toBe(route('logout'));
});

test('the schedule shows full visits today and only compact cards for the next seven Melbourne dates', function () {
    $today = CarbonImmutable::parse('2027-04-03 00:00', 'Australia/Melbourne');
    $this->travelTo($today->addHours(11));
    $visit = BookingRequest::factory()->state(['status' => 'paid', 'minutes' => 90]);
    $visit->create(['starts_at' => $today->addHours(14)->utc(), 'stage' => BookingStage::RescheduleRequested]);
    $morning = $visit->create([
        'starts_at' => $today->addHours(9)->utc(),
        'details' => ['firstName' => 'Sam', 'lastName' => 'Taylor', 'mobile' => '+61491570006'],
    ]);
    $visit->create(['starts_at' => $today->addDay()->utc(), 'stage' => BookingStage::CancellationRequested]);
    $visit->create(['starts_at' => $today->addDays(7)->setTime(23, 0)->utc()]);
    $visit->create(['starts_at' => $today->addDays(8)->utc()]);
    $visit->create(['starts_at' => $today->subMinute()->utc()]);
    $visit->create(['starts_at' => $today->addHours(12)->utc(), 'stage' => BookingStage::Cancelled]);
    BookingRequest::factory()->create(['starts_at' => $today->addDay()->utc(), 'status' => 'pending']);

    $page = HTMLDocument::createFromString(administrationDashboard());
    $cards = $page->querySelectorAll('section[aria-labelledby="todays-visits"] article');
    expect($cards)->toHaveCount(2);
    $first = $cards->item(0);
    expect($first->textContent)->toContain('9:00 am to 10:30 am', 'Sam Taylor', '0491 570 006', 'A dining table', '$20 deposit paid', 'Confirmed');
    expect($first->querySelector('a[href^="tel:"]')->getAttribute('href'))->toBe('tel:+61491570006');
    expect($first->querySelector('a[target="_blank"]')->getAttribute('href'))->toBe('https://www.google.com/maps/dir/?api=1&destination=1%20Example%20Street%2C%20Geelong%20VIC');
    foreach ($first->querySelectorAll('a') as $action) {
        expect($action->textContent)->toContain($morning->customerReference());
    }
    expect($cards->item(1)->textContent)->toContain('2:00 pm to 3:30 pm', 'Reschedule requested');

    $upcoming = $page->querySelector('section[aria-labelledby="upcoming-visits"]');
    expect($upcoming->querySelectorAll('article'))->toHaveCount(2);
    expect($upcoming->textContent)->toContain('Sunday 4 April', 'Saturday 10 April', 'Cancellation requested', 'Geelong', 'Flatpack assembly')
        ->not->toContain('Example Street', 'A dining table', 'Call customer');
});

test('attention counts outstanding work once and follows the fifteen minute deposit alert', function () {
    $this->freezeTime();
    BookingRequest::factory()->count(2)->create();
    $change = BookingRequest::factory()->create(['status' => 'paid', 'stage' => BookingStage::CancellationRequested]);
    Enquiry::factory()->create(['stage' => EnquiryStage::AwaitingUs, 'pending_change_id' => $change->id]);
    Enquiry::factory()->create(['stage' => EnquiryStage::AwaitingUs]);
    Enquiry::factory()->create(['stage' => EnquiryStage::AwaitingCustomer]);
    QuoteRequest::factory()->create(['stage' => QuoteStage::Review]);
    QuoteRequest::factory()->create(['stage' => QuoteStage::Verification]);
    BookingRequest::factory()->create(['status' => 'pending', 'payment_due_at' => now()->addMinutes(15)]);
    BookingRequest::factory()->create(['status' => 'pending', 'payment_due_at' => now()->addMinutes(16)]);
    BookingRequest::factory()->create(['status' => 'paid', 'stage' => BookingStage::AwaitingFinalPayment]);
    foreach (['pending', 'failed', 'refunded'] as $refund) {
        BookingRequest::factory()->create(['stage' => BookingStage::Cancelled, 'refund_status' => $refund]);
    }

    $page = HTMLDocument::createFromString(administrationDashboard());
    $counts = [];
    expect($page->querySelector('section[aria-labelledby="needs-attention"] a[href="'.route('administration.enquiries').'"]'))->not->toBeNull();
    foreach (['approvals', 'changes', 'payments'] as $category) {
        $link = route('administration.bookings', ['attention' => $category]);
        expect($page->querySelector('a[href="'.$link.'"]'))->not->toBeNull();
    }
    foreach ($page->querySelectorAll('section[aria-labelledby="needs-attention"] li') as $item) {
        $counts[trim($item->firstElementChild->textContent)] = (int) $item->lastElementChild->textContent;
    }
    expect($counts)->toBe([
        'Bookings awaiting approval' => 2,
        'Cancellation and rescheduling requests' => 1,
        'Quotes awaiting review' => 1,
        'Enquiries awaiting a reply' => 1,
        'Payments requiring attention' => 4,
    ]);
});
