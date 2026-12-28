<?php

use App\Livewire\AdministrationCreate;
use App\Models\BookingRequest;
use App\Models\Enquiry;
use App\Models\EnquiryStage;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use App\Models\User;
use Database\Seeders\AdministrationSeeder;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

function signInForAssistedRequests(): User
{
    test()->seed(AdministrationSeeder::class);
    $admin = User::factory()->create(['name' => 'Test Administrator', 'email' => 'admin@example.test'])->assignRole('administrator');
    test()->actingAs($admin);

    return $admin;
}

test('only verified administrators can open the shared customer step from the approved pages', function (string $type, string $title) {
    $url = route("administration.$type.create");
    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
    $admin = signInForAssistedRequests();
    $this->get(route('administration'))->assertOk()->assertSee($url);
    $this->get(route('administration.'.$type))->assertOk()->assertSee($url);
    $this->get($url)->assertOk()->assertSeeLivewire(AdministrationCreate::class)->assertSeeText($title);
    $admin->email_verified_at = null;
    $admin->save();
    $this->get($url)->assertRedirect(route('verification.notice'));
})->with([
    'quotes' => ['quotes', 'Create a quote'],
    'bookings' => ['bookings', 'Create a booking'],
]);

test('the calendar opens assisted booking and revoked administrators cannot search', function () {
    $admin = signInForAssistedRequests();
    $this->get(route('administration.calendar'))->assertOk()->assertSee(route('administration.bookings.create'));
    $form = Livewire::test(AdministrationCreate::class)->set('search', 'Brown');
    $admin->removeRole('administrator');

    $form->call('searchCustomers')->assertForbidden();
});

test('matching names and emails share the most recent mobile and distinct job addresses without changing records', function () {
    signInForAssistedRequests();
    Notification::fake();
    $this->freezeTime();
    $user = User::factory()->create(['name' => 'Alex Brown', 'email' => 'alex@example.test', 'updated_at' => now()->subYear()]);
    $contact = ['firstName' => 'Alex', 'lastName' => 'Brown', 'email' => 'Alex@example.test', 'mobile' => '+61491570001'];
    $booking = BookingRequest::factory()->create(['details' => $contact, 'job' => ['address' => '1 First St'], 'created_at' => now()->subMonth()]);
    QuoteRequest::factory()->create(['details' => $contact, 'job' => ['address' => '1 first st'], 'created_at' => now()->subWeeks(2)]);
    QuoteRequest::factory()->create(['details' => [...$contact, 'mobile' => '+61491570002'], 'job' => ['address' => '2 Second St'], 'created_at' => now()->subWeek()]);
    Enquiry::factory()->create(['details' => [...$contact, 'mobile' => '']]);

    Livewire::test(AdministrationCreate::class)
        ->set('search', '0491 570 001')->assertSet('matches', [])
        ->call('searchCustomers')->assertSet('total', 1)->assertSeeText('Verified account')
        ->call('selectCustomer', 0)->assertSet('details.mobile', '+61491570002')
        ->assertSet('addresses', ['2 Second St', '1 first st'])->assertSet('address', '2 Second St')
        ->set('address', '1 first st')->set('details.mobile', '0491 570 003')
        ->call('useCustomer')->assertHasNoErrors()->assertSet('accountId', $user->id)->assertSeeText('1 first st')
        ->call('editCustomer')->set('details.firstName', 'Sam')->call('useCustomer')
        ->assertSet('accountId', null)->assertSeeText('Guest')
        ->call('changeCustomer')->call('enterManually')->assertSet('details.email', '')->assertSet('addresses', [])->assertSet('address', '');

    expect($booking->fresh()->details)->toBe($contact);
    expect($user->fresh()->mobile)->toBeNull();
    Notification::assertNothingSent();
});

test('only a previous address belonging to the selected customer or a new address can be chosen', function () {
    signInForAssistedRequests();
    $address = '1 Example Street, Geelong VIC 3220, Australia';
    $details = ['firstName' => 'Sam', 'lastName' => 'Park', 'email' => 'sam@example.test', 'mobile' => '+61491570001'];
    QuoteRequest::factory()->create(['details' => $details, 'job' => ['address' => $address]]);

    Livewire::test(AdministrationCreate::class)
        ->set('search', '+61 491 570 001')->call('searchCustomers')->call('selectCustomer', 0)
        ->assertSet('address', $address)->call('useCustomer')->assertHasNoErrors()
        ->call('editCustomer')->set('address', '2 Other Street')->call('useCustomer')->assertHasErrors('address')
        ->set('address', '')->call('useCustomer')->assertHasNoErrors()->assertSet('address', '');
});

test('households sharing an email stay separate and spam cannot populate the customer form', function () {
    signInForAssistedRequests();
    $contact = ['firstName' => 'Sam', 'lastName' => 'Park', 'email' => 'family@example.test', 'mobile' => '+61491570001'];
    Enquiry::factory()->create(['details' => $contact]);
    BookingRequest::factory()->create(['details' => [...$contact, 'firstName' => 'Bill']]);
    Enquiry::factory()->create(['details' => [...$contact, 'firstName' => 'Chris'], 'stage' => EnquiryStage::Spam]);
    QuoteRequest::factory()->create(['details' => [...$contact, 'firstName' => 'James'], 'stage' => QuoteStage::Spam]);

    Livewire::test(AdministrationCreate::class)
        ->set('search', 'family@')->call('searchCustomers')->assertSet('total', 2)->assertSeeText('Sam Park')->assertSeeText('Bill Park')
        ->set('search', 'sam  PARK')->call('searchCustomers')->assertSet('total', 1)->call('selectCustomer', 0)
        ->assertSet('addresses', [])->call('useCustomer')->assertSet('accountId', null);
});

test('manual entry requires a valid mobile and only matches a verified account by both names and email', function () {
    signInForAssistedRequests();
    $account = User::factory()->create(['name' => 'Taylor Jones', 'email' => 'taylor@example.test']);
    User::factory()->unverified()->create(['name' => 'Taylor Jones', 'email' => 'other@example.test']);

    Livewire::test(AdministrationCreate::class)->call('enterManually')
        ->call('useCustomer')->assertHasErrors(['details.firstName', 'details.lastName', 'details.mobile'])
        ->assertSeeText('Enter the customer’s mobile number.')
        ->set('details.firstName', 'Taylor')->set('details.lastName', 'Jones')
        ->set('details.email', 'bad')->set('details.mobile', '01')->call('useCustomer')
        ->assertHasErrors(['details.email', 'details.mobile'])
        ->set('details.email', '')->set('details.mobile', '0491 570 006')->call('useCustomer')
        ->assertHasNoErrors()->assertSet('step', 'selected')->assertSet('accountId', null)
        ->call('editCustomer')->set('details.email', 'TAYLOR@example.test')->call('useCustomer')->assertSet('accountId', $account->id)
        ->call('editCustomer')->set('details.email', 'other@example.test')->call('useCustomer')->assertSet('accountId', null);
    $this->assertDatabaseCount('users', 3);
    $this->assertDatabaseCount('booking_requests', 0);
    $this->assertDatabaseCount('quote_requests', 0);
});

test('customer results are paged, escaped and limited to selectable entries', function () {
    signInForAssistedRequests();
    User::factory()->count(11)->sequence(fn ($sequence) => ['name' => 'Robin Last'.$sequence->index, 'email' => 'robin'.$sequence->index.'@example.test'])->create();
    User::factory()->create(['name' => '<b>Pat</b> Lee', 'email' => 'pat@example.test']);

    $search = Livewire::test(AdministrationCreate::class)->call('searchCustomers')->assertHasErrors('search');
    $page = HTMLDocument::createFromString($search->html(), LIBXML_NOERROR);
    $field = $page->querySelector('input[name="search"]');
    $error = $page->getElementById($field->getAttribute('aria-describedby'));
    expect(trim($error->textContent))->toBe('Enter a name, email address or mobile number.');

    $search->set('search', 'Robin')->call('searchCustomers')->assertCount('matches', 10);
    $first = HTMLDocument::createFromString($search->html(), LIBXML_NOERROR);
    expect(trim($first->querySelector('button[aria-disabled="true"]:not([disabled])')->textContent))->toBe('Previous');

    $search->call('changePage', 1)->assertCount('matches', 1);
    $last = HTMLDocument::createFromString($search->html(), LIBXML_NOERROR);
    expect(trim($last->querySelector('button[aria-disabled="true"]:not([disabled])')->textContent))->toBe('Next');

    $search->set('search', 'Pat@')->call('searchCustomers')->assertSee('&lt;b&gt;Pat&lt;/b&gt;', false)->assertDontSee('<b>Pat</b>', false)
        ->set('search', 'no-match')->call('searchCustomers')->assertSeeText('No customers found')
        ->call('selectCustomer', 0)->assertStatus(422);
});
