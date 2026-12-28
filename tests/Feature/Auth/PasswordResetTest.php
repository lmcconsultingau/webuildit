<?php

use App\Models\User;
use App\Notifications\AccountSecurityChanged;
use Dom\HTMLDocument;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Features;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::resetPasswords());
});

test('customers can reach password recovery from login and return to it', function () {
    $this->get(route('login'))->assertOk()->assertSee(route('password.request'));
    $this->get(route('password.request'))->assertOk()
        ->assertSeeTextInOrder(['Email address', 'Send reset link', 'Back to log in'])
        ->assertSee(route('login'));
});

test('password recovery shows the same confirmation for registered, repeated and unknown addresses', function () {
    Notification::fake();

    $user = User::factory()->create();
    $message = 'If an account exists with this email address, we’ll send you a password reset link.';

    foreach ([$user->email, $user->email, 'unknown@example.com'] as $email) {
        $this->from(route('password.request'))->post(route('password.email'), ['email' => $email])
            ->assertRedirect(route('password.request'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', $message);

        $this->withCookie(config('session.cookie'), session()->getId())
            ->get(route('password.request'))->assertOk()->assertSeeText($message)
            ->assertDontSee($email);
    }

    Notification::assertSentTo($user, ResetPassword::class);
    Notification::assertCount(1);
});

test('password recovery returns the same JSON status and message for every valid address', function () {
    Notification::fake();
    $user = User::factory()->create();

    foreach ([$user->email, $user->email, 'unknown@example.com'] as $email) {
        $this->postJson(route('password.email'), ['email' => $email])
            ->assertOk()
            ->assertExactJson(['message' => 'If an account exists with this email address, we’ll send you a password reset link.']);
    }

    Notification::assertSentTo($user, ResetPassword::class);
    Notification::assertCount(1);
});

test('customers can correct the email address after a validation error', function () {
    Notification::fake();

    $this->from(route('password.request'))->post(route('password.email'), ['email' => 'missing-domain@'])
        ->assertRedirect(route('password.request'))->assertSessionHasErrors('email');

    $this->withCookie(config('session.cookie'), session()->getId())
        ->get(route('password.request'))->assertOk()
        ->assertSee('missing-domain@')->assertSeeText(__('validation.email', ['attribute' => 'email']));
    Notification::assertNothingSent();
});

test('reset password screen can be rendered', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.request'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
        $this->get($notification->toMail($user)->actionUrl)
            ->assertOk()
            ->assertSee('value="'.$user->email.'"', false)
            ->assertSee('value="'.$notification->token.'"', false)
            ->assertSeeTextInOrder(['Email address', 'New password', 'Confirm new password', 'Reset password'])
            ->assertSee(route('password.request'));

        return true;
    });
});

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.request'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
        $response = $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', __('passwords.reset'))
            ->assertRedirect(route('login', absolute: false));

        expect(Hash::check('new-password', $user->refresh()->password))->toBeTrue();
        Notification::assertSentTo($user, AccountSecurityChanged::class, fn (AccountSecurityChanged $notice): bool => $notice->change === 'password');

        return true;
    });
});

test('customers can correct a mismatched confirmation without reusing either password field', function () {
    $user = User::factory()->create();
    $token = Password::createToken($user);
    $url = route('password.reset', ['token' => $token]);

    $this->from($url)->post(route('password.update'), [
        'token' => $token,
        'email' => $user->email,
        'password' => 'my-new-password',
        'password_confirmation' => 'different-password',
    ])->assertRedirect($url)->assertSessionHasErrors('password');

    $response = $this->withCookie(config('session.cookie'), session()->getId())
        ->get($url)->assertOk()
        ->assertSeeText(__('validation.confirmed', ['attribute' => 'password']))
        ->assertSee($user->email)
        ->assertDontSee('my-new-password')->assertDontSee('different-password');

    $page = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
    $password = $page->querySelector('input[name="password"]');
    $descriptions = collect(explode(' ', $password->getAttribute('aria-describedby')))
        ->map(fn (string $id): string => trim($page->getElementById($id)->textContent));

    expect($descriptions->all())->toContain('Use at least 8 characters.', __('validation.confirmed', ['attribute' => 'password']));
});

test('expired links and incorrect email addresses offer the same way to request a fresh link', function () {
    $user = User::factory()->create();
    $originalPassword = $user->password;
    $token = Password::createToken($user);
    $url = route('password.reset', ['token' => $token, 'email' => $user->email]);
    $message = 'This link is invalid, has expired or doesn’t match the email address.';
    $this->travel(61)->minutes();

    foreach ([$user->email, 'unknown@example.com'] as $email) {
        $data = [
            'token' => $token,
            'email' => $email,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ];

        $this->from($url)->post(route('password.update'), $data)
            ->assertRedirect($url)->assertSessionHasErrors(['email' => $message]);

        $response = $this->withCookie(config('session.cookie'), session()->getId())
            ->get($url)->assertOk()
            ->assertSeeText($message)->assertSee($email)
            ->assertSeeText('Request a new reset link')->assertSee(route('password.request'));

        $page = HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR);
        $emailField = $page->querySelector('input[name="email"]');
        $error = $page->getElementById($emailField->getAttribute('aria-describedby'));
        expect(trim($error->textContent))->toBe($message);

        $this->postJson(route('password.update'), $data)
            ->assertUnprocessable()->assertJsonPath('errors.email.0', $message);
    }

    expect($user->refresh()->password)->toBe($originalPassword);
});
