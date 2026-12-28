<x-account-access :title="__('Log in | We Build It')" heading-id="login-heading"
    :description="__('Log in to your We Build It account.')" :action="route('login.store')"
    :submit-label="__('Log in')" submit-test="login-button">
    <x-slot:heading>{{ __('Welcome') }} <span class="text-royal">{{ __('back.') }}</span></x-slot:heading>

    <flux:field>
        <flux:label class="font-display text-lg! font-extrabold! text-slate-950">{{ __('Email address') }}</flux:label>
        <flux:input name="email" aria-describedby="email-error" type="email" :value="old('email')" autocomplete="email" icon="envelope" required :autofocus="$errors->has('email')" />
        <flux:error name="email" id="email-error" />
    </flux:field>

    <flux:field>
        <flux:label class="font-display text-lg! font-extrabold! text-slate-950">{{ __('Password') }}</flux:label>
        <flux:input name="password" aria-describedby="password-error" type="password" autocomplete="current-password" icon="lock-closed" required viewable
            :autofocus="! $errors->has('email') && $errors->has('password')" />
        <flux:error name="password" id="password-error" />
    </flux:field>

    <div class="-my-2 flex flex-wrap items-center justify-between gap-x-4">
        <flux:field variant="inline" class="items-center">
            <flux:checkbox name="remember" :checked="old('remember')" class="mt-0! cursor-pointer [&:not([data-checked])_[data-flux-checkbox-indicator]]:border-slate-500!" />
            <flux:label class="inline-flex min-h-11 cursor-pointer items-center text-base! text-slate-950">{{ __('Remember me') }}</flux:label>
        </flux:field>

        @if (Route::has('password.request'))
            <flux:link :href="route('password.request')" class="inline-flex min-h-11 items-center text-base! font-semibold text-royal!">
                {{ __('Forgot your password?') }}
            </flux:link>
        @endif
    </div>

    <x-slot:footer>
        <x-passkey-verify :label="__('Log in with a passkey')" :loading-label="__('Logging in…')" />

        @if (Route::has('register'))
            <p class="mt-5 text-center text-lg">
                {{ __('New to We Build It?') }}
                <flux:link :href="route('register')" class="inline-flex min-h-11 items-center font-semibold text-royal!">{{ __('Create an account') }}</flux:link>
            </p>
        @endif
    </x-slot:footer>
</x-account-access>
