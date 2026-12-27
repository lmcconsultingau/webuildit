<?php

use App\Actions\QuoteLifecycle;
use App\Livewire\AdministrationQuotes;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use App\Models\User;
use Database\Seeders\AdministrationSeeder;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

function signInToQuotes(): User
{
    test()->seed(AdministrationSeeder::class);
    $admin = User::factory()->create()->assignRole('administrator');
    test()->actingAs($admin);

    return $admin;
}

test('only verified administrators can view or search quote records', function () {
    $customer = User::factory()->create();
    $quote = QuoteRequest::factory()->create(['user_id' => $customer->id]);
    $this->seed(AdministrationSeeder::class);
    $unverified = User::factory()->unverified()->create()->assignRole('administrator');
    foreach ([route('administration.quotes'), route('administration.quotes.show', $quote)] as $url) {
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs($customer)->get($url)->assertForbidden();
        $this->actingAs($unverified)->get($url)->assertRedirect(route('verification.notice'));
        auth()->logout();
    }

    $admin = signInToQuotes();
    $this->get(route('administration.quotes.show', 999))->assertNotFound();
    $list = Livewire::test(AdministrationQuotes::class);
    $admin->removeRole('administrator');
    $list->call('searchQuotes')->assertForbidden();
});

test('dashboard and quotes prioritise unanswered questions until the business replies', function () {
    $this->freezeTime();
    Notification::fake();
    $customer = User::factory()->create();
    $this->actingAs($customer);
    $quote = QuoteRequest::factory()->create(['user_id' => $customer->id, 'stage' => QuoteStage::Review]);
    $lifecycle = app(QuoteLifecycle::class);
    $lifecycle->provide($quote, 90, 15);
    $lifecycle->customer($quote->reference, 1, 'ask', ['message' => 'Can I add a shelf?']);
    $this->travel(5)->minutes();
    $review = QuoteRequest::factory()->create();
    $this->travel(5)->minutes();
    $lifecycle->customer($quote->reference, 1, 'ask', ['message' => 'And a desk?']);
    signInToQuotes();

    $dashboard = HTMLDocument::createFromString($this->get(route('administration'))->assertOk()->getContent());
    $item = $dashboard->querySelector('section[aria-labelledby="needs-attention"] a[href="'.route('administration.quotes').'"]');
    expect($item->parentElement->lastElementChild->textContent)->toContain('2');
    Livewire::test(AdministrationQuotes::class)->assertSet('tab', 'attention')
        ->assertSeeInOrder([$quote->customerReference(), 'Customer question', $review->customerReference()])
        ->set('tab', 'waiting')->assertDontSee($quote->customerReference());

    $lifecycle->reply($quote->refresh(), 'Yes, we can help with both.');
    Livewire::test(AdministrationQuotes::class)->assertDontSee($quote->customerReference())
        ->set('tab', 'waiting')->assertSee($quote->customerReference())->assertSee('Estimate sent');
});

test('quotes follow the deposit and expiry without putting unverified or spam requests in any tab', function () {
    $this->freezeTime();
    signInToQuotes();
    $unverified = QuoteRequest::factory()->create(['stage' => QuoteStage::Verification]);
    $spam = QuoteRequest::factory()->create(['stage' => QuoteStage::Spam]);
    $waiting = QuoteRequest::factory()->create(['stage' => QuoteStage::Response]);
    $expired = QuoteRequest::factory()->create(['stage' => QuoteStage::Provided, 'expires_at' => now()]);
    $declined = QuoteRequest::factory()->create(['stage' => QuoteStage::Declined, 'updated_at' => now()->subDay()]);
    $booking = BookingRequest::factory()->create(['status' => 'pending', 'stage' => BookingStage::PaymentProcessing, 'payment_due_at' => now()->addMinute()]);
    $accepted = QuoteRequest::factory()->create(['stage' => QuoteStage::Accepted, 'booking_request_id' => $booking->id,
        'expires_at' => now()->subHour(), 'minutes' => 90, 'travel_fee' => 15]);

    $list = Livewire::test(AdministrationQuotes::class)->assertSet('tab', 'waiting')
        ->assertSee($waiting->customerReference())->assertViewHas('quotes', fn ($page) => $page->total() === 1)
        ->set('tab', 'attention')->assertSee('No quotes need attention.')
        ->set('tab', 'accepted')->assertSee($accepted->customerReference())->assertSee('Payment processing')->assertSee('$100')
        ->assertViewHas('quotes', fn ($page) => $page->total() === 1)
        ->set('tab', 'history')->assertSeeInOrder([$expired->customerReference(), $declined->customerReference()])
        ->assertViewHas('quotes', fn ($page) => $page->total() === 2);
    $booking->update(['status' => 'paid']);
    $list->set('tab', 'accepted')->assertDontSee($accepted->customerReference())
        ->set('tab', 'history')->assertSee($accepted->customerReference())->assertSee('Booked')
        ->set('filter', 'verification')->assertSee($unverified->customerReference())->assertDontSee($spam->customerReference())
        ->set('filter', 'spam')->assertSee($spam->customerReference())->assertDontSee($unverified->customerReference())
        ->set('filter', '')->assertDontSee($spam->customerReference())->assertSee($expired->customerReference());
});

test('search runs on submission across tabs and keeps private details off the list', function () {
    signInToQuotes();
    $active = QuoteRequest::factory()->create(['details' => ['firstName' => 'Pat', 'lastName' => 'Lee', 'email' => 'pat@example.org']]);
    $past = QuoteRequest::factory()->create([
        'stage' => QuoteStage::Withdrawn,
        'details' => ['firstName' => 'Jo', 'lastName' => 'Nguyen', 'mobile' => '+61400111222', 'email' => 'jo@example.org'],
        'job' => ['address' => '12 Rose Avenue, Belmont VIC 3216, Australia', 'services' => ['setup']],
    ]);
    $spam = QuoteRequest::factory()->create(['stage' => QuoteStage::Spam, 'details' => $past->details]);
    $list = Livewire::test(AdministrationQuotes::class)->set('search', 'Jo Nguyen')
        ->assertSee($active->customerReference())->assertDontSee($past->customerReference());
    foreach ([$past->customerReference(), 'jo   nguyen', '0400 111 222', 'JO@example.org', '12 Rose Ave', 'Belmont'] as $term) {
        $list->set('search', $term)->call('searchQuotes')
            ->assertSee($past->customerReference())->assertSee('Product setup')->assertSee('Belmont')
            ->assertDontSee($active->customerReference())->assertDontSee($spam->customerReference());
    }
    $list->assertDontSee('12 Rose Avenue')->assertDontSee('jo@example.org')->assertDontSee('+61400111222')
        ->call('clearSearch')->assertSee($active->customerReference())->assertDontSee($past->customerReference())
        ->set('search', str_repeat('a', 256))->call('searchQuotes')->assertHasErrors(['search' => 'max']);
});

test('sorts the entire list before paginating and keeps the original acceptance order after a reply', function () {
    $this->freezeTime();
    signInToQuotes();
    $older = QuoteRequest::factory()->create(['stage' => QuoteStage::Accepted, 'stage_changed_at' => now()->subDay(),
        'details' => ['firstName' => 'Zoe', 'lastName' => 'West'], 'updated_at' => now(), 'created_at' => now()->subWeek()]);
    QuoteRequest::factory()->count(9)->create(['stage' => QuoteStage::Accepted, 'stage_changed_at' => now()->subHour(),
        'details' => ['firstName' => 'Mel', 'lastName' => 'Smith'], 'updated_at' => now()->subHour(), 'created_at' => now()->subDays(2)]);
    $newer = QuoteRequest::factory()->create(['stage' => QuoteStage::Accepted, 'stage_changed_at' => now()->subMinutes(20),
        'details' => ['firstName' => 'Ann', 'lastName' => 'King'], 'updated_at' => now()->subMinutes(20), 'created_at' => now()->subDay()]);

    Livewire::test(AdministrationQuotes::class)->assertSet('tab', 'accepted')
        ->assertSee($older->customerReference())->assertDontSee($newer->customerReference())
        ->assertViewHas('quotes', fn ($page) => $page->count() === 10)
        ->set('sort', 'name')->assertSeeInOrder(['Ann King', 'Mel Smith'])->assertDontSee('Zoe West')
        ->call('nextPage')->assertSee('Zoe West')->assertDontSee('Ann King')
        ->set('sort', 'activity')->assertSeeInOrder(['Zoe West', 'Ann King'])
        ->set('sort', 'newest')->assertSee('Ann King')->assertDontSee('Zoe West')
        ->set('sort', 'oldest')->assertSee('Zoe West')->assertDontSee('Ann King');
});

test('details show the submitted job, signed photos, conversation, estimate and linked visit safely', function () {
    $this->freezeTime();
    signInToQuotes();
    $disk = Storage::fake();
    $booking = BookingRequest::factory()->create(['status' => 'paid']);
    $quote = QuoteRequest::factory()->make(['stage' => QuoteStage::Accepted, 'booking_request_id' => $booking->id,
        'minutes' => 90, 'travel_fee' => 15,
        'conversation' => [['from' => 'customer', 'text' => 'Can you fit a shelf?', 'date' => now()->toIso8601String(), 'links' => ['javascript:alert(2)']]],
    ]);
    $path = 'quotes/'.$quote->reference.'/desk.jpg';
    $disk->put($path, 'sample');
    $quote->job = [...$quote->job, 'description' => '<b>My desk</b>', 'photos' => [$path, 'quotes/other/other.jpg'],
        'productLinks' => ['https://example.com/desk', 'javascript:alert(1)']];
    $quote->save();

    $url = route('administration.quotes.show', $quote);
    $this->get(route('administration.quotes'))->assertOk()->assertSee($url)->assertDontSee('Can you fit a shelf?');
    $page = $this->get($url)->assertOk()->assertSeeText([$quote->customerReference(), $quote->customerName(), $quote->details['email'],
        'Can you fit a shelf?', 'Booked', '$85', '$15', '$100'])->assertSee(route('administration.bookings.show', $booking))
        ->assertSee('https://example.com/desk')->assertSee('<b>My desk</b>')->assertDontSee('<b>My desk</b>', false)
        ->assertDontSee('javascript:alert')->assertDontSee('other.jpg');
    $image = HTMLDocument::createFromString($page->getContent())->querySelector('img[alt="View job photo 1"]')->getAttribute('src');
    $this->get($image)->assertOk();
    $this->travel(11)->minutes();
    $this->get($image)->assertForbidden();
});
