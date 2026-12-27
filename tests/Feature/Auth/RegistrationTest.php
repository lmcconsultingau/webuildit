<?php

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Features;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::registration());
    Notification::fake();
});

test('customers can review the policies and return to login from registration', function () {
    $this->get(route('register'))->assertOk()
        ->assertSeeTextInOrder(['First name', 'Last name', 'Email address', 'Password', 'Confirm password', 'Create account'])
        ->assertSee(route('terms'))->assertSee(route('privacy'))->assertSee(route('login'));
});

test('new customers are signed in and sent a verification email after registering', function () {
    $response = $this->post(route('register.store'), [
        'first_name' => 'Mary Jane',
        'last_name' => 'Van Dyke',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $response->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard', absolute: false));

    $user = User::sole();
    $this->assertAuthenticatedAs($user);
    expect($user->name)->toBe('Mary Jane Van Dyke')
        ->and($user->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentTo($user, VerifyEmail::class);
    $this->get(route('dashboard'))->assertRedirect(route('verification.notice'));
});

test('registration requires both names and a matching password confirmation', function () {
    $this->post(route('register.store'), [
        'name' => 'Full name',
        'email' => 'test@example.com',
        'password' => 'new-password',
        'password_confirmation' => 'different-password',
    ])->assertSessionHasErrors(['first_name', 'last_name', 'password']);

    $this->assertGuest();
    $this->assertDatabaseCount('users', 0);
    Notification::assertNothingSent();
});

test('a registration error preserves both names and email without repopulating passwords', function () {
    User::factory()->create(['email' => 'taken@example.com']);

    $this->from(route('register'))->post(route('register.store'), [
        'first_name' => 'Mary Jane',
        'last_name' => 'Van Dyke',
        'email' => 'taken@example.com',
        'password' => 'new-password',
        'password_confirmation' => 'new-password',
    ])->assertRedirect(route('register'))->assertSessionHasErrors('email');

    $this->withCookie(config('session.cookie'), session()->getId())
        ->get(route('register'))->assertOk()
        ->assertSee('Mary Jane')->assertSee('Van Dyke')->assertSee('taken@example.com')
        ->assertSeeText(__('validation.unique', ['attribute' => 'email']))
        ->assertDontSee('value="new-password"', false);
    $this->assertGuest();
    Notification::assertNothingSent();
});
