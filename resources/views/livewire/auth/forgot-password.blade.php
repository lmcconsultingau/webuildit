<x-account-access :title="__('Forgot your password? | We Build It')" heading-id="forgot-password-heading"
    :description="__('Enter your account email address and we’ll send you a link to reset your password.')"
    :action="route('password.email')" :submit-label="__('Send reset link')"
    submit-test="email-password-reset-link-button">
    <x-slot:heading>{{ __('Forgot your') }} <span class="text-royal">{{ __('password?') }}</span></x-slot:heading>

    <flux:field>
        <flux:label class="font-display text-lg! font-extrabold! text-slate-950">{{ __('Email address') }}</flux:label>
        <flux:input name="email" aria-describedby="email-error" type="email" :value="old('email')" autocomplete="email" icon="envelope" required :autofocus="$errors->has('email')" />
        <flux:error name="email" id="email-error" />
    </flux:field>

    <x-slot:footer>
        <p class="mt-5 text-center text-lg">
            <flux:link :href="route('login')" class="inline-flex min-h-11 items-center font-semibold text-royal!">{{ __('Back to log in') }}</flux:link>
        </p>
    </x-slot:footer>
</x-account-access>
