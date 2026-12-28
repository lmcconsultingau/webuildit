<?php

use App\Actions\EnquiryAccess;
use App\Actions\QuoteAccess;
use App\Livewire\Booking;
use App\Livewire\Contact;
use App\Livewire\Quote;
use App\Livewire\Settings\DeleteUserForm;
use App\Livewire\Settings\Profile;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\Enquiry;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Notifications\BookingAccessLink;
use App\Notifications\ProfileEmailChange;
use Dom\HTMLDocument;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function profileConfirmationLink(string $email): string
{
    $link = null;
    Notification::assertSentOnDemand(ProfileEmailChange::class, function (ProfileEmailChange $notice, array $channels, object $recipient) use ($email, &$link): bool {
        if ($recipient->routes['mail'] !== $email) {
            return false;
        }

        $link = $notice->verificationUrl;

        return filled($link);
    });

    return $link;
}

test('profile page is displayed', function () {
    $this->actingAs(User::factory()->create());

    $this->get('/settings/profile')->assertOk()
        ->assertSee(route('dashboard'))
        ->assertSee(route('security.edit'))
        ->assertSeeTextInOrder(['Personal details', 'First name', 'Last name', 'Email address', 'Mobile number', 'Save changes', 'Delete account'])
        ->assertDontSee('/settings/appearance');
    $this->get('/settings/appearance')->assertNotFound();
});

test('profile information can be updated without changing existing requests', function () {
    $user = User::factory()->create(['name' => 'Mary Jane Jones', 'first_name' => 'Mary Jane', 'last_name' => 'Jones']);
    $this->actingAs($user);
    $records = collect([BookingRequest::class, QuoteRequest::class, Enquiry::class])
        ->map(fn (string $model) => $model::factory()->create(['user_id' => $user->id]));

    Livewire::test(Profile::class)
        ->assertSet('first_name', 'Mary Jane')
        ->set('first_name', 'Test')
        ->set('last_name', 'User')
        ->set('mobile', '0491 570 123')
        ->call('updateProfileInformation')
        ->assertHasNoErrors();

    $user->refresh();
    expect($user->name)->toBe('Test User')
        ->and($user->first_name)->toBe('Test')
        ->and($user->last_name)->toBe('User')
        ->and($user->mobile)->toBe('+61491570123')
        ->and($user->getRawOriginal('mobile'))->not->toContain('491570123');

    foreach ($records as $record) {
        expect($record->fresh()->details)->toBe($record->details);
    }

    foreach ([Booking::class, Quote::class, Contact::class] as $form) {
        Livewire::test($form)
            ->assertSet('details.firstName', 'Test')
            ->assertSet('details.lastName', 'User')
            ->assertSet('details.email', $user->email)
            ->assertSet('details.mobile', $user->mobile)
            ->set('details.mobile', '0491570006')
            ->assertSet('details.mobile', '0491570006');
    }

    Livewire::test(Profile::class)->set('mobile', '123')->call('updateProfileInformation')
        ->assertHasErrors('mobile')->set('mobile', '')->call('updateProfileInformation')->assertHasNoErrors();
    expect($user->refresh()->mobile)->toBeNull();
});

test('personal details fields describe their own errors when several changes are invalid', function () {
    Notification::fake();
    $this->actingAs(User::factory()->create());

    $profile = Livewire::test(Profile::class)
        ->set('first_name', ' ')
        ->set('last_name', ' ')
        ->set('email', 'invalid')
        ->set('mobile', '123')
        ->set('current_password', 'wrong')
        ->call('updateProfileInformation')
        ->assertHasErrors(['first_name', 'last_name', 'email', 'mobile', 'current_password']);

    $page = HTMLDocument::createFromString($profile->html(), LIBXML_NOERROR);
    foreach ([
        'first_name' => __('validation.required', ['attribute' => 'first name']),
        'last_name' => __('validation.required', ['attribute' => 'last name']),
        'email' => __('validation.email', ['attribute' => 'email']),
        'mobile' => 'Enter an Australian mobile number starting with 04 or +614.',
        'current_password' => __('validation.current_password'),
    ] as $name => $message) {
        $field = $page->querySelector('input[name="'.$name.'"]');
        $error = $page->getElementById($field->getAttribute('aria-describedby'));
        expect(trim($error->textContent))->toBe($message);
    }

    Notification::assertNothingSent();
});

test('email is stored in lowercase so the user can still log in after confirming the new address', function () {
    Notification::fake();
    $user = User::factory()->create();
    $oldEmail = $user->email;
    $this->actingAs($user);

    Livewire::test(Profile::class)
        ->set('email', 'Test@Example.com')
        ->set('current_password', 'password')
        ->call('updateProfileInformation')
        ->assertHasNoErrors()
        ->assertSet('current_password', '')
        ->assertSeeText('test@example.com');

    expect($user->refresh()->email)->toBe($oldEmail)
        ->and($user->hasVerifiedEmail())->toBeTrue();
    Notification::assertCount(1);
    $link = profileConfirmationLink('test@example.com');

    $this->get($link)->assertRedirect(route('profile.edit'))->assertSessionHas('profile.saved');
    expect($user->refresh()->email)->toBe('test@example.com')
        ->and($user->pendingEmail())->toBeNull()
        ->and($user->hasVerifiedEmail())->toBeTrue();
    Notification::assertSentOnDemand(ProfileEmailChange::class, fn (ProfileEmailChange $notice, array $channels, object $recipient): bool => $recipient->routes['mail'] === $oldEmail && $notice->verificationUrl === null);
    $this->get($link)->assertSessionHas('profile.error');

    $this->post(route('logout'));
    $this->post(route('login.store'), ['email' => 'Test@Example.com', 'password' => 'password']);
    $this->assertAuthenticatedAs($user);
});

test('email changes require the current password', function (string $password) {
    Notification::fake();
    $this->actingAs($user = User::factory()->create());
    Livewire::test(Profile::class)->set('email', 'new@example.com')
        ->set('current_password', $password)->call('updateProfileInformation')
        ->assertHasErrors('current_password')->assertSet('current_password', '');
    Notification::assertNothingSent();
    expect($user->refresh()->pendingEmail())->toBeNull();
})->with(['', 'wrong']);

test('confirmation is bound to the signed in customer and only the latest unexpired request works', function () {
    Notification::fake();
    $this->actingAs($user = User::factory()->create());
    $original = $user->email;
    $profile = Livewire::test(Profile::class);
    foreach (['first@example.com', 'second@example.com'] as $email) {
        $profile->set('email', $email)->set('current_password', 'password')
            ->call('updateProfileInformation')->assertHasNoErrors();
    }
    $link = profileConfirmationLink('second@example.com');
    $this->get(profileConfirmationLink('first@example.com'))->assertSessionHas('profile.error');
    $this->actingAs(User::factory()->create())->get($link)->assertForbidden();
    $this->actingAs($user)->get($link.'&extra=1')->assertSessionHas('profile.error');
    $this->travel(61)->minutes();
    $this->get($link)->assertSessionHas('profile.error');
    expect($user->refresh()->email)->toBe($original)->and($user->pendingEmail())->toBeNull();
});

test('a cancelled email change cannot be confirmed', function () {
    Notification::fake();
    $this->actingAs($user = User::factory()->create());
    $original = $user->email;
    Livewire::test(Profile::class)->set('email', 'cancel@example.com')
        ->set('current_password', 'password')->call('updateProfileInformation')
        ->call('cancelEmailChange')->assertHasNoErrors();
    $this->get(profileConfirmationLink('cancel@example.com'))->assertSessionHas('profile.error');
    expect($user->refresh()->email)->toBe($original);
});

test('email must be unique regardless of case', function () {
    User::factory()->create(['email' => 'taken@example.com']);
    $this->actingAs(User::factory()->create());

    Livewire::test(Profile::class)
        ->set('email', 'Taken@Example.com')->set('current_password', 'password')
        ->call('updateProfileInformation')->assertHasErrors(['email']);
});

test('email verification status is unchanged when email address is unchanged', function () {
    $this->actingAs($user = User::factory()->create());
    $verified = $user->email_verified_at;

    Livewire::test(Profile::class)->set('first_name', 'Test')
        ->call('updateProfileInformation')->assertHasNoErrors();

    expect($user->refresh()->email_verified_at->equalTo($verified))->toBeTrue();
});

test('unverified users can request another link or delete their account', function () {
    Notification::fake();
    $this->actingAs($user = User::factory()->unverified()->create());
    Livewire::test(Profile::class)->assertSeeText('Delete account')->call('resendVerificationNotification');
    Notification::assertSentTo($user, VerifyEmail::class);
    Livewire::test(DeleteUserForm::class)->set('password', 'password')->call('deleteUser')->assertRedirect('/');
    expect($user->fresh())->toBeNull();
});

test('user can delete their account and still use private quote and enquiry links', function () {
    Notification::fake();
    $this->actingAs($user = User::factory()->create());
    $visit = BookingRequest::factory()->create(['user_id' => $user->id, 'stage' => BookingStage::Completed, 'final_paid_at' => now()]);
    $quote = QuoteRequest::factory()->create(['user_id' => $user->id, 'verified_at' => now()])->refresh();
    $enquiry = Enquiry::factory()->create(['user_id' => $user->id, 'verified_at' => now()])->refresh();
    $quoteUrl = $quote->accessUrl();
    $enquiryUrl = $enquiry->accessUrl();

    Livewire::test(DeleteUserForm::class)->set('password', 'password')
        ->call('deleteUser')->assertHasNoErrors()->assertRedirect('/');

    expect($user->fresh())->toBeNull();
    $this->assertGuest();
    Notification::assertNothingSent();
    foreach ([$visit, $quote, $enquiry] as $record) {
        expect($record->refresh()->user_id)->toBeNull();
    }
    expect(QuoteAccess::allowed($quote))->toBeFalse()->and(EnquiryAccess::allowed($enquiry))->toBeFalse();
    $this->get($quoteUrl)->assertRedirect(route('quotes.show', $quote->reference));
    $this->get($enquiryUrl)->assertRedirect(route('enquiries.show', $enquiry->reference));
    expect(QuoteAccess::allowed($quote))->toBeTrue()->and(EnquiryAccess::allowed($enquiry))->toBeTrue();
});

test('deletion leaves open visits and transactions unchanged and emails the booking address', function (array $attributes) {
    Notification::fake();
    $this->actingAs($user = User::factory()->create());
    $visit = BookingRequest::factory()->create(['user_id' => $user->id] + $attributes)->refresh();
    BookingRequest::factory()->create(['user_id' => User::factory()->create()->id]);
    $original = $visit->getAttributes();
    Livewire::test(DeleteUserForm::class)->assertSeeText('Your visits stay booked.')
        ->set('password', 'password')->call('deleteUser')->assertRedirect('/');
    $this->assertGuest();
    expect($user->fresh())->toBeNull()
        ->and($visit->refresh()->getAttributes())->toBe(array_replace($original, ['user_id' => null]));
    Notification::assertCount(1);
    Notification::assertSentOnDemand(BookingAccessLink::class, fn (BookingAccessLink $link, array $channels, object $recipient): bool => $link->booking->is($visit) && $recipient->routes['mail'] === $visit->details['email']);
})->with([
    'visit' => [['status' => 'paid']],
    'review' => [['status' => 'requested']],
    'payment' => [['stage' => BookingStage::PaymentProcessing, 'status' => 'pending', 'payment_due_at' => now()->addMinutes(10), 'checkout_id' => 'cs_test_existing']],
    'refund' => [['stage' => BookingStage::Cancelled, 'refund_amount' => 20, 'refund_status' => 'pending']],
    'failed refund' => [['stage' => BookingStage::Cancelled, 'refund_amount' => 10, 'refund_status' => 'failed']],
    'refund under review' => [['stage' => BookingStage::Cancelled, 'refund_amount' => 10, 'refund_status' => 'review']],
]);

test('a failed booking link handoff leaves the profile and visit connected', function () {
    $this->actingAs($user = User::factory()->create());
    $visit = BookingRequest::factory()->create(['user_id' => $user->id]);
    config(['queue.default' => 'database']);
    Exceptions::fake();
    Event::listen(JobQueueing::class, fn () => throw new RuntimeException('Queue unavailable'));
    Livewire::test(DeleteUserForm::class)->set('password', 'password')->call('deleteUser')->assertHasErrors('password');
    Exceptions::assertReported(RuntimeException::class);
    $this->assertAuthenticatedAs($user);
    expect($user->fresh())->not->toBeNull()->and($visit->refresh()->user_id)->toBe($user->id);
});

test('correct password must be provided to delete account', function () {
    $this->actingAs($user = User::factory()->create());
    $dialog = Livewire::test(DeleteUserForm::class)
        ->set('password', 'wrong-password')->call('deleteUser')
        ->assertHasErrors(['password'])->assertSet('password', '');

    $page = HTMLDocument::createFromString($dialog->html(), LIBXML_NOERROR);
    $password = $page->querySelector('input[name="password"]');
    $error = $page->getElementById($password->getAttribute('aria-describedby'));
    expect(trim($error->textContent))->toBe(__('validation.current_password'));

    $dialog->call('clearPasswordError')->assertHasNoErrors();
    expect($user->fresh())->not->toBeNull();
});
