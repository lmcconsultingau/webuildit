<x-account-access :title="__('Two factor authentication | We Build It')" heading-id="two-factor-heading"
    :action="route('two-factor.login.store')" :submit-label="__('Continue')" submit-test="two-factor-login-button"
    x-data="{ recovery: {{ $errors->has('recovery_code') ? 'true' : 'false' }} }">
    <x-slot:heading>{{ __('Enter your') }} <span class="text-royal">{{ __('code.') }}</span></x-slot:heading>

    <x-slot:description>
        <span x-show="!recovery">{{ __('Enter the six digits from your authenticator app to finish logging in.') }}</span>
        <span x-cloak x-show="recovery">{{ __('Use one of the recovery codes you saved when you set up two factor authentication.') }}</span>
    </x-slot:description>

    <template x-if="!recovery">
        <div x-init="$nextTick(() => $el.querySelector('input:not([type=hidden])')?.focus())">
            <flux:field>
                <flux:label class="font-display text-lg! font-extrabold! text-slate-950">{{ __('Authenticator code') }}</flux:label>
                <flux:otp name="code" aria-describedby="code-error" length="6" class="gap-2! [&_[data-flux-input]]:w-10! @min-[24rem]/page:[&_[data-flux-input]]:w-12!" />
                <flux:error name="code" id="code-error" />
            </flux:field>
        </div>
    </template>

    <template x-if="recovery">
        <flux:field>
            <flux:label class="font-display text-lg! font-extrabold! text-slate-950">{{ __('Recovery code') }}</flux:label>
            <flux:input name="recovery_code" aria-describedby="recovery-code-error" autocomplete="one-time-code" autocapitalize="none" spellcheck="false"
                required x-init="$nextTick(() => $el.focus())" />
            <flux:error name="recovery_code" id="recovery-code-error" />
        </flux:field>
    </template>

    <x-slot:footer>
        <div class="mt-5 text-center">
            <flux:button type="button" variant="ghost" x-on:click="recovery = !recovery"
                class="min-h-11 cursor-pointer text-base! font-semibold! text-royal! underline underline-offset-4 hover:bg-blue-50!">
                <span x-show="!recovery">{{ __('Use a recovery code') }}</span>
                <span x-cloak x-show="recovery">{{ __('Use an authenticator code') }}</span>
            </flux:button>
        </div>
    </x-slot:footer>
</x-account-access>
