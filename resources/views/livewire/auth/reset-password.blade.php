<x-account-access :title="__('Reset your password | We Build It')" heading-id="reset-password-heading"
    :description="__('Choose a new password for your account, then enter it again to confirm.')"
    :action="route('password.update')" :submit-label="__('Reset password')"
    submit-test="reset-password-button">
    <x-slot:heading>{{ __('Reset your') }} <span class="text-royal">{{ __('password.') }}</span></x-slot:heading>

    <input type="hidden" name="token" value="{{ request()->route('token') }}">

    @php
        $email = old('email', request()->query('email'));
    @endphp

    <flux:field>
        <flux:label class="font-display text-lg! font-extrabold! text-slate-950">{{ __('Email address') }}</flux:label>
        <flux:input name="email" aria-describedby="email-error" type="email" :value="is_string($email) ? $email : ''" autocomplete="email" icon="envelope" required :autofocus="$errors->has('email')" />
        <flux:error name="email" id="email-error" />
    </flux:field>

    <x-new-password-fields :label="__('New password')" :confirmation-label="__('Confirm new password')" />

    <x-slot:footer>
        <p class="mt-5 text-center text-lg">
            <flux:link :href="route('password.request')" class="inline-flex min-h-11 items-center font-semibold text-royal!">{{ __('Request a new reset link') }}</flux:link>
        </p>
    </x-slot:footer>
</x-account-access>
