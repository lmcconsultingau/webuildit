<x-account-access :title="__('Create an account | We Build It')" heading-id="register-heading"
    :description="__('We’ll email you a link to verify your account.')" :action="route('register.store')"
    :submit-label="__('Create account')" submit-test="register-user-button">
    <x-slot:heading>{{ __('Sign') }} <span class="text-royal">{{ __('up.') }}</span></x-slot:heading>

    @php
        $firstError = $errors->keys()[0] ?? null;
    @endphp

    <div class="grid gap-5 @min-[32rem]/page:grid-cols-2">
        <flux:field>
            <flux:label class="font-display text-lg! font-extrabold! text-slate-950">{{ __('First name') }}</flux:label>
            <flux:input name="first_name" aria-describedby="first-name-error" :value="old('first_name')" autocomplete="given-name" maxlength="100" required :autofocus="$firstError === 'first_name'" />
            <flux:error name="first_name" id="first-name-error" />
        </flux:field>

        <flux:field>
            <flux:label class="font-display text-lg! font-extrabold! text-slate-950">{{ __('Last name') }}</flux:label>
            <flux:input name="last_name" aria-describedby="last-name-error" :value="old('last_name')" autocomplete="family-name" maxlength="100" required :autofocus="$firstError === 'last_name'" />
            <flux:error name="last_name" id="last-name-error" />
        </flux:field>
    </div>

    <flux:field>
        <flux:label class="font-display text-lg! font-extrabold! text-slate-950">{{ __('Email address') }}</flux:label>
        <flux:input name="email" aria-describedby="email-error" type="email" :value="old('email')" autocomplete="email" icon="envelope" maxlength="255" required :autofocus="$firstError === 'email'" />
        <flux:error name="email" id="email-error" />
    </flux:field>

    <x-new-password-fields />

    <p class="text-base leading-relaxed text-pretty text-slate-700">
        {{ __('Before you sign up, please read our') }}
        <flux:link :href="route('terms')" external rel="noopener" class="font-semibold text-royal!">{{ __('Terms and conditions') }}<span class="sr-only"> {{ __('(opens in a new tab)') }}</span></flux:link>
        {{ __('and') }}
        <flux:link :href="route('privacy')" external rel="noopener" class="font-semibold text-royal!">{{ __('Privacy policy') }}<span class="sr-only"> {{ __('(opens in a new tab)') }}</span></flux:link>.
    </p>

    <x-slot:footer>
        <p class="mt-5 text-center text-lg">
            {{ __('Already have an account?') }}
            <flux:link :href="route('login')" class="inline-flex min-h-11 items-center font-semibold text-royal!">{{ __('Log in') }}</flux:link>
        </p>
    </x-slot:footer>
</x-account-access>
