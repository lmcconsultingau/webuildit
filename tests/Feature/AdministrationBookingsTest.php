<?php

use App\Livewire\AdministrationBookings;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\AdministrationSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

function signInToBookings(): User
{
    test()->seed(AdministrationSeeder::class);
    $user = User::factory()->create()->assignRole('administrator');
    test()->actingAs($user);

    return $user;
}

test('only verified administrators can open or search the business booking list', function () {
    $url = route('administration.bookings');
    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
    $user = signInToBookings();
    $this->get($url)->assertOk()->assertSeeLivewire(AdministrationBookings::class);
    $list = Livewire::test(AdministrationBookings::class);
    $user->removeRole('administrator');
    $list->call('searchBookings')->assertForbidden();
});

test('the booking list opens on today and groups appointments by Melbourne dates', function () {
    signInToBookings();
    $today = CarbonImmutable::parse('2027-01-22', 'Australia/Melbourne');
    $this->travelTo($today->addHours(12));
    $visit = BookingRequest::factory()->state(['status' => 'paid', 'minutes' => 90, 'labour' => 85, 'travel_fee' => 15]);
    $tomorrow = $visit->create(['starts_at' => $today->addDay()->utc()]);
    $afternoon = $visit->create(['starts_at' => $today->addHours(14)->utc()]);
    $morning = $visit->create(['starts_at' => $today->addHours(9)->utc()]);
    $later = $visit->create(['starts_at' => $today->addWeeks(2)->utc()]);
    $cancelled = $visit->create(['starts_at' => $today->utc(), 'stage' => BookingStage::Cancelled]);
    $unscheduled = BookingRequest::factory()->create(['stage' => BookingStage::AwaitingCustomerResponse]);

    Livewire::test(AdministrationBookings::class)->assertSet('tab', 'today')
        ->assertSeeInOrder([$morning->customerReference(), $afternoon->customerReference()])
        ->assertSee('9:00 am to 10:30 am')->assertSee('Geelong')->assertSee('Flatpack assembly')->assertSee('$100')
        ->assertDontSee($cancelled->customerReference())->assertDontSee($tomorrow->customerReference())
        ->set('tab', 'upcoming')->assertSeeInOrder([$tomorrow->customerReference(), $later->customerReference()])
        ->set('sort', 'latest')->assertSeeInOrder([$later->customerReference(), $tomorrow->customerReference()])
        ->set('tab', 'active')->assertSet('sort', 'default')
        ->assertSeeInOrder([$later->customerReference(), $unscheduled->customerReference()])->assertSee('Not scheduled')
        ->assertDontSee($cancelled->customerReference())
        ->set('tab', 'history')->assertSee($cancelled->customerReference())->assertDontSee($later->customerReference());
});

test('dashboard attention links open the matching subset and allow clearing it', function () {
    signInToBookings();
    $this->freezeTime();
    $request = BookingRequest::factory()->create(['created_at' => now()->subDays(2)]);
    $change = BookingRequest::factory()->create(['status' => 'paid', 'stage' => BookingStage::RescheduleRequested,
        'created_at' => now()->subDays(14), 'change_requested_at' => now()->subDay()]);
    $payment = BookingRequest::factory()->create(['status' => 'pending', 'created_at' => now()->subWeeks(3),
        'payment_due_at' => now()->addMinutes(15), 'alerted_at' => now()]);
    $new = BookingRequest::factory()->create(['status' => 'pending', 'payment_due_at' => now()->addMinutes(16)]);

    Livewire::test(AdministrationBookings::class)->assertSet('tab', 'attention')
        ->assertSeeInOrder([$request->customerReference(), $change->customerReference(), $payment->customerReference()])
        ->assertDontSee($new->customerReference());

    foreach (['approvals' => $request, 'changes' => $change, 'payments' => $payment] as $key => $expected) {
        Livewire::withQueryParams(['attention' => $key])->test(AdministrationBookings::class)
            ->assertSee($expected->customerReference())->assertViewHas('bookings', fn ($page) => $page->total() === 1)
            ->call('clearFilters')->assertViewHas('bookings', fn ($page) => $page->total() === 3);
    }
});

test('history and search keep independent sorting and distinguish paid and refunded bookings', function () {
    signInToBookings();
    $this->freezeTime();
    $paid = BookingRequest::factory()->create([
        'status' => 'paid', 'stage' => BookingStage::Completed, 'final_paid_at' => now()->subDay(),
        'created_at' => now()->subDays(2),
    ]);
    $refund = BookingRequest::factory()->create([
        'status' => 'paid', 'stage' => BookingStage::Cancelled, 'refund_status' => 'refunded', 'refund_amount' => 10,
        'created_at' => now()->subWeek(),
    ]);

    Livewire::test(AdministrationBookings::class)->set('tab', 'history')
        ->assertSeeInOrder([$refund->customerReference(), $paid->customerReference()])
        ->set('sort', 'newest')->assertSeeInOrder([$paid->customerReference(), $refund->customerReference()])
        ->set('search', 'Geelong')->call('searchBookings')->set('searchSort', 'oldest')
        ->assertSeeInOrder([$refund->customerReference(), $paid->customerReference()])
        ->call('clearSearch')->assertSeeInOrder([$paid->customerReference(), $refund->customerReference()])
        ->set('payment', 'paid')->assertSee('Paid in full')->assertDontSee($refund->customerReference())
        ->set('payment', 'refunded')->assertSee('$10 refunded')->assertDontSee($paid->customerReference());
});

test('submitted searches include history and clearing restores the selected tab', function () {
    signInToBookings();
    $open = BookingRequest::factory()->create();
    $closed = BookingRequest::factory()->create([
        'stage' => BookingStage::Declined,
        'details' => ['firstName' => 'Jo', 'lastName' => 'Nguyen', 'mobile' => '+61400111222'],
        'job' => ['address' => '12 Rose Avenue, Belmont VIC 3216, Australia', 'services' => ['setup']],
    ]);

    $list = Livewire::test(AdministrationBookings::class)->set('tab', 'active')
        ->set('search', 'jo nguyen')->assertDontSee($closed->customerReference());
    foreach (['JO NGUYEN', '0400 111 222', '+61 400 111 222', 'rose ave', $closed->customerReference()] as $term) {
        $list->set('search', $term)->call('searchBookings')->assertSee($closed->customerReference())
            ->assertSee('Belmont')->assertDontSee($open->customerReference());
    }
    $list->set('search', 'nothing matching')->call('searchBookings')->assertSee('No bookings match')
        ->call('clearSearch')->assertSet('tab', 'active')->assertSee($open->customerReference())->assertDontSee($closed->customerReference());
});

test('date, stage and payment filters combine and reset numbered pagination', function () {
    signInToBookings();
    $this->travelTo('2027-04-02 00:00:00 UTC');
    $day = CarbonImmutable::parse('2027-04-04', 'Australia/Melbourne');
    $paid = BookingRequest::factory()->state(['status' => 'paid', 'minutes' => 60]);
    $paid->count(10)->create(['starts_at' => $day->subMinute()->utc()]);
    $target = $paid->create(['starts_at' => $day->setTime(23, 30)->utc()]);
    $paid->create(['starts_at' => $day->addDay()->utc()]);
    $paid->create(['starts_at' => $day->utc(), 'stage' => BookingStage::AwaitingFinalPayment]);

    Livewire::test(AdministrationBookings::class)->set('tab', 'active')
        ->assertViewHas('bookings', fn ($page) => $page->count() === 10 && $page->lastPage() === 2)
        ->assertDontSee($target->customerReference())->call('gotoPage', 2)->assertSee($target->customerReference())
        ->set('from', '2027-04-04')->set('until', '2027-04-04')
        ->assertViewHas('bookings', fn ($page) => $page->currentPage() === 1 && $page->total() === 2)
        ->set('payment', 'balance')->assertDontSee($target->customerReference())
        ->set('stage', 'confirmed')->assertSee('No bookings match')
        ->set('payment', 'deposit')->assertSee($target->customerReference())
        ->call('clearFilters')->assertViewHas('bookings', fn ($page) => $page->total() === 13);
});
