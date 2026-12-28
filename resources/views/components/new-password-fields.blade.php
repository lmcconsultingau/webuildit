@props(['label' => __('Password'), 'confirmationLabel' => __('Confirm password'), 'livewire' => false])

@php
    $firstError = $errors->keys()[0] ?? null;
    $passwordRules = Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString();
@endphp

<flux:field>
    <flux:label class="font-display text-lg! font-extrabold! text-slate-950">{{ $label }}</flux:label>
    <flux:input name="password" aria-describedby="password-hint password-error" :wire:model="$livewire ? 'password' : null" type="password" autocomplete="new-password" icon="lock-closed" :passwordrules="$passwordRules" required viewable
        :autofocus="$firstError === 'password'" />
    <flux:description id="password-hint" class="text-base! text-slate-700!">
        @production
            {{ __('Use at least 12 characters with uppercase and lowercase letters, a number and a symbol.') }}
        @else
            {{ __('Use at least 8 characters.') }}
        @endproduction
    </flux:description>
    <flux:error name="password" id="password-error" />
</flux:field>

<flux:field>
    <flux:label class="font-display text-lg! font-extrabold! text-slate-950">{{ $confirmationLabel }}</flux:label>
    <flux:input name="password_confirmation" aria-describedby="password-confirmation-error" :wire:model="$livewire ? 'password_confirmation' : null" type="password" autocomplete="new-password" icon="lock-closed" :passwordrules="$passwordRules" required viewable />
    <flux:error name="password_confirmation" id="password-confirmation-error" />
</flux:field>
