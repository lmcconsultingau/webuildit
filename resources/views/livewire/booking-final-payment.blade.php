@use('App\Actions\BookingBill')

@if (! $bill)
    <form wire:submit="confirmLabour" wire:key="confirm-labour" data-focus-after="confirmed-bill" class="grid min-w-0 gap-4 rounded-xl border border-blue-200 bg-blue-50 p-4">
        <h3 class="font-display text-xl font-extrabold tracking-tight">{{ __('Check the labour charge') }}</h3>
        <p>{{ __('There’s no recorded finish time for this visit. Check the time worked before confirming the bill.') }}</p>
        <flux:input wire:model="finalLabour" inputmode="decimal" :label="__('Final labour charge ($)')" :description="__('Leave out travel and the deposit.')" required
            description:id="final-labour-hint" error:id="final-labour-error" aria-describedby="final-labour-hint final-labour-error" />
        <flux:button variant="primary" type="submit" class="min-h-12 cursor-pointer rounded-xl! bg-sunshine! text-base! font-bold! text-slate-950! hover:bg-yellow-300!">
            {{ __('Confirm labour charge') }}
        </flux:button>
    </form>
@elseif ($booking->final_checkout_id)
    <div wire:poll.15s="refreshFinalPayment" class="grid gap-4 rounded-xl border border-blue-200 bg-blue-50 p-4">
        <h3 class="font-display text-xl font-extrabold tracking-tight">{{ __('Online payment pending') }}</h3>
        <p class="text-sm">{{ __('Wait for Stripe to confirm payment. If the customer wants to pay in person, close the online checkout before taking payment.') }}</p>
        <flux:button wire:click="closeCheckout" wire:loading.attr="disabled" wire:confirm="{{ __('Close the customer’s online checkout so they can pay in person?') }}"
            class="min-h-12 cursor-pointer rounded-xl! border-royal! font-bold! text-royal! hover:bg-blue-50!">
            {{ __('Close online checkout') }}
        </flux:button>
    </div>
@else
    @if ($editingPaymentEmail || BookingBill::canSetEmail($booking))
        <form wire:submit="savePaymentEmail" wire:key="payment-email" class="grid min-w-0 gap-3"
            @unless ($editingPaymentEmail) data-focus-after="payment-email-confirmation" @endunless>
            <flux:input wire:model="paymentEmail" x-ref="paymentEmail" type="email" autocomplete="off" maxlength="255" :required="$editingPaymentEmail"
                description:id="payment-email-hint" error:id="payment-email-error" aria-describedby="payment-email-hint payment-email-error"
                :label="$editingPaymentEmail ? __('Customer email') : __('Customer email (optional)')"
                :description="match (true) {
                    $editingPaymentEmail => __('Changing the address disables previous booking and payment links. No email is sent when you save.'),
                    $stripeConfigured && $bill->balanceCents > 0 => __('Save an address to email the receipt or send a payment link.'),
                    default => __('Save an address to email the receipt when you complete the booking.'),
                }" />
            <div class="flex flex-wrap gap-2">
                @if ($editingPaymentEmail)
                    <flux:button type="button" wire:click="cancelPaymentEmail" variant="ghost" class="min-h-12 cursor-pointer">
                        {{ __('Cancel') }}
                    </flux:button>
                @endif
                <flux:button type="submit" wire:loading.attr="disabled"
                    class="min-h-12 flex-1 cursor-pointer rounded-xl! border-royal! font-bold! text-royal! hover:bg-blue-50!">
                    {{ __('Save email') }}
                </flux:button>
            </div>
        </form>
    @elseif (filled($details['email'] ?? null) && $booking->isAssisted())
        <div class="flex min-w-0 flex-wrap items-center gap-2">
            <p id="payment-email-confirmation" role="status" tabindex="-1" aria-labelledby="receipt-destination" class="min-w-0 flex-1 basis-44 text-sm wrap-anywhere">
                <span id="receipt-destination">{{ __('We’ll email the receipt to :email when you complete the booking.', ['email' => $details['email']]) }}</span>
            </p>
            @if (BookingBill::canSetEmail($booking, editing: true))
                <flux:button type="button" wire:click="editPaymentEmail" x-ref="editPaymentEmail" variant="ghost" class="min-h-11 cursor-pointer rounded-xl! font-bold! text-royal! hover:bg-blue-50!">
                    {{ __('Edit email') }}
                </flux:button>
            @endif
        </div>
    @endif
    <form wire:submit="recordPayment" wire:key="record-payment" data-related-error="payment-email-error"
        class="grid min-w-0 gap-4 rounded-xl border border-blue-200 bg-blue-50 p-4">
        <h3 class="font-display text-xl font-extrabold tracking-tight">{{ __('Record final payment') }}</h3>
        @if ($bill->balanceCents > 0)
            <p class="text-sm">{{ __('Record the payment here once you’ve received it. This won’t charge the customer.') }}</p>
            <flux:select wire:model.live="finalMethod"
                :label="__('Payment method')" :placeholder="__('Select a payment method')" required
                error:id="final-method-error" aria-describedby="final-method-error">
                @foreach (BookingBill::METHODS as $value => $method)
                    <flux:select.option wire:key="final-method-{{ $value }}" :value="$value">{{ $value === 'cash' ? __('Cash (preferred)') : $method }}</flux:select.option>
                @endforeach
            </flux:select>
        @else
            <p>{{ __('The deposit covers the full bill.') }}</p>
        @endif
        <x-confirmation-checkbox wire:model="paymentReceived" :reset-on="['finalMethod']" class="mt-0! self-center"
            :label="$bill->balanceCents ? __('I’ve received :amount in full.', ['amount' => BookingBill::money($bill->balanceCents)]) : __('I confirm there’s nothing left to pay.')" />
        <flux:button variant="primary" type="submit" wire:loading.attr="disabled" :disabled="$editingPaymentEmail"
            class="h-auto! min-h-12 cursor-pointer rounded-xl! bg-sunshine! py-2! text-base! font-bold! whitespace-normal! text-slate-950! hover:bg-yellow-300!">
            {{ __('Complete booking') }}
        </flux:button>
    </form>
    @if (! $editingPaymentEmail && $bill->balanceCents > 0 && $stripeConfigured && filled($details['email'] ?? null))
        <div wire:poll.15s="refreshFinalPayment" class="grid min-w-0 gap-3">
            @unless ($booking->isAssisted())
                <p class="text-sm wrap-anywhere">{{ __('If they prefer to pay online, send a link to :email.', ['email' => $details['email']]) }}</p>
            @endunless
            <flux:button wire:click="emailPaymentLink" wire:loading.attr="disabled" icon="envelope"
                class="min-h-12 cursor-pointer rounded-xl! border-royal! font-bold! text-royal! hover:bg-blue-50!">
                {{ __('Email payment link') }}
            </flux:button>
        </div>
    @endif
@endif
