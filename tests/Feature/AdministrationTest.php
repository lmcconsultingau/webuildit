<?php

use App\Models\User;
use Database\Seeders\AdministrationSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

test('guests use the existing login page to access administration', function () {
    $this->get(route('administration'))->assertRedirect(route('login'));
});

test('administrator login defaults to administration and respects the original destination', function (?string $destination) {
    $this->seed(AdministrationSeeder::class);
    $user = User::factory()->create()->assignRole('administrator');

    if ($destination !== null) {
        $this->withSession(['url.intended' => route($destination)]);
    }

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route($destination ?? 'administration'))
        ->assertSessionMissing('url.intended');
})->with([null, 'booking', 'quote', 'contact', 'profile.edit', 'dashboard']);

test('administrators reach administration after completing two factor login', function () {
    $this->seed(AdministrationSeeder::class);
    $user = User::factory()->withTwoFactor()->create()->assignRole('administrator');

    $this->withSession(['login.id' => $user->id])
        ->post(route('two-factor.login.store'), ['recovery_code' => $user->recoveryCodes()[0]])
        ->assertRedirect(route('administration'));
});

test('customers cannot open administration even when their email receives business alerts', function () {
    $this->seed(AdministrationSeeder::class);
    $customer = User::factory()->create();
    config(['app.owner.email' => $customer->email]);

    $this->actingAs($customer)->get(route('dashboard'))->assertOk()->assertDontSee(route('administration'));
    $this->get(route('administration'))->assertForbidden();
});

test('administrators must verify their email before accessing administration', function () {
    $this->seed(AdministrationSeeder::class);
    $user = User::factory()->unverified()->create()->assignRole('administrator');

    $this->actingAs($user)->get(route('administration'))->assertRedirect(route('verification.notice'));
});

test('verified administrators can open administration until their role is removed', function () {
    $this->seed(AdministrationSeeder::class);
    $user = User::factory()->create()->assignRole('administrator');

    $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee(route('administration'));
    $this->get(route('administration'))->assertOk()->assertSeeText('Administration')->assertSee(route('dashboard'))
        ->assertSee('<meta name="robots" content="noindex">', false);

    $user->removeRole('administrator');
    $this->get(route('administration'))->assertForbidden();
    $this->get(route('dashboard'))->assertOk()->assertDontSee(route('administration'));
});
