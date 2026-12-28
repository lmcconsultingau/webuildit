<?php

use App\Livewire\Settings\Security;
use App\Livewire\Settings\TwoFactor\RecoveryCodes;
use App\Models\User;
use App\Notifications\AccountSecurityChanged;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);
    Features::passkeys([
        'confirmPassword' => true,
    ]);
});

test('security settings page can be rendered', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'));

    $response->assertOk();

    $response->assertSeeTextInOrder(['Change password', 'Current password', 'New password', 'Use at least 8 characters.',
        'Confirm new password', 'Update password', 'Two factor authentication', 'Disabled',
        'Set up two factor authentication', 'Passkeys', 'No passkeys yet', 'Add passkey'])
        ->assertSee('wire:model="password"', false)
        ->assertSee('wire:model="password_confirmation"', false);
});

test('security settings page requires password confirmation when enabled', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->get(route('security.edit'));

    $response->assertRedirect(route('password.confirm'));
});

test('security settings page renders without two factor when feature is disabled', function () {
    config(['fortify.features' => []]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertOk()
        ->assertSee('Update password')
        ->assertDontSeeText('Passkeys')
        ->assertDontSeeText('Add passkey')
        ->assertDontSeeText('Two factor authentication');
});

test('two factor authentication disabled when confirmation abandoned between requests', function () {
    $user = User::factory()->create();

    $user->forceFill([
        'two_factor_secret' => encrypt('test-secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['code1', 'code2'])),
        'two_factor_confirmed_at' => null,
    ])->save();

    $this->actingAs($user);

    $component = Livewire::test(Security::class);

    $component->assertSet('twoFactorEnabled', false);

    $this->assertDatabaseHas('users', [
        'id' => $user->id,
        'two_factor_secret' => null,
        'two_factor_recovery_codes' => null,
    ]);
});

test('two factor setup does not reveal the secret when already enabled', function () {
    $user = User::factory()->create();

    $user->forceFill([
        'two_factor_secret' => encrypt('test-secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['code1', 'code2'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->actingAs($user);

    Livewire::test(Security::class)
        ->call('enable')
        ->assertSet('manualSetupKey', '')
        ->assertSet('qrCodeSvg', '');

    expect(decrypt($user->refresh()->two_factor_secret))->toBe('test-secret');
});

test('recovery codes are only loaded when requested', function () {
    $user = User::factory()->create();

    $user->forceFill([
        'two_factor_secret' => encrypt('test-secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['code1', 'code2'])),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->actingAs($user);

    Livewire::test(RecoveryCodes::class)
        ->assertSet('recoveryCodes', [])
        ->call('viewRecoveryCodes')
        ->assertSet('recoveryCodes', ['code1', 'code2'])
        ->call('hideRecoveryCodes')->assertSet('recoveryCodes', [])->assertDontSee('code1');
});

test('password can be updated', function () {
    Notification::fake();
    $user = User::factory()->create([
        'password' => Hash::make('password'),
    ]);

    $this->actingAs($user);

    $response = Livewire::test(Security::class)
        ->set('current_password', 'password')
        ->set('password', 'new-password')
        ->set('password_confirmation', 'new-password')
        ->call('updatePassword');

    $response->assertHasNoErrors()->assertSeeText('Your password has been updated.');

    expect(Hash::check('new-password', $user->refresh()->password))->toBeTrue();
    Notification::assertSentTo($user, AccountSecurityChanged::class, fn (AccountSecurityChanged $notice): bool => $notice->change === 'password' && $notice->toMail($user)->subject === 'Your password has changed | We Build It');
    Notification::assertCount(1);
});

test('correct password must be provided to update password', function () {
    Notification::fake();
    $user = User::factory()->create([
        'password' => Hash::make('password'),
    ]);

    $this->actingAs($user);

    $response = Livewire::test(Security::class)
        ->set('current_password', 'wrong-password')
        ->set('password', 'new-password')
        ->set('password_confirmation', 'new-password')
        ->call('updatePassword');

    $response->assertHasErrors(['current_password'])
        ->assertSet('current_password', '')
        ->assertSet('password', '')
        ->assertSet('password_confirmation', '');
    Notification::assertNothingSent();
});

test('a mismatched new password clears all three password fields and explains the error', function () {
    Notification::fake();
    $this->actingAs(User::factory()->create(['password' => Hash::make('password')]));

    Livewire::test(Security::class)
        ->set('current_password', 'password')
        ->set('password', 'new-password')
        ->set('password_confirmation', 'different-password')
        ->call('updatePassword')
        ->assertHasErrors(['password' => 'confirmed'])
        ->assertSeeText(__('validation.confirmed', ['attribute' => 'password']))
        ->assertSet('current_password', '')
        ->assertSet('password', '')
        ->assertSet('password_confirmation', '');

    Notification::assertNothingSent();
});

test('two factor setup requires a valid code and recovery codes are hidden until requested', function () {
    $this->actingAs($user = User::factory()->create());
    $page = Livewire::test(Security::class)->call('enable')->assertSet('showModal', true)
        ->assertSeeText('Setup key')->call('showVerificationIfNecessary')->assertSeeText('Enter your code');
    $this->mock(TwoFactorAuthenticationProvider::class)->shouldReceive('verify')->twice()->andReturn(false, true);
    $page->set('code', '123456')->call('confirmTwoFactor')
        ->assertHasErrors('code')
        ->assertSeeText('The provided two factor authentication code was invalid.')
        ->assertSet('code', '')
        ->assertSet('showModal', true)
        ->assertSet('showVerificationStep', true);
    expect($user->refresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();
    $page->set('code', '234567')->call('confirmTwoFactor')->assertHasNoErrors()
        ->assertSet('showModal', false)->assertSet('manualSetupKey', '')->assertSet('qrCodeSvg', '')
        ->assertSeeText('Enabled')->assertSeeText('View recovery codes')
        ->assertDontSee($user->refresh()->recoveryCodes()[0]);
    $page->call('disable')->assertSeeText('Disabled')->assertDontSeeText('View recovery codes');
    expect($user->refresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();
    Livewire::test(RecoveryCodes::class)->call('regenerateRecoveryCodes')->assertForbidden();
});

test('passkey alerts follow registration and confirmed removal only', function () {
    Notification::fake();
    $this->actingAs($user = User::factory()->create());
    $passkey = $user->passkeys()->create(['name' => 'My phone', 'credential_id' => 'phone', 'credential' => []]);
    PasskeyRegistered::dispatch($user, $passkey);
    Notification::assertSentTo($user, AccountSecurityChanged::class, fn (AccountSecurityChanged $notice): bool => $notice->change === 'passkey-added' && $notice->toMail($user)->subject === 'A passkey was added to your account | We Build It');

    $page = Livewire::test(Security::class)->assertSeeText('My phone')->assertSeeText('Not used yet.')
        ->call('confirmDelete', $passkey->id)->call('closeDeleteModal')->call('deletePasskey');
    Notification::assertCount(1);
    $passkey->forceFill(['last_used_at' => now()->subDay()])->save();
    $page->call('loadPasskeys')->assertSeeText('Last used 1 day ago.')
        ->call('confirmDelete', $passkey->id)->call('deletePasskey')->assertSeeText('No passkeys yet');
    expect($passkey->fresh())->toBeNull();
    Notification::assertSentTo($user, AccountSecurityChanged::class, fn (AccountSecurityChanged $notice): bool => $notice->change === 'passkey-removed' && $notice->toMail($user)->subject === 'A passkey was removed from your account | We Build It');
    Notification::assertCount(2);
});

test('customers can only see and remove their own passkeys', function () {
    Notification::fake();
    $other = User::factory()->create()->passkeys()->create(['name' => 'Other laptop', 'credential_id' => 'laptop', 'credential' => []]);
    $this->actingAs(User::factory()->create());
    Livewire::test(Security::class)->assertDontSeeText('Other laptop')->call('confirmDelete', $other->id)->assertNotFound();
    Notification::assertNothingSent();
    expect($other->fresh())->not->toBeNull();
});
