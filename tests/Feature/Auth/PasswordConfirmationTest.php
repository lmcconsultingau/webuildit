<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('confirm password screen can be rendered', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get(route('password.confirm'));

    $response->assertOk()
        ->assertSeeTextInOrder(['Current password', 'Confirm password', 'Confirm with a passkey'])
        ->assertSee(route('password.confirm.store'))
        ->assertSee(route('passkey.confirm-options'))
        ->assertSee(route('passkey.confirm'));
});

test('customers return to security settings after confirming their current password', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('security.edit'))
        ->assertRedirect(route('password.confirm'));

    $this->withCookie(config('session.cookie'), session()->getId())
        ->post(route('password.confirm.store'), ['password' => 'password'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('auth.password_confirmed_at')
        ->assertRedirect(route('security.edit'));
});

test('an incorrect password shows an error and leaves security settings protected', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->from(route('password.confirm'))
        ->post(route('password.confirm.store'), ['password' => 'wrong-password'])
        ->assertRedirect(route('password.confirm'))
        ->assertSessionHasErrors('password')
        ->assertSessionMissing('auth.password_confirmed_at');

    $this->withCookie(config('session.cookie'), session()->getId())
        ->get(route('password.confirm'))->assertOk()
        ->assertSeeText('The provided password was incorrect.')
        ->assertDontSee('wrong-password');

    $this->get(route('security.edit'))->assertRedirect(route('password.confirm'));
});
