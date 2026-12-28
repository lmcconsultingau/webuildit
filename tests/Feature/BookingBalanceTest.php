<?php

use App\Actions\BookingBalance;
use App\Actions\MaintainBookings;
use App\Livewire\AdministrationBookingDetails;
use App\Livewire\Booking;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\User;
use App\Notifications\BookingDecision;
use App\Notifications\BookingReceipt;
use Database\Seeders\AdministrationSeeder;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Stripe\Checkout\Session;
use Stripe\Service\Checkout\SessionService;
use Stripe\WebhookSignature;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2027-01-03 00:00:00 UTC');
    $this->seed(AdministrationSeeder::class);
    Notification::fake();
    config(['services.stripe.secret' => 'sk_test_example', 'services.stripe.key' => 'pk_test_example',
        'services.stripe.webhook_secret' => 'whsec_example', 'app.owner.email' => 'owner@example.test']);
});

function balanceVisit(): BookingRequest
{
    return BookingRequest::factory()->create([
        'starts_at' => now()->subHours(2), 'minutes' => 90, 'labour' => 85, 'travel_fee' => 15,
        'status' => 'paid', 'payment_method' => 'stripe', 'checkout_id' => 'cs_test_deposit',
        'stage' => BookingStage::AwaitingFinalPayment, 'work_finished_at' => now(), 'worked_seconds' => 4200,
    ])->refresh();
}

/** @param array<string, mixed> $changes */
function balanceSession(BookingRequest $visit, array $changes = []): Session
{
    return Session::constructFrom($changes + [
        'object' => 'checkout.session', 'id' => 'cs_test_balance', 'client_secret' => 'cs_test_balance_secret_example',
        'mode' => 'payment', 'status' => 'open', 'payment_status' => 'unpaid', 'currency' => 'aud',
        'amount_total' => 6333, 'metadata' => ['purpose' => 'balance'], 'livemode' => false,
        'client_reference_id' => $visit->reference, 'expires_at' => now()->addMinutes(30)->getTimestamp(),
    ]);
}

function balanceEvent(Session $session, string $type = 'checkout.session.completed'): void
{
    $event = ['object' => 'event', 'type' => $type, 'livemode' => false, 'data' => ['object' => $session->toArray()]];
    test()->postJson(route('stripe.webhook'), $event, [
        'Stripe-Signature' => WebhookSignature::generateSignatureHeader(json_encode($event, JSON_THROW_ON_ERROR), 'whsec_example'),
    ])->assertNoContent();
}

test('emailing a guest a balance link leaves cash available until they open the embedded checkout', function () {
    $visit = balanceVisit();
    $admin = User::factory()->create()->assignRole('administrator');
    Livewire::actingAs($admin)->test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->assertSeeText(['Cash (preferred)', 'Email payment link'])->call('emailPaymentLink')->assertHasNoErrors();
    expect($visit->refresh()->final_checkout_id)->toBeNull();
    Notification::assertSentOnDemand(BookingDecision::class, function ($mail, $channels, $recipient) use ($visit): bool {
        return $recipient->routes['mail'] === $visit->details['email'] && str_contains($mail->message, '$63.33')
            && $mail->toMail($recipient)->actionUrl === $visit->accessUrl();
    });

    auth()->logout();
    $this->get($visit->accessUrl())->assertRedirect();
    $stripe = $this->mock(SessionService::class);
    $stripe->shouldReceive('create')->once()->withArgs(fn ($payload, $options) => $payload['line_items'][0]['price_data']['unit_amount'] === 6333 && $payload['metadata']['purpose'] === 'balance'
        && $payload['customer_email'] === $visit->details['email'] && $payload['ui_mode'] === 'elements'
        && $options['idempotency_key'] !== $visit->reference)->andReturn(balanceSession($visit));
    $page = Livewire::test(Booking::class, ['reference' => $visit->reference])
        ->assertSeeText('Pay $63.33 online')->call('payBalance')->assertHasNoErrors()
        ->assertSee('cs_test_balance_secret_example')->assertSee('data-amount="6333"', false)
        ->assertDontSeeText('Pay your deposit');
    expect($visit->refresh()->checkout_id)->toBe('cs_test_deposit')->and($visit->final_checkout_id)->toBe('cs_test_balance');
    $stripe->shouldReceive('retrieve')->once()->andReturn(balanceSession($visit, ['status' => 'complete', 'payment_status' => 'paid',
        'payment_intent' => ['object' => 'payment_intent', 'latest_charge' => ['object' => 'charge',
            'payment_method_details' => ['type' => 'card', 'card' => ['wallet' => ['type' => 'apple_pay']]]]]]));
    $page->call('refreshBalance')->assertSeeText('Print receipt')->assertSeeText('Final payment (Apple Pay)')
        ->assertDontSee('cs_test_balance_secret_example');
    expect($visit->refresh()->final_paid_cents)->toBe(6333)->and($visit->stage)->toBe(BookingStage::Completed);
    Notification::assertSentOnDemandOnce(BookingReceipt::class);
});

function assistedBalanceWithoutEmail(): BookingRequest
{
    $visit = balanceVisit();
    $visit->details = [...$visit->details, 'email' => ''];
    $visit->job = [...$visit->job, 'assisted' => true];
    $visit->payment_method = 'cash';
    $visit->checkout_id = null;
    $visit->save();

    return $visit->refresh();
}

test('saving an assisted payment email leaves the booking private and sends a link only on request', function () {
    $visit = assistedBalanceWithoutEmail();
    $oldLink = $visit->accessUrl();
    $details = $visit->details;
    $admin = User::factory()->create()->assignRole('administrator');
    $page = Livewire::actingAs($admin)->test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->assertSeeText('Save email')->assertDontSeeText('Email payment link')
        ->set('paymentEmail', '  sam@example.test  ')->call('savePaymentEmail')->assertHasNoErrors()
        ->assertSeeText(['sam@example.test', 'Email payment link'])->assertDontSeeText('Save email');

    $document = HTMLDocument::createFromString($page->html(), LIBXML_NOERROR);
    $confirmation = $document->querySelector('[role="status"][tabindex="-1"]');
    expect($document->getElementById($confirmation->getAttribute('aria-labelledby'))->textContent)->toContain('sam@example.test');

    expect($visit->refresh()->details)->toBe([...$details, 'email' => 'sam@example.test'])
        ->and($visit->user_id)->toBeNull()->and($visit->final_checkout_id)->toBeNull()
        ->and($visit->activity[0]['actor'])->toBe($admin->name)
        ->and($visit->getRawOriginal('details'))->not->toContain('sam@example.test');
    $this->assertDatabaseMissing('users', ['email' => 'sam@example.test']);
    Notification::assertNothingSent();

    $page->call('emailPaymentLink')->assertHasNoErrors();
    Notification::assertSentOnDemand(BookingDecision::class, fn ($mail, $channels, $recipient) => $recipient->routes['mail'] === 'sam@example.test'
        && $mail->toMail($recipient)->actionUrl === $visit->accessUrl());
    auth()->logout();
    $this->followingRedirects()->get($oldLink)->assertDontSeeText('Pay $63.33 online');
    $this->followingRedirects()->get($visit->accessUrl())->assertOk()->assertSeeText('Pay $63.33 online');
});

test('an assisted cash payment can email the receipt without Stripe or linking an existing account', function () {
    config(['services.stripe.key' => null, 'services.stripe.secret' => null]);
    $visit = assistedBalanceWithoutEmail();
    $customer = User::factory()->create();
    $form = Livewire::actingAs(User::factory()->create()->assignRole('administrator'))
        ->test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->set('finalMethod', 'cash')->set('paymentReceived', true)
        ->set('paymentEmail', $customer->email)->call('recordPayment')->assertHasErrors('paymentEmail');

    $page = HTMLDocument::createFromString($form->html(), LIBXML_NOERROR);
    $email = $page->querySelector('input[name="paymentEmail"]');
    $descriptions = collect(explode(' ', $email->getAttribute('aria-describedby')))
        ->map(fn (string $id): string => trim($page->getElementById($id)->textContent));
    expect($descriptions->all())->toContain('Save an address to email the receipt when you complete the booking.', 'Save the email address or clear it before completing the booking.');

    $form->call('savePaymentEmail')->assertHasNoErrors()->assertDontSeeText('Email payment link')
        ->call('recordPayment')->assertHasNoErrors()->assertRedirect();

    expect($visit->refresh()->user_id)->toBeNull()->and($visit->final_payment_method)->toBe('cash');
    Notification::assertSentOnDemand(BookingReceipt::class, fn ($receipt, $channels, $recipient) => $recipient->routes['mail'] === $customer->email);
});

test('an invalid or stale payment email cannot change the booking', function () {
    $visit = assistedBalanceWithoutEmail();
    $admin = User::factory()->create()->assignRole('administrator');
    $page = Livewire::actingAs($admin)->test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->call('savePaymentEmail')->assertHasErrors(['paymentEmail' => 'required'])
        ->set('paymentEmail', 'bad-address')->call('savePaymentEmail')->assertHasErrors(['paymentEmail' => 'email']);
    expect($visit->refresh()->details['email'])->toBe('');

    $visit->details = [...$visit->details, 'email' => 'original@example.test'];
    $visit->save();
    $page->set('paymentEmail', 'replacement@example.test')->call('savePaymentEmail')->assertHasErrors('management');
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit->fresh()])
        ->assertDontSeeText('Save email')->set('paymentEmail', 'replacement@example.test')->call('savePaymentEmail')->assertHasErrors('paymentEmail');
    expect($visit->refresh()->details['email'])->toBe('original@example.test');
    Notification::assertNothingSent();
});

test('adding a payment email is restricted to assisted bookings awaiting final payment', function (array $changes) {
    $visit = assistedBalanceWithoutEmail();
    $visit->forceFill($changes)->save();
    Livewire::actingAs(User::factory()->create()->assignRole('administrator'))
        ->test(AdministrationBookingDetails::class, ['booking' => $visit->fresh()])
        ->assertDontSeeText('Save email')->set('paymentEmail', 'sam@example.test')
        ->call('savePaymentEmail')->assertHasErrors('paymentEmail');

    expect($visit->refresh()->details['email'])->toBe('');
    Notification::assertNothingSent();
})->with([
    'self service' => [['job->assisted' => false]],
    'work in progress' => [['stage' => BookingStage::WorkInProgress, 'work_finished_at' => null]],
    'already paid' => [['stage' => BookingStage::Completed, 'final_paid_at' => '2027-01-03 00:01:00', 'final_paid_cents' => 6333, 'final_labour_cents' => 6833, 'final_payment_method' => 'cash']],
]);

test('correcting a guest email revokes the previous link and keeps delivery manual', function () {
    $visit = assistedBalanceWithoutEmail();
    $visit->details = [...$visit->details, 'email' => 'typo@example.test'];
    $visit->save();
    $oldLink = $visit->accessUrl();
    BookingDecision::requestBalance($visit);
    $admin = User::factory()->create()->assignRole('administrator');
    $page = Livewire::actingAs($admin)->test(AdministrationBookingDetails::class, ['booking' => $visit->fresh()])
        ->assertSeeText('Edit email')->call('editPaymentEmail')->assertSet('paymentEmail', 'typo@example.test')
        ->assertDontSeeText('Email payment link')->set('paymentEmail', '  corrected@example.test  ')
        ->call('savePaymentEmail')->assertHasNoErrors()->assertSeeText(['corrected@example.test', 'Email payment link']);

    expect($visit->refresh()->details['email'])->toBe('corrected@example.test')
        ->and($visit->user_id)->toBeNull()->and($visit->activity[0]['actor'])->toBe($admin->name)
        ->and($visit->activity[0]['event'])->toBe('Customer email corrected at final payment');
    Notification::assertSentOnDemandOnce(BookingDecision::class);
    Notification::assertSentOnDemand(BookingDecision::class, function (BookingDecision $mail, array $channels, object $recipient): bool {
        $mail->booking->refresh();

        return ! $mail->shouldSend($recipient, 'mail');
    });
    $page->call('emailPaymentLink')->assertHasNoErrors();
    Notification::assertSentOnDemand(BookingDecision::class, fn ($mail, $channels, $recipient) => $recipient->routes['mail'] === 'corrected@example.test'
        && $mail->toMail($recipient)->actionUrl === $visit->accessUrl());
    auth()->logout();
    $this->followingRedirects()->get($oldLink)->assertOk()->assertDontSeeText('Pay $63.33 online');
    $this->followingRedirects()->get($visit->accessUrl())->assertOk()->assertSeeText('Pay $63.33 online');
});

test('cancelling or saving an unchanged email keeps the current link and blocks payment during editing', function () {
    $visit = balanceVisit();
    $visit->job = [...$visit->job, 'assisted' => true];
    $visit->save();
    $link = $visit->accessUrl();
    $version = $visit->managementVersion();
    Livewire::actingAs(User::factory()->create()->assignRole('administrator'))
        ->test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->set('finalMethod', 'cash')->set('paymentReceived', true)
        ->call('editPaymentEmail')->set('paymentEmail', 'incomplete')->call('savePaymentEmail')->assertHasErrors('paymentEmail')
        ->call('recordPayment')->assertHasErrors('paymentEmail')
        ->call('emailPaymentLink')->assertHasErrors('paymentEmail')
        ->call('cancelPaymentEmail')->assertHasNoErrors()->assertSeeText('Edit email')
        ->call('editPaymentEmail')->call('savePaymentEmail')->assertHasNoErrors();

    expect($visit->refresh()->managementVersion())->toBe($version)->and($visit->accessUrl())->toBe($link);
    Notification::assertNothingSent();
});

test('a payment email correction is unavailable outside assisted guest visits with an unpaid bill', function (array $changes) {
    $visit = balanceVisit();
    $visit->job = [...$visit->job, 'assisted' => true];
    $visit->forceFill($changes)->save();
    $version = $visit->managementVersion();
    Livewire::actingAs(User::factory()->create()->assignRole('administrator'))
        ->test(AdministrationBookingDetails::class, ['booking' => $visit])
        ->assertDontSeeText('Edit email')->call('editPaymentEmail')->assertHasErrors('management')
        ->set('paymentEmail', 'replacement@example.test')->call('savePaymentEmail')->assertHasErrors('paymentEmail');

    expect($visit->refresh()->managementVersion())->toBe($version);
    Notification::assertNothingSent();
})->with([
    'self service' => [['job->assisted' => false]],
    'linked customer' => [fn () => ['user_id' => User::factory()->create()->id]],
    'online checkout' => [['final_checkout_id' => 'cs_test_balance']],
    'paid' => [['stage' => BookingStage::Completed, 'final_paid_at' => '2027-01-03 00:01:00', 'final_paid_cents' => 6333, 'final_labour_cents' => 6833, 'final_payment_method' => 'cash']],
]);

test('a checkout opened during a correction stops an outdated tab saving the address', function () {
    $visit = balanceVisit();
    $visit->job = [...$visit->job, 'assisted' => true];
    $visit->save();
    $email = $visit->details['email'];
    $page = Livewire::actingAs(User::factory()->create()->assignRole('administrator'))
        ->test(AdministrationBookingDetails::class, ['booking' => $visit])->call('editPaymentEmail');

    $visit->final_checkout_id = 'cs_test_balance';
    $visit->save();
    $page->set('paymentEmail', 'replacement@example.test')->call('savePaymentEmail')->assertHasErrors('management');
    expect($visit->refresh()->details['email'])->toBe($email);
    Notification::assertNothingSent();
});

test('a signed PayTo payment completes only its own balance once even if the page is closed', function () {
    $visit = balanceVisit();
    $visit->final_checkout_id = 'cs_test_balance';
    $visit->save();
    $paid = balanceSession($visit, ['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_test']);
    foreach (['amount_total' => 2000, 'currency' => 'usd', 'client_reference_id' => fake()->uuid(), 'id' => 'cs_test_deposit', 'livemode' => true] as $field => $value) {
        balanceEvent(Session::constructFrom([$field => $value] + $paid->toArray()));
    }
    balanceEvent(balanceSession($visit, ['status' => 'complete']));
    expect($visit->refresh()->final_paid_at)->toBeNull();
    Notification::assertNothingSent();
    $this->mock(SessionService::class)->shouldReceive('retrieve')->once()->andReturn(balanceSession($visit, [
        'status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => ['object' => 'payment_intent',
            'latest_charge' => ['object' => 'charge', 'payment_method_details' => ['type' => 'payto']]],
    ]));

    balanceEvent($paid, 'checkout.session.async_payment_succeeded');
    balanceEvent($paid, 'checkout.session.async_payment_succeeded');

    expect($visit->refresh()->stage)->toBe(BookingStage::Completed)->and($visit->final_payment_method)->toBe('payto')
        ->and($visit->final_paid_cents)->toBe(6333)->and($visit->payment_method)->toBe('stripe');
    Notification::assertSentOnDemandOnce(BookingReceipt::class);
});

test('an active checkout must be closed before accepting cash and an old checkout cannot pay twice', function () {
    $visit = balanceVisit();
    $visit->final_checkout_id = 'cs_test_balance';
    $visit->save();
    $admin = User::factory()->create()->assignRole('administrator');
    $stripe = $this->mock(SessionService::class);
    $stripe->shouldReceive('retrieve')->twice()->andReturn(balanceSession($visit, ['status' => 'complete']), balanceSession($visit));
    $stripe->shouldReceive('expire')->once()->andReturn(balanceSession($visit, ['status' => 'expired']));
    $page = Livewire::actingAs($admin)->test(AdministrationBookingDetails::class, ['booking' => $visit->fresh()])
        ->assertDontSeeText('Record final payment')->set('finalMethod', 'cash')->set('paymentReceived', true)
        ->call('recordPayment')->assertHasErrors('management')
        ->call('closeCheckout')->assertHasErrors('management');
    expect($visit->refresh()->final_checkout_id)->toBe('cs_test_balance');
    $page->call('closeCheckout')->assertHasNoErrors();
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $visit->fresh()])
        ->set('finalMethod', 'cash')->set('paymentReceived', true)->call('recordPayment')->assertHasNoErrors();
    balanceEvent(balanceSession($visit, ['status' => 'complete', 'payment_status' => 'paid']));
    expect($visit->refresh()->final_payment_method)->toBe('cash');
    Notification::assertSentOnDemandOnce(BookingReceipt::class);
});

test('a failed or expired checkout leaves the visit and deposit intact', function (string $type, string $status) {
    $visit = balanceVisit();
    $visit->final_checkout_id = 'cs_test_balance';
    $visit->save();

    balanceEvent(balanceSession($visit, ['status' => $status]), $type);

    expect($visit->refresh()->stage)->toBe(BookingStage::AwaitingFinalPayment)
        ->and($visit->status)->toBe('paid')->and($visit->final_checkout_id)->toBeNull()
        ->and($visit->checkout_id)->toBe('cs_test_deposit')->and($visit->final_paid_at)->toBeNull();
    Notification::assertNothingSent();
})->with([['checkout.session.expired', 'expired'], ['checkout.session.async_payment_failed', 'complete']]);

test('the account email takes only the verified customer to their bill and resumes a pending bank approval', function () {
    $customer = User::factory()->create();
    $visit = balanceVisit();
    $visit->user_id = $customer->id;
    $visit->final_checkout_id = 'cs_test_balance';
    $visit->final_checkout_expires_at = now()->addMinutes(30);
    $visit->save();

    BookingDecision::requestBalance($visit);
    $link = route('dashboard', ['bill' => $visit->reference]);
    Notification::assertSentOnDemand(BookingDecision::class, fn ($mail, $channels, $recipient) => $mail->toMail($recipient)->actionUrl === $link);
    $this->get($link)->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get($link)->assertOk()->assertDontSee($visit->customerReference());
    $this->actingAs($customer)->get($link)->assertRedirect(route('booking', ['reference' => $visit->reference]));

    $stripe = $this->mock(SessionService::class);
    $stripe->shouldNotReceive('create');
    $stripe->shouldReceive('retrieve')->twice()->andReturn(balanceSession($visit, [
        'payment_intent' => ['object' => 'payment_intent', 'status' => 'requires_action'],
    ]));
    Livewire::withQueryParams(['reference' => $visit->reference])->test(Booking::class)
        ->assertSeeText('Your bank needs you to approve the payment.')
        ->call('payBalance')->assertDontSee('cs_test_balance_secret_example')->assertDontSeeText('Pay $63.33 online');
});

test('an expired private booking link cannot start a new payment', function () {
    $visit = balanceVisit();
    $this->mock(SessionService::class)->shouldNotReceive('create');
    $this->get($visit->accessUrl())->assertRedirect();
    $page = Livewire::test(Booking::class, ['reference' => $visit->reference])->assertSeeText('Pay $63.33 online');
    $this->travel(25)->hours();
    $page->call('payBalance')->assertForbidden();
});

test('scheduled checks send one owner alert at fifteen minutes and release only the unpaid checkout on expiry', function () {
    $visit = balanceVisit();
    $visit->final_checkout_id = 'cs_test_balance';
    $visit->final_checkout_expires_at = now()->addMinutes(30);
    $visit->save();

    $this->mock(SessionService::class)->shouldReceive('retrieve')->twice()
        ->andReturn(balanceSession($visit), balanceSession($visit, ['status' => 'expired']));
    $check = app(MaintainBookings::class);
    $this->travel(14)->minutes();
    $check();
    Notification::assertNothingSent();
    $this->travel(1)->minute();
    $check();
    expect($visit->refresh()->final_alerted_at->eq(now()))->toBeTrue();
    $check();
    $this->travel(15)->minutes();
    $check();

    Notification::assertSentOnDemandOnce(BookingDecision::class);
    Notification::assertSentOnDemand(BookingDecision::class, fn ($mail, $channels, $recipient) => $mail->forOwner && $recipient->routes['mail'] === 'owner@example.test');
    expect($visit->refresh()->final_checkout_id)->toBeNull()
        ->and($visit->stage)->toBe(BookingStage::AwaitingFinalPayment)->and(BookingBalance::amount($visit))->toBe(6333);
});

test('a queued balance alert is only delivered for the same outstanding checkout', function (array $changes, bool $deliver) {
    $visit = balanceVisit();
    $visit->final_checkout_id = 'cs_test_balance';
    $visit->final_checkout_expires_at = now()->addMinutes(15);
    $visit->save();
    $this->mock(SessionService::class)->shouldReceive('retrieve')->once()->andReturn(balanceSession($visit));
    app(MaintainBookings::class)();

    $visit->forceFill($changes)->save();

    Notification::assertSentOnDemand(BookingDecision::class, function (BookingDecision $mail, array $channels, object $recipient) use ($deliver): bool {
        $mail->booking->refresh();

        return $mail->shouldSend($recipient, 'mail') === $deliver;
    });
})->with([
    'still pending' => [[], true],
    'checkout closed' => [['final_checkout_id' => null], false],
    'new attempt' => [['final_checkout_id' => 'cs_test_retry'], false],
    'paid online' => [['stage' => BookingStage::Completed, 'final_paid_at' => '2027-01-03 00:01:00', 'final_paid_cents' => 6333], false],
]);

test('no payment link can be sent for a missing email or a balance already covered by the deposit', function (bool $covered) {
    $visit = balanceVisit();
    if ($covered) {
        $visit->labour = 20;
        $visit->travel_fee = 0;
    } else {
        $visit->details = ['email' => ''] + $visit->details;
    }
    $visit->save();
    Livewire::actingAs(User::factory()->create()->assignRole('administrator'))
        ->test(AdministrationBookingDetails::class, ['booking' => $visit->fresh()])
        ->assertDontSeeText('Email payment link')->call('emailPaymentLink')->assertHasErrors('management');
    Notification::assertNothingSent();
})->with([true, false]);

test('a bank timeout reported by webhook replaces the pending message and lets the customer retry safely', function () {
    $visit = balanceVisit();
    $visit->final_checkout_id = 'cs_test_balance';
    $visit->final_checkout_expires_at = now()->addMinutes(30);
    $visit->save();
    $this->get($visit->accessUrl())->assertRedirect();
    $stripe = $this->mock(SessionService::class);
    $stripe->shouldReceive('retrieve')->twice()->andReturn(
        balanceSession($visit, ['status' => 'complete']),
        balanceSession($visit, ['status' => 'complete', 'payment_intent' => [
            'object' => 'payment_intent', 'status' => 'requires_payment_method',
            'last_payment_error' => ['code' => 'payment_method_provider_timeout'],
        ]])
    );
    $page = Livewire::test(Booking::class, ['reference' => $visit->reference])
        ->assertSeeText('Your payment is being processed.');
    balanceEvent(balanceSession($visit, ['status' => 'complete', 'payment_intent' => 'pi_test']), 'checkout.session.async_payment_failed');
    $page->call('refreshBalance', true)->assertDontSeeText('Your payment is being processed.')
        ->assertSeeText('The payment approval timed out.')->assertSeeText('Pay $63.33 online');

    $stripe->shouldReceive('create')->once()->andReturn(balanceSession($visit, ['id' => 'cs_test_retry']));
    $page->call('payBalance')->assertHasNoErrors()->assertDontSeeText('The payment approval timed out.');
    balanceEvent(balanceSession($visit, ['status' => 'expired']), 'checkout.session.expired');
    expect($visit->refresh()->final_checkout_id)->toBe('cs_test_retry');
    Notification::assertNothingSent();
});
