<section class="w-full">
    @include('partials.settings-heading')

    <x-settings.layout active="profile.edit" :heading="__('Personal details')" :subheading="__('We’ll fill in these details for new bookings, quotes and enquiries. Existing requests won’t change.')">
        <form id="personal-details" wire:submit="updateProfileInformation" class="grid grid-cols-1 gap-5 @3xl/page:grid-cols-2 @3xl/page:gap-6"
            x-data="{ original: @js($currentEmail) }">
            <flux:input wire:model="first_name" error:id="first-name-error" aria-describedby="first-name-error"
                :label="__('First name')" required maxlength="100" autocomplete="given-name" />
            <flux:input wire:model="last_name" error:id="last-name-error" aria-describedby="last-name-error"
                :label="__('Last name')" required maxlength="100" autocomplete="family-name" />
            <flux:input wire:model="email" error:id="email-error" aria-describedby="email-error"
                :label="__('Email address')" type="email" required maxlength="255" autocomplete="email" />
            <flux:input wire:model="mobile" error:id="mobile-error" aria-describedby="mobile-error"
                :label="__('Mobile number (optional)')" type="tel" autocomplete="tel" />

            <div class="col-span-full grid gap-4 rounded-2xl bg-blue-50 p-5" x-cloak x-show="$wire.email.trim().toLowerCase() !== original">
                <p>{{ __('Enter your current password and save your changes. We’ll email a link to your new address. You’ll have one hour to confirm it. Until then, use your current address to log in.') }}</p>
                <flux:input wire:model="current_password" error:id="current-password-error" aria-describedby="current-password-error"
                    :label="__('Current password')" type="password" autocomplete="current-password" viewable />
            </div>

            @if (! auth()->user()->hasVerifiedEmail())
                <div class="col-span-full grid justify-items-start gap-3 rounded-2xl bg-amber-50 p-5">
                    <p>{{ __('Please verify your email address to access all your account settings.') }}</p>
                    <flux:button wire:click="resendVerificationNotification">{{ __('Resend verification email') }}</flux:button>
                </div>
            @endif

            @if ($pending = auth()->user()->pendingEmail())
                <div class="col-span-full grid justify-items-start gap-3 rounded-2xl bg-blue-50 p-5">
                    <p class="wrap-anywhere">{{ __('Check :email for the link to confirm your new address. Your current email stays active until you confirm.', ['email' => $pending]) }}</p>
                    <flux:button wire:click="cancelEmailChange">{{ __('Cancel email change') }}</flux:button>
                </div>
            @endif

            <div class="col-span-full flex flex-wrap items-center gap-4">
                <flux:button variant="primary" type="submit" class="min-h-13 w-full cursor-pointer rounded-xl! bg-sunshine! font-display text-lg! font-extrabold! text-slate-950! hover:bg-yellow-300! @min-[30rem]/page:w-auto">
                    {{ __('Save changes') }}
                </flux:button>
                <div role="status" class="font-semibold text-green-800">{{ session('profile.saved') }}</div>
                @if (session('profile.error'))
                    <p role="alert" class="text-red-700">{{ session('profile.error') }}</p>
                @endif
            </div>
        </form>

        <livewire:settings.delete-user-form />
    </x-settings.layout>
</section>

@script
<script>
    $wire.$interceptMessage('cancelEmailChange', ({ onSuccess }) => {
        onSuccess(({ onRender }) => onRender(() => {
            $wire.$el.querySelector('#personal-details input[name=email]')?.focus()
        }))
    })

    $wire.$interceptMessage('updateProfileInformation', ({ onSuccess }) => {
        onSuccess(({ onRender }) => onRender(() => {
            const field = $wire.$el.querySelector('#personal-details input[aria-invalid="true"]')
            if (!field) return

            field.focus({ preventScroll: true })
            field.scrollIntoView({ block: 'center' })
        }))
    })
</script>
@endscript
