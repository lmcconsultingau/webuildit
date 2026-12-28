<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Features;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
});

test('two factor challenge redirects to login when not authenticated', function () {
    $response = $this->get(route('two-factor.login'));

    $response->assertRedirect(route('login'));
});

test('two factor challenge can be rendered', function () {
    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $user = User::factory()->withTwoFactor()->create();

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect(route('two-factor.login'));

    $this->withCookie(config('session.cookie'), session()->getId())
        ->get(route('two-factor.login'))->assertOk()
        ->assertSee(route('two-factor.login.store'))
        ->assertSeeText('Authenticator code')
        ->assertSeeText('Use a recovery code');

    $this->assertGuest();
});

test('an invalid code returns the customer to the challenge with the relevant error', function (string $field, string $value, string $errorId, string $message) {
    $user = User::factory()->withTwoFactor()->create();

    $this->withSession(['login.id' => $user->id])
        ->post(route('two-factor.login.store'), [$field => $value])
        ->assertRedirect(route('two-factor.login'))
        ->assertSessionHasErrors($field);

    $this->withCookie(config('session.cookie'), session()->getId())
        ->get(route('two-factor.login'))->assertOk()
        ->assertSeeHtmlInOrder(['aria-describedby="'.$errorId.'"', 'id="'.$errorId.'"', $message])
        ->assertSeeText($message)
        ->assertDontSee($value);

    $this->assertGuest();
})->with([
    'authenticator' => ['code', '12345', 'code-error', 'The provided two factor authentication code was invalid.'],
    'recovery' => ['recovery_code', 'invalid-recovery-code', 'recovery-code-error', 'The provided two factor recovery code was invalid.'],
]);

test('a recovery code signs the customer in and is replaced after use', function () {
    $user = User::factory()->withTwoFactor()->create();
    $code = $user->recoveryCodes()[0];

    $this->withSession(['login.id' => $user->id, 'url.intended' => route('profile.edit')])
        ->post(route('two-factor.login.store'), ['recovery_code' => $code])
        ->assertRedirect(route('profile.edit'));

    $this->assertAuthenticatedAs($user);
    expect($user->refresh()->recoveryCodes())->not->toContain($code);
});
