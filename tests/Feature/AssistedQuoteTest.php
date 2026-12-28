<?php

use App\Actions\PruneJobPhotos;
use App\Livewire\AdministrationCreate;
use App\Livewire\AdministrationQuoteDetails;
use App\Livewire\AdministrationQuotes;
use App\Livewire\ManageQuote;
use App\Models\AssistedDraft;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use App\Models\User;
use App\Notifications\QuoteUpdate;
use Database\Seeders\AdministrationSeeder;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->seed(AdministrationSeeder::class);
    $this->actingAs(User::factory()->create()->assignRole('administrator'));
    Notification::fake();
    Http::preventStrayRequests();
    config([
        'services.google.routes_key' => 'routes-key',
        'services.google.booking_base' => 'Private origin',
        'services.google.places_key' => null,
        'filesystems.default' => 'local',
    ]);
});

function assistedQuoteForm(): Testable
{
    return Livewire::test(AdministrationCreate::class)
        ->call('enterManually')->set('details.firstName', 'Taylor')->set('details.lastName', 'Jones')
        ->set('details.mobile', '0491 570 006')->call('useCustomer')->assertHasNoErrors()
        ->call('editJob')->set('services', ['flatpack', 'setup'])->set('description', 'Build a desk')
        ->set('address', '1 Example Street, Geelong VIC 3220');
}

test('an assisted quote saves and restores its estimate without starting a customer quote or booking', function () {
    $routes = Http::sequence();
    foreach ([12500, 5000, 25000] as $distance) {
        $routes->push([
            'geocodingResults' => ['origin' => ['type' => ['street_address']], 'destination' => ['type' => ['premise']]],
            'routes' => [['distanceMeters' => $distance]],
        ]);
    }
    Http::fake(['routes.googleapis.com/*' => $routes]);

    $form = assistedQuoteForm()->set('productLinks.0', 'https://example.test/desk')
        ->call('preparePricing')->assertHasNoErrors()->assertSet('travel', '15')
        ->set('minutes', 90)->call('previewEstimate')->assertHasNoErrors()
        ->assertSeeTextInOrder(['Labour (1 hour 30 minutes)', '$85', 'Travel (12.5 km)', '$15', '$100', '$20', '$80'])
        ->call('editEstimate')->set('customLabour', true)->set('labour', '75')->set('travel', '22')
        ->set('message', 'Includes setup')->call('previewEstimate')->call('finishLater');

    expect(AssistedDraft::sole()->getRawOriginal('payload'))->not->toContain('Build a desk', 'Includes setup');
    Livewire::withQueryParams(['draft' => $form->get('draftId')])->test(AdministrationCreate::class)
        ->assertSet('step', 'review')->assertSeeText('Build a desk')->assertSee('https://example.test/desk')
        ->assertSeeText('$97')->assertSeeText('Includes setup')
        ->call('editJob')->set('description', 'Build two desks')->call('preparePricing')
        ->assertSet('travel', '22')->assertSet('labour', '75')
        ->call('editJob')->set('address', '2 Example Street, Geelong VIC 3220')->call('preparePricing')
        ->assertSet('travel', '0')->call('editJob')->set('address', '3 Example Street, Geelong VIC 3220')
        ->call('preparePricing')->assertSet('travel', '')->call('previewEstimate')->assertHasErrors('travel');

    Http::assertSentCount(3);
    Notification::assertNothingSent();
    $this->assertDatabaseCount('quote_requests', 0);
    $this->assertDatabaseCount('booking_requests', 0);
});

test('job and estimate checks still apply when an administrator enters the address and prices manually', function () {
    config(['services.google.routes_key' => null]);
    assistedQuoteForm()->set('services', [])->set('description', '')->set('productLinks.0', 'invalid')
        ->set('address', '1 Example Street')->call('preparePricing')->assertHasErrors(['services', 'description', 'productLinks.0'])
        ->set('services', ['setup'])->set('description', 'Set up a TV')->set('productLinks.0', '')
        ->call('preparePricing')->assertHasErrors(['suburb', 'postcode'])->assertSet('manualAddress', true)
        ->set('suburb', 'Geelong')->set('postcode', '3220')->call('preparePricing')->assertHasNoErrors()
        ->assertSet('travel', '')->set('travel', '0')->set('minutes', 65)->set('customLabour', true)
        ->call('previewEstimate')->assertHasErrors(['minutes', 'labour'])
        ->set('minutes', 60)->set('labour', '19')->call('previewEstimate')->assertHasErrors('labour')
        ->set('labour', '75')->call('previewEstimate')->assertHasNoErrors()->assertSeeText('$55');
});

test('saved photos are private to the administrator and can be removed after resuming', function () {
    $disk = Storage::fake('local');
    $admin = auth()->user();
    $form = assistedQuoteForm()->set('photos', [UploadedFile::fake()->image('desk.jpg')])->assertHasNoErrors();
    $path = $form->get('draftPhotos')[0];
    $disk->assertExists($path);
    $url = URL::temporarySignedRoute('job-photos.show', now()->addMinutes(10), ['path' => $path]);
    $this->get($url)->assertOk();
    $this->actingAs(User::factory()->create()->assignRole('administrator'))->get($url)->assertNotFound();
    $this->actingAs($admin);
    Livewire::withQueryParams(['draft' => $form->get('draftId')])->test(AdministrationCreate::class)
        ->assertSet('draftPhotos', [$path])->call('removeDraftPhoto', 0)->assertSet('draftPhotos', []);
    $disk->assertMissing($path);
    $this->get($url)->assertNotFound();
});

test('invalid uploads cannot be saved and a stale tab cannot leave new photos behind', function () {
    $disk = Storage::fake('local');
    $form = assistedQuoteForm()->set('photos', [UploadedFile::fake()->create('notes.pdf')])
        ->assertHasErrors('photos.0')->assertSet('draftPhotos', [])->call('removePhoto', 0);
    Livewire::withQueryParams(['draft' => $form->get('draftId')])->test(AdministrationCreate::class)
        ->set('description', 'Newer job details');
    $form->set('photos', [UploadedFile::fake()->image('old.jpg')])->assertSet('draftConflict', true);
    expect($disk->allFiles('drafts'))->toBeEmpty();
});

test('an estimate cannot be previewed before the job has been checked', function () {
    assistedQuoteForm()->call('previewEstimate')->assertForbidden();
});

test('the ten photo limit includes files already saved in the draft', function () {
    $disk = Storage::fake('local');
    $photos = array_map(fn (int $number): UploadedFile => UploadedFile::fake()->image("photo$number.jpg"), range(1, 10));
    assistedQuoteForm()->set('photos', $photos)->assertHasNoErrors()
        ->set('photos', [UploadedFile::fake()->image('extra.jpg')])->assertHasErrors('photos')
        ->call('preparePricing')->assertSet('step', 'job');
    expect($disk->allFiles('drafts'))->toHaveCount(10);
});

function previewAssistedQuote(string $email = ''): Testable
{
    config(['services.google.routes_key' => null]);

    return assistedQuoteForm()->call('editCustomer')->set('details.email', $email)->call('useCustomer')
        ->call('preparePricing')->set('travel', '15')->set('minutes', 90)
        ->set('customLabour', true)->set('labour', '75')->set('message', 'Includes desk setup.')
        ->call('previewEstimate')->assertHasNoErrors()->assertSet('step', 'review');
}

test('emailing the preview issues one private quote that a guest can accept without an account', function () {
    $this->freezeSecond();
    $admin = auth()->user();
    $form = previewAssistedQuote('guest@example.test');
    $otherTab = Livewire::withQueryParams(['draft' => $form->get('draftId')])->test(AdministrationCreate::class);
    $form->set('delivery', 'email')->call('issueQuote')->assertHasNoErrors();
    $quote = QuoteRequest::sole();
    $form->assertRedirect(route('administration.quotes.show', $quote));
    $otherTab->set('delivery', 'email')->call('issueQuote')->assertHasErrors('submission');
    $this->assertDatabaseCount('quote_requests', 1);
    $this->assertDatabaseCount('assisted_drafts', 0);
    $this->assertDatabaseCount('users', 1);
    expect($quote->stage)->toBe(QuoteStage::Provided)
        ->and($quote->total())->toBe(90)
        ->and($quote->job['address'])->toBe('1 Example Street, Geelong VIC 3220, Australia')
        ->and($quote->details['mobile'])->toBe('+61491570006')
        ->and($quote->user_id)->toBeNull()
        ->and($quote->expires_at->equalTo(now()->addDays(14)))->toBeTrue()
        ->and($quote->remind_at->equalTo(now()->addDays(7)))->toBeTrue()
        ->and($quote->assistance[0]['administrator'])->toBe($admin->id);
    Notification::assertSentOnDemandTimes(QuoteUpdate::class, 1);
    Notification::assertSentOnDemand(QuoteUpdate::class, fn (QuoteUpdate $notification, array $channels, object $recipient): bool => $recipient->routes['mail'] === 'guest@example.test' && $notification->toMail($recipient)->actionUrl === $quote->accessUrl());
    auth()->logout();
    $this->get(route('quotes.show', $quote->reference))->assertDontSeeText('Includes desk setup.');
    $this->get($quote->accessUrl())->assertRedirect(route('quotes.show', $quote->reference));
    Livewire::test(ManageQuote::class, ['reference' => $quote->reference])
        ->assertSeeText('Includes desk setup.')->assertSeeText('$90')->call('start', 'accept')->call('submit')->assertHasNoErrors();
    expect($quote->refresh()->stage)->toBe(QuoteStage::Accepted);
    $this->assertDatabaseCount('booking_requests', 0);
});

test('a printed quote needs no email and the administrator must explicitly confirm approval', function () {
    $form = previewAssistedQuote()->assertDontSeeText('Email a private link')
        ->call('issueQuote')->assertHasErrors('delivery');
    $page = HTMLDocument::createFromString($form->html(), LIBXML_NOERROR);
    $delivery = $page->querySelector('ui-radio-group');
    expect(trim($page->getElementById($delivery->getAttribute('aria-describedby'))->textContent))->toBe('Choose how to give the customer their quote.');

    $form->set('delivery', 'email')->call('issueQuote')->assertHasErrors('delivery');
    $this->assertDatabaseCount('quote_requests', 0);
    $form->set('delivery', 'print')->call('issueQuote')->assertHasNoErrors();
    $quote = QuoteRequest::sole();
    expect($quote->stage)->toBe(QuoteStage::Provided)->and($quote->remind_at)->toBeNull()
        ->and($quote->email_lookup)->toBeNull()->and($quote->user_id)->toBeNull();
    Livewire::test(AdministrationQuotes::class)->set('tab', 'waiting')->assertSeeText('Ready to print');
    Livewire::test(ManageQuote::class, ['reference' => $quote->reference])->call('resend')->assertSet('sent', true);
    Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])
        ->assertSeeText('Print quote')->assertSeeText('Quote prepared for printing')
        ->call('startApproval')->assertSeeText('The customer approved the $90 estimate.')
        ->call('recordApproval')->assertHasErrors(['approvalConfirmed', 'approvalMethod'])
        ->set('approvalMethod', 'other')->set('approvalConfirmed', true)->call('recordApproval')
        ->assertHasErrors('approvalNotes')->set('approvalMethod', 'phone')->set('approvalNotes', 'Private phone note')
        ->call('recordApproval')->assertHasNoErrors()->assertRedirect(route('administration.quotes.show', $quote));
    expect($quote->refresh()->stage)->toBe(QuoteStage::Accepted)
        ->and($quote->assistance[1]['method'])->toBe('phone')
        ->and($quote->assistance[1]['version'])->toBe(1)
        ->and($quote->getRawOriginal('assistance'))->not->toContain('Private phone note');
    $page = $this->get(route('administration.quotes.show', $quote))->assertOk()
        ->assertSeeText('Private phone note')->assertDontSeeText('Record customer approval');
    $print = str($page->getContent())->between('id="print-quote"', '</section>')->toString();
    expect($print)->toContain('Includes desk setup.', '$90', 'href="https://webuildit.au/contact"')->not->toContain('Private phone note');
    Notification::assertNothingSent();
    $this->assertDatabaseCount('booking_requests', 0);
});

test('a verbal quote keeps the verified customer link without sending mail or disclosing internal notes', function () {
    $customer = User::factory()->create(['name' => 'Taylor Jones', 'email' => 'taylor@example.test']);
    previewAssistedQuote($customer->email)->set('delivery', 'verbal')->call('issueQuote')->assertHasNoErrors();
    $quote = QuoteRequest::sole();
    expect($quote->user_id)->toBe($customer->id)->and($quote->remind_at)->toBeNull();
    Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])->call('startApproval')
        ->set('approvalMethod', 'person')->set('approvalConfirmed', true)->set('approvalNotes', 'Office only')
        ->call('recordApproval')->assertHasNoErrors();
    $this->actingAs($customer)->get(route('quotes.show', $quote->reference))
        ->assertOk()->assertSeeText('Includes desk setup.')->assertDontSee('Office only');
    Notification::assertNothingSent();
});

test('a pending approval cannot override an expired estimate', function () {
    previewAssistedQuote()->set('delivery', 'verbal')->call('issueQuote')->assertHasNoErrors();
    $quote = QuoteRequest::sole();
    $page = Livewire::test(AdministrationQuoteDetails::class, ['quote' => $quote])->call('startApproval')
        ->set('approvalMethod', 'phone')->set('approvalConfirmed', true);
    $this->travel(15)->days();
    $page->call('recordApproval')->assertHasErrors('submission');
    expect($quote->refresh()->currentStage())->toBe(QuoteStage::Expired)->and($quote->assistance)->toHaveCount(1);
});

test('draft uploads keep their individual dates when the quote is issued', function () {
    $disk = Storage::fake('local');
    $start = now('Australia/Melbourne')->subDays(10)->setTime(4, 0)->toImmutable();
    $this->travelTo($start);
    $form = previewAssistedQuote()->call('editJob')
        ->set('photos', [UploadedFile::fake()->image('desk.jpg')])->assertHasNoErrors();
    $this->travelTo($start->addDays(5));
    $form->set('photos', [UploadedFile::fake()->image('chair.jpg')])
        ->call('preparePricing')->call('previewEstimate')->set('delivery', 'print')
        ->call('issueQuote')->assertHasNoErrors();
    $quote = QuoteRequest::sole();
    [$desk, $chair] = $quote->job['photos'];

    $this->travelTo($start->addDays(90));
    app(PruneJobPhotos::class)();
    $disk->assertMissing($desk);
    $disk->assertExists($chair);
    expect($quote->refresh()->job['photos'])->toBe([$chair]);
});

test('issuing a quote transfers private photos and preserves the draft when a copy is missing', function () {
    $disk = Storage::fake('local');
    $form = previewAssistedQuote()->call('editJob')
        ->set('photos', [UploadedFile::fake()->image('desk.jpg'), UploadedFile::fake()->image('chair.jpg')])
        ->call('preparePricing')->call('previewEstimate')->set('delivery', 'print')->assertHasNoErrors();
    [$first, $second] = $form->get('draftPhotos');
    $disk->delete($second);
    $form->call('issueQuote')->assertHasErrors('submission');
    $disk->assertExists($first);
    expect($disk->allFiles('quotes'))->toBeEmpty();
    $this->assertDatabaseCount('assisted_drafts', 1);
    $this->assertDatabaseCount('quote_requests', 0);
    $disk->copy($first, $second);
    $form->call('issueQuote')->assertHasNoErrors();
    $quote = QuoteRequest::sole();
    $disk->assertMissing([$first, $second]);
    $disk->assertExists($quote->job['photos']);
    expect($quote->job['photos'])->toHaveCount(2)
        ->and(dirname($quote->job['photos'][0]))->toBe('quotes/'.$quote->reference);
});
