<section class="w-full [&_ui-modal]:contents">
    @include('partials.settings-heading')

    <x-settings.layout active="security.edit" :heading="__('Change password')" :subheading="__('Choose a password you don’t use for any other account.')">
        <form id="change-password" method="POST" wire:submit="updatePassword" class="grid grid-cols-1 items-start gap-5 @3xl/page:grid-cols-2 @3xl/page:gap-6">
            <div class="col-start-1 @3xl/page:col-span-2 @3xl/page:grid @3xl/page:grid-cols-subgrid">
                <flux:input wire:model="current_password" error:id="current-password-error" aria-describedby="current-password-error" :label="__('Current password')" type="password"
                    icon="lock-closed" required autocomplete="current-password" viewable />
            </div>
            <x-new-password-fields livewire :label="__('New password')" :confirmation-label="__('Confirm new password')" />

            <div class="col-span-full flex flex-wrap items-center gap-4">
                <flux:button variant="primary" type="submit" data-test="update-password-button"
                    class="min-h-13 w-full cursor-pointer rounded-xl! bg-sunshine! font-display text-lg! font-extrabold! text-slate-950! hover:bg-yellow-300! @min-[30rem]/page:w-auto">
                    {{ __('Update password') }}
                </flux:button>
                <div role="status" class="font-semibold text-green-800">{{ session('security.saved') }}</div>
            </div>
        </form>

        @if ($canManageTwoFactor)
            <section aria-labelledby="two-factor-heading" class="grid grid-cols-1 gap-5 border-t border-slate-300 pt-7">
                <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                    <flux:heading id="two-factor-heading" level="2" class="font-display text-3xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-4xl!">
                        {{ __('Two factor authentication') }}
                    </flux:heading>
                    <span role="status">
                        <flux:badge :color="$twoFactorEnabled ? 'green' : 'zinc'">{{ $twoFactorEnabled ? __('Enabled') : __('Disabled') }}</flux:badge>
                    </span>
                </div>

                @if ($twoFactorEnabled)
                    <p class="max-w-3xl text-pretty @3xl/page:text-lg">{{ __('When you log in with your password, we’ll also ask for a code from your authenticator app.') }}</p>
                    <livewire:settings.two-factor.recovery-codes />
                    <flux:modal.trigger name="disable-two-factor">
                        <flux:button variant="ghost" class="min-h-11 cursor-pointer justify-self-start text-base! font-semibold! text-red-700! hover:bg-red-50!">
                            {{ __('Turn off two factor authentication') }}
                        </flux:button>
                    </flux:modal.trigger>
                    <flux:modal name="disable-two-factor" class="max-w-md"
                        x-init="
                            const dialog = $el.querySelector('dialog')
                            dialog.setAttribute('aria-labelledby', 'disable-two-factor-heading')
                            dialog.setAttribute('aria-describedby', 'disable-two-factor-description')
                        ">
                        <div class="grid gap-5">
                            <flux:heading id="disable-two-factor-heading" level="3" class="font-display text-2xl! font-extrabold!">{{ __('Turn off two factor authentication?') }}</flux:heading>
                            <p id="disable-two-factor-description">{{ __('You’ll be able to log in with just your password. Your recovery codes will stop working.') }}</p>
                            <div class="flex flex-wrap justify-end gap-3">
                                <flux:modal.close><flux:button autofocus>{{ __('Cancel') }}</flux:button></flux:modal.close>
                                <flux:button variant="danger" wire:click="disable">{{ __('Turn off') }}</flux:button>
                            </div>
                        </div>
                    </flux:modal>
                @else
                    <p class="max-w-3xl text-pretty @3xl/page:text-lg">{{ __('Add an extra check when you log in with your password. You’ll also enter a code from an authenticator app on your phone.') }}</p>
                    <flux:button variant="outline" wire:click="enable" icon="shield-check"
                        class="h-auto! min-h-12 cursor-pointer rounded-xl! border-royal! py-2! text-base! font-semibold! text-balance whitespace-normal! text-royal! hover:bg-blue-50! @min-[30rem]/page:justify-self-start">
                        {{ __('Set up two factor authentication') }}
                    </flux:button>
                @endif
            </section>

            <flux:modal name="two-factor-setup-modal" class="w-full max-w-md" @close="closeModal" wire:model="showModal"
                x-init="
                    const dialog = $el.querySelector('dialog')
                    dialog.setAttribute('aria-labelledby', 'two-factor-setup-heading')
                    dialog.setAttribute('aria-describedby', 'two-factor-setup-description')
                ">
                <div class="grid min-w-0 grid-cols-1 gap-5">
                    <flux:heading id="two-factor-setup-heading" level="3" tabindex="-1" class="me-6 font-display text-2xl! font-extrabold!"
                        x-effect="if ($wire.showModal && ! $wire.showVerificationStep) $nextTick(() => $el.focus())">
                        {{ $this->modalConfig['title'] }}
                    </flux:heading>
                    <p id="two-factor-setup-description">{{ $this->modalConfig['description'] }}</p>
                    @if ($showVerificationStep)
                        <form method="POST" wire:submit="confirmTwoFactor" wire:replace class="grid grid-cols-1 gap-5">
                            <flux:field>
                                <flux:label>{{ __('Authenticator code') }}</flux:label>
                                <flux:otp name="code" aria-describedby="code-error" wire:model="code" length="6"
                                    x-init="$nextTick(() => $el.querySelector('input:not([type=hidden])')?.focus())"
                                    class="gap-1! @min-[24rem]/page:gap-2! [&_[data-flux-input]]:w-8! @min-[24rem]/page:[&_[data-flux-input]]:w-11!" />
                                <flux:error name="code" id="code-error" />
                            </flux:field>
                            <div class="flex flex-wrap justify-end gap-3">
                                <flux:button wire:click="resetVerification">{{ __('Back') }}</flux:button>
                                <flux:button type="submit" variant="primary" x-bind:disabled="$wire.code.length < 6"
                                    class="bg-sunshine! font-display font-extrabold! text-slate-950! hover:bg-yellow-300!">
                                    {{ $this->modalConfig['buttonText'] }}
                                </flux:button>
                            </div>
                        </form>
                    @else
                        @error('setupData')
                            <flux:callout variant="danger" icon="x-circle" :heading="$message" />
                        @else
                            @if ($qrCodeSvg)
                                <div class="mx-auto w-full max-w-60 rounded-xl border border-slate-300 bg-white p-4 [&_svg]:h-auto [&_svg]:w-full" aria-hidden="true">
                                    {!! $qrCodeSvg !!}
                                </div>
                                <flux:input :label="__('Setup key')" :value="$manualSetupKey" readonly copyable />
                            @endif
                            <flux:button wire:click="showVerificationIfNecessary" variant="primary" :disabled="! $qrCodeSvg"
                                class="min-h-12 cursor-pointer rounded-xl! bg-sunshine! font-display text-lg! font-extrabold! text-slate-950! hover:bg-yellow-300!">
                                {{ $this->modalConfig['buttonText'] }}
                            </flux:button>
                        @enderror
                    @endif
                </div>
            </flux:modal>
        @endif

        @if ($canManagePasskeys)
            <section aria-labelledby="passkeys-heading" class="grid min-w-0 grid-cols-1 gap-5 border-t border-slate-300 pt-7">
                <flux:heading id="passkeys-heading" level="2" tabindex="-1" class="font-display text-3xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-4xl!">
                    {{ __('Passkeys') }}
                </flux:heading>
                <p class="max-w-3xl text-pretty @3xl/page:text-lg">{{ __('Log in without typing a password. A passkey lets you use the same fingerprint, face scan or PIN you use to unlock your device.') }}</p>
                @if ($passkeys)
                    <ul class="divide-y divide-blue-200 rounded-2xl bg-blue-50 px-5">
                        @foreach ($passkeys as $passkey)
                            <li wire:key="passkey-{{ $passkey['id'] }}" class="flex flex-wrap items-center justify-between gap-3 py-4">
                                <div class="min-w-0 space-y-1 wrap-anywhere">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-display text-lg font-extrabold">{{ $passkey['name'] }}</span>
                                        @if ($passkey['authenticator'])
                                            <flux:badge size="sm">{{ $passkey['authenticator'] }}</flux:badge>
                                        @endif
                                    </div>
                                    <p class="text-slate-700">
                                        {{ __('Added :time.', ['time' => $passkey['created_at_diff']]) }}
                                        {{ $passkey['last_used_at_diff'] ? __('Last used :time.', ['time' => $passkey['last_used_at_diff']]) : __('Not used yet.') }}
                                    </p>
                                </div>
                                <flux:button variant="ghost" icon="trash" wire:click="confirmDelete({{ $passkey['id'] }})"
                                    :aria-label="__('Remove :name', ['name' => $passkey['name']])"
                                    class="min-h-11 cursor-pointer text-base! font-semibold! text-red-700! hover:bg-red-50!">
                                    {{ __('Remove') }}
                                </flux:button>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="font-semibold text-slate-700">{{ __('No passkeys yet') }}</p>
                @endif
                <x-passkey-registration />
            </section>

            <flux:modal name="delete-passkey-modal" class="w-full max-w-md" @close="closeDeleteModal" wire:model="showDeleteModal"
                x-init="
                    const dialog = $el.querySelector('dialog')
                    dialog.setAttribute('aria-labelledby', 'delete-passkey-heading')
                    dialog.setAttribute('aria-describedby', 'delete-passkey-description')
                ">
                <div class="grid gap-5">
                    <flux:heading id="delete-passkey-heading" level="3" class="font-display text-2xl! font-extrabold!">{{ __('Remove passkey?') }}</flux:heading>
                    <p id="delete-passkey-description" class="wrap-anywhere">{{ __('You’ll no longer be able to log in with the passkey “:name”.', ['name' => $deletingPasskeyName]) }}</p>
                    <div class="flex flex-wrap justify-end gap-3">
                        <flux:button autofocus wire:click="closeDeleteModal">{{ __('Cancel') }}</flux:button>
                        <flux:button variant="danger" wire:click="deletePasskey">{{ __('Remove passkey') }}</flux:button>
                    </div>
                </div>
            </flux:modal>
        @endif
    </x-settings.layout>
</section>

@script
<script>
    $wire.$interceptMessage('deletePasskey', ({ onSuccess }) => {
        onSuccess(({ onRender }) => onRender(() => {
            const target = $wire.$el.querySelector('#add-passkey') ?? $wire.$el.querySelector('#passkeys-heading')
            target?.focus()
        }))
    })

    $wire.$interceptMessage('updatePassword', ({ onSuccess }) => {
        onSuccess(({ onRender }) => onRender(() => {
            const form = $wire.$el.querySelector('#change-password')
            if (!form?.querySelector('input[aria-invalid="true"]')) return

            const field = form.elements.namedItem('current_password')
            field.focus({ preventScroll: true })
            field.scrollIntoView({ block: 'center' })
        }))
    })
</script>
@endscript
