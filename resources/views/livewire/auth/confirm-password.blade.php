<x-account-access :title="__('Confirm it’s you | We Build It')" heading-id="confirm-password-heading"
    :description="__('Enter your current password to open your security settings.')"
    :action="route('password.confirm.store')" :submit-label="__('Confirm password')"
    submit-test="confirm-password-button">
    <x-slot:heading>{{ __('Confirm') }} <span class="text-royal">{{ __('it’s you.') }}</span></x-slot:heading>

    <flux:field>
        <flux:label class="font-display text-lg! font-extrabold! text-slate-950">{{ __('Current password') }}</flux:label>
        <flux:input name="password" aria-describedby="password-error" type="password" autocomplete="current-password" icon="lock-closed" required viewable
            :autofocus="$errors->has('password')" />
        <flux:error name="password" id="password-error" />
    </flux:field>

    <x-slot:footer>
        <x-passkey-verify options-route="passkey.confirm-options" submit-route="passkey.confirm"
            :label="__('Confirm with a passkey')" :loading-label="__('Confirming…')" />
    </x-slot:footer>
</x-account-access>
