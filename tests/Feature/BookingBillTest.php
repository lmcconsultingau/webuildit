<?php

use App\Actions\BookingBill;
use App\Livewire\AdministrationBookingDetails;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\User;
use App\Notifications\BookingReceipt;
use Database\Seeders\AdministrationSeeder;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2027-01-03 00:00:00 UTC');
    $this->seed(AdministrationSeeder::class);
    $this->actingAs(User::factory()->create()->assignRole('administrator'));
});

/** @param array<string, mixed> $attributes */
function finishedVisit(array $attributes = []): BookingRequest
{
    return BookingRequest::factory()->create($attributes + [
        'starts_at' => now()->subHours(2), 'minutes' => 90, 'labour' => 85, 'travel_fee' => 15,
        'status' => 'paid', 'payment_method' => 'stripe', 'stage' => BookingStage::AwaitingFinalPayment,
        'work_finished_at' => now(), 'worked_seconds' => 4200,
    ])->refresh();
}

test('the bill uses the minimum then completed minutes up to the approved limit', function (int $seconds, int $extra, int $expected) {
    $booking = finishedVisit(['worked_seconds' => $seconds, 'extra_minutes' => $extra, 'travel_fee' => 0]);

    expect(BookingBill::for($booking)?->labourCents)->toBe($expected);
})->with([
    'under one hour' => [38, 20, 6000],
    'one hour and an incomplete minute' => [3659, 0, 6000],
    'round once to the nearest cent' => [3720, 0, 6167],
    'unapproved time' => [6000, 0, 8500],
    'approved extra minutes worked' => [6000, 20, 9333],
]);

test('the agreed labour price caps the booked time and only approved work beyond it costs extra', function (int $minutes, int $approvedExtra, int $expected) {
    $booking = finishedVisit(['labour' => 75, 'worked_seconds' => $minutes * 60, 'extra_minutes' => $approvedExtra]);

    expect(BookingBill::for($booking)?->labourCents)->toBe($expected);
})->with([
    'first hour minimum' => [45, 0, 6000],
    'price reached before time runs out' => [78, 0, 7500],
    'remaining booked time is absorbed' => [85, 0, 7500],
    'approved extension unused' => [90, 10, 7500],
    'no extension approved' => [100, 0, 7500],
    'only ten extra minutes worked' => [100, 20, 8333],
    'only ten extra minutes approved' => [110, 10, 8333],
]);

test('a custom premium is charged once in the first hour and approved extra time stays at the standard rate', function (int $minutes, int $approvedExtra, int $expected) {
    $booking = finishedVisit(['labour' => 100, 'worked_seconds' => $minutes * 60, 'extra_minutes' => $approvedExtra]);

    expect(BookingBill::for($booking)?->labourCents)->toBe($expected);
})->with([
    'under one hour' => [45, 0, 7500],
    'first hour' => [60, 0, 7500],
    'early finish' => [75, 0, 8750],
    'full booking' => [90, 0, 10000],
    'unapproved extension' => [105, 0, 10000],
    'approved extension' => [105, 15, 11250],
]);

test('the final payment adds travel once and deducts the deposit after a capped visit and extension', function () {
    $booking = finishedVisit(['labour' => 75, 'worked_seconds' => 6000, 'extra_minutes' => 10]);

    Livewire::test(AdministrationBookingDetails::class, ['booking' => $booking])
        ->assertSeeTextInOrder(['Labour', '$83.33', 'Travel', '$15', 'Final total', '$98.33', 'Deposit paid', '−$20', 'Balance due', '$78.33'])
        ->set('finalMethod', 'cash')->set('paymentReceived', true)->call('recordPayment')->assertHasNoErrors();

    expect($booking->refresh()->final_labour_cents)->toBe(8333)
        ->and($booking->final_paid_cents)->toBe(7833);
});

test('the selected payment method completes a visit and preserves the deposit and estimate', function (string $value, string $label) {
    $booking = finishedVisit();
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $booking])
        ->assertSeeTextInOrder(['Final total', '$83.33', 'Deposit paid', '−$20', 'Balance due', '$63.33', 'Cash (preferred)'])
        ->set('finalMethod', $value)->set('paymentReceived', true)->call('recordPayment')
        ->assertHasNoErrors()->assertRedirect(route('administration.bookings.show', $booking));

    expect($booking->refresh()->stage)->toBe(BookingStage::Completed)
        ->and($booking->labour)->toBe(85)
        ->and($booking->payment_method)->toBe('stripe')
        ->and($booking->final_labour_cents)->toBe(6833)
        ->and($booking->final_paid_cents)->toBe(6333)
        ->and($booking->final_payment_method)->toBe($value)
        ->and($booking->final_paid_at->eq(now()))->toBeTrue()
        ->and($booking->activity)->toHaveCount(1);
    expect(BookingRequest::needsAttention('payments')->exists())->toBeFalse();
    $this->get(route('administration.bookings.show', $booking))->assertOk()
        ->assertSeeTextInOrder(['Final payment ('.$label.')', '−$63.33', 'Balance due', '$0', 'Paid in full'])
        ->assertDontSeeText(['Complete booking', 'Estimated total']);
})->with(['cash' => ['cash', 'Cash'], 'PayID' => ['payid', 'PayID'], 'card' => ['card', 'Card'],
    'Apple Pay' => ['apple_pay', 'Apple Pay'], 'Google Pay' => ['google_pay', 'Google Pay']]);

test('a custom estimate uses the same time based bill for the customer and administration', function () {
    Notification::fake();
    config(['app.business_abn' => null]);
    $user = User::factory()->create();
    $booking = finishedVisit(['user_id' => $user->id, 'labour' => 75]);
    $admin = auth()->user();
    $url = route('booking', ['reference' => $booking->reference]);
    $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSeeText(['Final total', '$83.33', 'Balance due', '$63.33', 'View final bill']);
    $this->get($url)->assertOk()->assertSeeTextInOrder(['Final total', '$83.33', 'Balance due', '$63.33'])->assertDontSeeText('Estimated total');
    Livewire::actingAs($admin)->test(AdministrationBookingDetails::class, ['booking' => $booking])
        ->assertSeeTextInOrder(['Labour', '$68.33', 'Travel', '$15', 'Final total', '$83.33', 'Balance due', '$63.33'])
        ->assertDontSeeText('Check the labour charge')
        ->set('finalLabour', '75')->call('confirmLabour')->assertHasErrors('management')
        ->set('finalMethod', 'cash')->set('paymentReceived', true)->call('recordPayment')->assertHasNoErrors();

    expect($booking->refresh()->labour)->toBe(75)->and($booking->final_labour_cents)->toBe(6833);
    $this->actingAs($user)->get($url)->assertOk()->assertSeeTextInOrder(['Final payment (Cash)', '−$63.33', 'Balance due', '$0']);
    $this->get(route('dashboard'))->assertOk()->assertSeeText(['Booking history', 'Paid in full', 'View receipt', 'Book again']);
    Notification::assertSentOnDemand(BookingReceipt::class, function (BookingReceipt $receipt, array $channels, object $recipient): bool {
        expect((string) $receipt->toMail($recipient)->render())->toContain(route('dashboard'))->not->toContain('ABN');

        return true;
    });
});

test('a stale tab cannot replace a recorded payment and confirmation is required for the selected method', function () {
    Notification::fake();
    $booking = finishedVisit();
    $stale = Livewire::test(AdministrationBookingDetails::class, ['booking' => $booking]);
    $form = Livewire::test(AdministrationBookingDetails::class, ['booking' => $booking])
        ->set('finalMethod', 'other')->set('paymentReceived', true)->call('recordPayment')->assertHasErrors('finalMethod')
        ->set('finalMethod', 'card')->call('recordPayment')->assertHasErrors('paymentReceived');
    expect($booking->refresh()->final_paid_at)->toBeNull();
    $form->set('paymentReceived', true)->call('recordPayment')->assertHasNoErrors();
    $stale->set('finalMethod', 'cash')->set('paymentReceived', true)->call('recordPayment')->assertHasErrors('management');
    expect($booking->refresh()->final_payment_method)->toBe('card')->and($booking->activity)->toHaveCount(1);
    Notification::assertSentOnDemandOnce(BookingReceipt::class);
});

test('a completed visit emails the final receipt and allows a copy without recording another payment', function () {
    Notification::fake();
    config(['app.business_abn' => '00 000 000 000']);
    $booking = finishedVisit();
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $booking])
        ->assertDontSeeText(['Print receipt', 'Resend receipt'])->call('resendReceipt')->assertHasErrors('receipt');
    Notification::assertNothingSent();

    Livewire::test(AdministrationBookingDetails::class, ['booking' => $booking])
        ->set('finalMethod', 'apple_pay')->set('paymentReceived', true)->call('recordPayment')->assertHasNoErrors();
    $booking->refresh();
    Notification::assertSentOnDemandOnce(BookingReceipt::class);
    Notification::assertSentOnDemand(BookingReceipt::class, function (BookingReceipt $receipt, array $channels, object $recipient) use ($booking): bool {
        $mail = $receipt->toMail($recipient);
        expect($mail->subject)->toContain($booking->customerReference());
        expect((string) $mail->render())->toContain('We Build It', 'ABN 00 000 000 000', 'Flatpack assembly', '3 January 2027',
            '$68.33', '$15', '$83.33', '$20', 'Apple Pay', '$63.33', 'Paid in full')
            ->not->toContain('Estimated total', 'accessNotes');

        return $recipient->routes['mail'] === $booking->details['email'] && $receipt->shouldSend($recipient, 'mail');
    });
    $this->travel(5)->minutes();
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $booking])
        ->assertSeeText(['Print receipt', 'Resend receipt', 'ABN 00 000 000 000'])->call('resendReceipt')->assertHasNoErrors()->assertRedirect();
    Notification::assertSentOnDemandTimes(BookingReceipt::class, 2);
    expect($booking->refresh()->final_paid_cents)->toBe(6333)
        ->and($booking->final_paid_at->toDateTimeString())->toBe('2027-01-03 00:00:00')
        ->and($booking->activity[1]['event'])->toBe('Receipt requested again');
    auth()->logout();
    $this->get($booking->accessUrl())->assertRedirect();
    $this->get(route('bookings.show', $booking->reference))->assertOk()
        ->assertSee('id="print-receipt"', false)->assertSeeText('Print receipt');
});

test('a queued receipt is withheld if the email changes or the payment is refunded', function () {
    Notification::fake();
    $booking = finishedVisit();
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $booking])
        ->set('finalMethod', 'cash')->set('paymentReceived', true)->call('recordPayment')->assertHasNoErrors();

    Notification::assertSentOnDemand(BookingReceipt::class, function (BookingReceipt $receipt, array $channels, object $recipient): bool {
        $details = $receipt->booking->details;
        $receipt->booking->details = [...$details, 'email' => 'corrected@example.test'];
        expect($receipt->shouldSend($recipient, 'mail'))->toBeFalse();
        $receipt->booking->details = $details;
        $receipt->booking->refund_status = 'refunded';

        return ! $receipt->shouldSend($recipient, 'mail');
    });
});

test('a cash booking without email has a printable receipt and cannot send a copy', function () {
    Notification::fake();
    $booking = finishedVisit(['payment_method' => 'cash', 'details' => [
        'firstName' => 'Sam', 'lastName' => 'Taylor', 'mobile' => '+61491570006', 'email' => '',
    ]]);
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $booking])
        ->set('finalMethod', 'cash')->set('paymentReceived', true)->call('recordPayment')->assertHasNoErrors();

    Livewire::test(AdministrationBookingDetails::class, ['booking' => $booking->fresh()])
        ->assertSeeText('Print receipt')->assertDontSeeText('Resend receipt')
        ->assertSee('id="print-receipt"', false)->call('resendReceipt')->assertHasErrors('receipt');
    Notification::assertNothingSent();
});

test('an unfinished visit or changed deposit cannot be completed with a direct action', function (array $attributes) {
    $booking = finishedVisit($attributes);
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $booking])
        ->assertDontSeeText('Record final payment')
        ->set('finalMethod', 'cash')->set('paymentReceived', true)->call('recordPayment')->assertHasErrors('management');
    expect($booking->refresh()->final_paid_at)->toBeNull();
})->with([
    'work running' => [['stage' => BookingStage::WorkInProgress, 'work_finished_at' => null]],
    'refund' => [['refund_amount' => 20, 'refund_status' => 'pending']],
    'travel missing' => [['travel_fee' => null]],
    'deposit pending' => [['status' => 'pending']],
]);

test('a job without recorded time requires a labour decision before recording money', function () {
    $booking = finishedVisit(['labour' => 75, 'work_finished_at' => null, 'worked_seconds' => 0]);
    $form = Livewire::test(AdministrationBookingDetails::class, ['booking' => $booking])
        ->assertSeeText(['$75', 'Check the labour charge'])->assertDontSeeText('Complete booking')
        ->set('finalMethod', 'cash')->set('paymentReceived', true)->call('recordPayment')->assertHasErrors('management')
        ->set('finalLabour', '1.001')->call('confirmLabour')->assertHasErrors('finalLabour')
        ->set('finalLabour', '4')->call('confirmLabour')->assertHasErrors('finalLabour')
        ->set('finalLabour', '75.01')->call('confirmLabour')->assertHasErrors('finalLabour')
        ->set('finalLabour', '65.5')->call('confirmLabour')->assertHasNoErrors()->assertSeeText(['$65.50', '$60.50']);
    $page = HTMLDocument::createFromString($form->html(), LIBXML_NOERROR);
    $summary = $page->querySelector('[role="group"][tabindex="-1"][aria-describedby]');
    expect($page->getElementById($summary->getAttribute('aria-describedby'))->textContent)->toContain('Final total', '$80.50', 'Balance due', '$60.50');

    expect($booking->refresh()->final_labour_cents)->toBe(6550)->and($booking->final_paid_at)->toBeNull();
    $form->set('finalLabour', '80')->call('confirmLabour')->assertHasErrors('management');
});

test('a visit with no timer history needs review and a fully covered bill needs no second payment', function () {
    Notification::fake();
    $booking = finishedVisit(['work_finished_at' => null, 'worked_seconds' => 0, 'travel_fee' => 0]);
    Livewire::test(AdministrationBookingDetails::class, ['booking' => $booking])
        ->assertSeeText('There’s no recorded finish time')->assertDontSeeText('Complete booking')
        ->set('finalLabour', '20')->call('confirmLabour')->assertHasNoErrors()
        ->assertSeeText('The deposit covers the full bill.')->set('paymentReceived', true)->call('recordPayment')->assertHasNoErrors();
    expect($booking->refresh()->final_paid_cents)->toBe(0)->and($booking->final_payment_method)->toBeNull()
        ->and($booking->stage)->toBe(BookingStage::Completed);
    Notification::assertSentOnDemand(BookingReceipt::class, function (BookingReceipt $receipt, array $channels, object $recipient): bool {
        expect((string) $receipt->toMail($recipient)->render())->toContain('Paid in full', '$20')->not->toContain('Final payment');

        return true;
    });
});
