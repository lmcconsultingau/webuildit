<?php

use App\Livewire\AdministrationCreate;
use App\Models\AssistedDraft;
use App\Models\BookingRequest;
use App\Models\User;
use Database\Seeders\AdministrationSeeder;
use Database\Seeders\AssistedDraftSeeder;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

function signInForDrafts(): User
{
    test()->seed(AdministrationSeeder::class);
    $admin = User::factory()->create()->assignRole('administrator');
    test()->actingAs($admin);

    return $admin;
}

test('typing an incomplete customer saves one encrypted draft without making a reservation or sending messages', function () {
    $admin = signInForDrafts();
    Notification::fake();
    $form = Livewire::test(AdministrationCreate::class)->set('search', 'nobody@example.test')
        ->call('searchCustomers')->call('enterManually')->set('details.firstName', ' ');
    $this->assertDatabaseCount('assisted_drafts', 0);
    $page = HTMLDocument::createFromString($form->html(), LIBXML_NOERROR);
    expect(trim($page->querySelector('header [role="status"]')->textContent))->toBeEmpty();

    $form->set('details.firstName', 'Taylor')->set('details.email', 'unfinished@');
    $page = HTMLDocument::createFromString($form->html(), LIBXML_NOERROR);
    expect($page->querySelector('header [role="status"]')->textContent)->toContain('Draft saved');
    $form->call('finishLater')->assertRedirectToRoute('administration.quotes');

    $draft = AssistedDraft::sole();
    expect($draft->administrator_id)->toBe($admin->id);
    expect($draft->getRawOriginal('payload'))->not->toContain('Taylor', 'unfinished@');
    Livewire::withQueryParams(['draft' => $draft->id])->test(AdministrationCreate::class)
        ->assertSet('step', 'details')->assertSet('details.firstName', 'Taylor')->assertSet('details.email', 'unfinished@');
    $this->assertDatabaseCount('booking_requests', 0);
    $this->assertDatabaseCount('quote_requests', 0);
    Notification::assertNothingSent();
});

test('selecting a customer saves their address and checks the account again on resume', function () {
    signInForDrafts();
    $user = User::factory()->create(['name' => 'Jordan Green', 'email' => 'jordan@example.test']);
    BookingRequest::factory()->create(['details' => ['firstName' => 'Jordan', 'lastName' => 'Green', 'email' => $user->email, 'mobile' => '+61491570005']]);
    $form = Livewire::test(AdministrationCreate::class)->set('search', $user->email)
        ->call('searchCustomers')->call('selectCustomer', 0)->assertSeeText('Draft saved');
    $draft = AssistedDraft::sole();
    expect($draft->payload['address'])->toBe('1 Example Street, Geelong VIC');
    $form->set('address', '')->call('useCustomer')->assertSet('accountId', $user->id);
    $user->email_verified_at = null;
    $user->save();

    Livewire::withQueryParams(['draft' => $draft->id])->test(AdministrationCreate::class)
        ->assertSet('step', 'selected')->assertSet('accountId', null)->assertSet('address', '')
        ->call('editCustomer')->assertSet('addresses', ['1 Example Street, Geelong VIC']);
});

test('booking and quote lists only show the current administrator’s active drafts of that kind', function () {
    $admin = signInForDrafts();
    $this->seed(AssistedDraftSeeder::class);
    $other = AssistedDraft::factory()->create();
    $expired = AssistedDraft::factory()->create(['administrator_id' => $admin->id, 'updated_at' => now()->subDays(30)]);
    $booking = AssistedDraft::where('booking', true)->sole();
    $quote = AssistedDraft::where('administrator_id', $admin->id)->where('booking', false)->latest('updated_at')->firstOrFail();

    $this->get(route('administration.bookings'))->assertOk()->assertSeeText('My drafts')
        ->assertSee(route('administration.bookings.create', ['draft' => $booking->id]))->assertDontSee($quote->id);
    $this->get(route('administration.quotes'))->assertOk()->assertSeeText('Resume draft')
        ->assertSee(route('administration.quotes.create', ['draft' => $quote->id]))->assertDontSee($booking->id)
        ->assertDontSee($other->id)->assertDontSee($expired->id);
    $this->get(route('administration.bookings.create', ['draft' => $booking->id]))->assertOk()->assertSeeText('Customer details');
    foreach ([$booking, $other, $expired] as $unavailable) {
        $this->get(route('administration.quotes.create', ['draft' => $unavailable->id]))->assertNotFound();
    }
});

test('only real edits extend the draft lifetime and an old tab cannot overwrite saved progress', function () {
    $admin = signInForDrafts();
    $this->freezeSecond();
    $draft = AssistedDraft::factory()->create(['administrator_id' => $admin->id, 'updated_at' => now()->subDays(29)]);
    $photos = ['drafts/'.$draft->id.'/photo.jpg'];
    $draft->payload = [...$draft->payload, 'photos' => $photos];
    AssistedDraft::withoutTimestamps(fn () => $draft->save());
    $old = Livewire::withQueryParams(['draft' => $draft->id])->test(AdministrationCreate::class);
    $form = Livewire::withQueryParams(['draft' => $draft->id])->test(AdministrationCreate::class);
    $form->set('details.firstName', $draft->payload['details']['firstName']);
    expect($draft->fresh()->updated_at->toDateTimeString())->toBe(now()->subDays(29)->toDateTimeString());
    $form->set('details.firstName', 'New name');
    $old->set('details.firstName', 'Old tab');
    $page = HTMLDocument::createFromString($old->html(), LIBXML_NOERROR);
    expect(trim($page->querySelector('header [role="status"]')->textContent))->toBeEmpty();
    $warning = $page->querySelector('[role="group"][tabindex="-1"]');
    expect(trim($page->getElementById($warning->getAttribute('aria-labelledby'))->textContent))->toBe('Your changes weren’t saved');
    expect($page->getElementById($warning->getAttribute('aria-describedby'))->textContent)->toContain('Return to My drafts');
    expect($draft->fresh()->payload['details']['firstName'])->toBe('New name');
    expect($draft->fresh()->payload['photos'])->toBe($photos);
    $this->travel(29)->days();
    $this->get(route('administration.quotes.create', ['draft' => $draft->id]))->assertOk();
    $this->travel(1)->day();
    $form->set('details.firstName', 'Too late')->assertSet('draftConflict', true);
    $this->get(route('administration.quotes.create', ['draft' => $draft->id]))->assertNotFound();
});

test('pruning removes expired drafts and only files inside their own private directories', function () {
    $this->travelTo(now()->startOfHour());
    config(['filesystems.default' => 'local']);
    $disk = Storage::fake('local');
    $expired = AssistedDraft::factory()->create(['updated_at' => now()->subDays(30)]);
    $active = AssistedDraft::factory()->create(['updated_at' => now()->subDays(30)->addSecond()]);
    $ownPhoto = 'drafts/'.$expired->id.'/photo.jpg';
    $otherPhoto = 'drafts/'.$active->id.'/photo.jpg';
    $bookingPhoto = 'bookings/'.$expired->id.'/photo.jpg';
    foreach ([$ownPhoto, $otherPhoto, $bookingPhoto] as $path) {
        $disk->put($path, 'photo');
    }
    $expired->payload = [...$expired->payload, 'photos' => [$ownPhoto, $otherPhoto, $bookingPhoto]];
    AssistedDraft::withoutTimestamps(fn () => $expired->save());

    $this->artisan('schedule:run')->assertSuccessful();

    $this->assertModelMissing($expired);
    $this->assertModelExists($active);
    $disk->assertMissing($ownPhoto);
    $disk->assertExists([$otherPhoto, $bookingPhoto]);
});
