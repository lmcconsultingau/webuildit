<x-account-access :title="__('Verify your email | We Build It')" heading-id="verify-email-heading"
    :action="route('verification.send')" :submit-label="__('Resend verification email')"
    submit-test="resend-verification-email-button"
    :status="session('status') === \Laravel\Fortify\Fortify::VERIFICATION_LINK_SENT ? __('We’ve sent you a new verification email.') : ''">
    <x-slot:heading>{{ __('Check your') }} <span class="text-royal">{{ __('email.') }}</span></x-slot:heading>

    <x-slot:description>
        {{ __('To verify your account, open the link we sent to') }}
        <strong class="font-semibold">{{ auth()->user()->email }}</strong>.
    </x-slot:description>

    <p class="text-base leading-relaxed text-pretty text-slate-700">
        {{ __('If you can’t find the email, check your junk folder.') }}
    </p>

    <x-slot:footer>
        <form method="POST" action="{{ route('logout') }}" class="mt-5 text-center">
            @csrf
            <flux:button variant="ghost" type="submit" data-test="logout-button"
                class="min-h-11 cursor-pointer text-lg! font-semibold! text-royal! underline underline-offset-4 hover:bg-blue-50!">
                {{ __('Log out') }}
            </flux:button>
        </form>
    </x-slot:footer>
</x-account-access>
