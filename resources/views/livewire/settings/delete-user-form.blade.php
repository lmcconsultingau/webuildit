<section class="grid justify-items-start gap-4 border-t border-slate-300 pt-7" aria-labelledby="delete-account">
    <flux:heading level="2" id="delete-account" class="font-display text-2xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-3xl!">
        {{ __('Delete account') }}
    </flux:heading>

    <div class="max-w-3xl space-y-2 text-pretty">
        <p>{{ __('Deleting your account permanently removes your login and profile. We keep records of past bookings, quotes and enquiries as explained in our') }} <flux:link :href="route('privacy')">{{ __('privacy policy') }}</flux:link>.</p>
        <p>{{ __('Your visits stay booked. Payments and refunds continue as usual.') }}</p>
        <p>{{ __('We’ll send a private link to the email address on each open booking. You can still use the links in your quote and enquiry emails.') }}</p>
    </div>

    <flux:modal.trigger name="confirm-user-deletion">
        <flux:button variant="danger" class="min-h-11 cursor-pointer rounded-xl! font-display text-base! font-bold!">
            {{ __('Delete account') }}
        </flux:button>
    </flux:modal.trigger>

    <flux:modal name="confirm-user-deletion" :show="$errors->isNotEmpty()" focusable class="max-w-lg"
        x-init="
            const dialog = $el.querySelector('dialog')
            dialog.setAttribute('aria-labelledby', 'delete-account-heading')
            dialog.setAttribute('aria-describedby', 'delete-account-description')
        "
        x-on:close="
            $wire.password = ''
            if ($wire.$errors.has('password')) $wire.clearPasswordError()
        ">
        <form wire:submit="deleteUser" class="space-y-5">
            <flux:heading id="delete-account-heading" level="3" class="font-display text-2xl! font-extrabold!">{{ __('Delete your account?') }}</flux:heading>
            <p id="delete-account-description">{{ __('You’ll be logged out and won’t be able to recover your account. Deleting your account won’t cancel any visits. Enter your password to confirm.') }}</p>
            <flux:input wire:model="password" error:id="delete-password-error" aria-describedby="delete-password-error"
                :label="__('Current password')" type="password" required autocomplete="current-password" viewable autofocus />
            <div class="flex flex-wrap justify-end gap-3">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" type="submit">{{ __('Delete account') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>

@script
<script>
    $wire.$interceptMessage('deleteUser', ({ onSuccess }) => {
        onSuccess(({ onRender }) => onRender(() => {
            $wire.$el.querySelector('dialog[open] input[aria-invalid="true"]')?.focus()
        }))
    })
</script>
@endscript
