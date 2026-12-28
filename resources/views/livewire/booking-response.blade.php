<section class="grid gap-4 rounded-2xl border border-blue-200 p-5 print:hidden @3xl/page:p-7">
    <flux:error name="management" />
    @if (! $booking->response_due_at && $booking->stage === \App\Models\BookingStage::RescheduleRequested)
        <p>{{ __('If you’d prefer to cancel, we’ll refund your full $20 deposit.') }}</p>
        <flux:button wire:click="respond('cancel')" wire:confirm="{{ __('Cancel your visit and request a full $20 refund?') }}" class="justify-self-start">{{ __('Cancel for a full refund') }}</flux:button>
    @elseif (! $booking->response_due_at?->isFuture())
        <p>{{ $booking->customerRescheduling() ? __('You can make a fresh booking whenever you’re ready.') : __('The response deadline has passed. Please contact us if you still need help.') }}</p>
    @else
        @if ($booking->replacement_at)
            <flux:heading level="2" class="font-display text-2xl! font-extrabold!">{{ __('Proposed new appointment') }}</flux:heading>
            <p class="font-bold">{{ $booking->replacement_at->timezone('Australia/Melbourne')->format('l j F Y, g:i a') }} {{ __('to') }} {{ $booking->replacement_at->addMinutes($booking->minutes)->timezone('Australia/Melbourne')->format('g:i a') }}</p>
            <p>{{ __('Your $20 deposit will carry over if you accept.') }}</p>
            @if ($booking->customerRescheduling())
                <p>{{ $booking->replacementTerms() }}</p>
                <p>{{ __('Once confirmed, you’ll need to cancel and book again to change the time. Cancelling within 24 hours may cost you some or all of your deposit.') }}</p>
            @endif
        @endif
        <p class="whitespace-pre-line">{{ $booking->customer_message }}</p>
        <p class="font-semibold">{{ __('Please respond by :time.', ['time' => $booking->response_due_at->timezone('Australia/Melbourne')->format('g:i a \o\n j F Y')]) }}</p>
        @if ($booking->response_type === 'information')
            <x-request-form id="booking-response" submit="reply" x-data="{ oversizedPhotos: [] }" class="w-full! py-0!">
                <flux:textarea wire:model="message" :label="__('Your reply')" rows="4" maxlength="5000" required
                    error:id="reply-error" aria-describedby="reply-error" />
                @include('livewire.job-fields', ['attachmentsOnly' => true])
                <flux:error name="submission" />
                @include('livewire.request-submit', ['showJobFeedback' => true, 'submitLabel' => __('Send reply')])
            </x-request-form>
        @elseif ($booking->replacement_at)
            <div class="flex flex-wrap gap-3 [&_[data-flux-button]]:min-h-12 [&_[data-flux-button]]:cursor-pointer [&_[data-flux-button]]:rounded-xl! [&_[data-flux-button]]:text-base! [&_[data-flux-button]]:font-bold!">
                <flux:button wire:click="respond('accept')" class="bg-sunshine! text-slate-950!">{{ __('Accept new time') }}</flux:button>
                @if ($booking->response_type === 'business' || $booking->customer_offers < $booking::MAX_CUSTOMER_OFFERS)
                    <flux:button wire:click="respond('another')" class="text-royal!">{{ __('Request another time') }}</flux:button>
                    <flux:button wire:click="respond('cancel')" wire:confirm="{{ __('Cancel your visit and request a full $20 refund?') }}">{{ __('Cancel for a full refund') }}</flux:button>
                @else
                    <flux:button wire:click="respond('decline')" wire:confirm="{{ __('Decline this time and cancel your visit for a full $20 refund?') }}">{{ __('Decline for a full refund') }}</flux:button>
                @endif
            </div>
        @endif
    @endif
</section>
