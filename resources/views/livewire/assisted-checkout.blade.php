@use('App\Actions\BookingManagement')
@use('App\Actions\BookingSchedule')
@use('App\Actions\IssueAssistedBooking')

<form wire:submit="issueBooking" novalidate class="grid min-w-0 grid-cols-1 gap-4 border-t border-slate-200 pt-5 [&_[data-flux-checkbox]]:mt-0 [&_[data-flux-checkbox]]:self-center">
    <h3 class="font-display text-xl font-bold">{{ __('Customer approval and deposit') }}</h3>
    <flux:radio.group wire:model.live="bookingAction" :label="__('How would you like to proceed?')"
        class="gap-2 [&_[data-flux-radio]]:mt-0 [&_[data-flux-radio]]:self-center [&_[data-flux-radio]+[data-flux-label]]:min-h-11">
        @foreach (IssueAssistedBooking::OPTIONS as $key => $option)
            @if (filled($details->email) || in_array($key, ['cash', 'payid'], true))
                <flux:radio :value="$key" :label="__($option)" wire:key="booking-action-{{ $key }}" />
            @endif
        @endforeach
    </flux:radio.group>
    @if (blank($details->email))
        <p class="text-sm text-slate-700">{{ __('An email address is needed to send an approval or payment link.') }}</p>
    @endif
    @if ($bookingAction === 'offer')
        @php($deadline = BookingManagement::deadline($start)->timezone(BookingSchedule::ZONE))
        <div class="grid gap-2 rounded-xl bg-blue-50 p-4 text-sm wrap-anywhere">
            <p>{{ __('We’ll email :email to review the time and price. The customer will have 30 minutes to pay the deposit once they accept.', ['email' => $details->email]) }}</p>
            @if ($deadline->isFuture())
                <p>{{ __('We’ll hold the visit until :time Melbourne time unless you choose another deadline.', ['time' => $deadline->format('j F, g:i a')]) }}</p>
            @endif
        </div>
        <flux:input type="datetime-local" wire:model="replyBy" :label="$deadline->isFuture() ? __('Custom deadline (optional)') : __('Reply by (Melbourne time)')" />
    @elseif (in_array($bookingAction, ['link', 'cash', 'payid'], true))
        @include('livewire.approval-fields')
        <flux:checkbox wire:model="approvalConfirmed" :label="__('The customer agreed to this time and the $:total estimate.', ['total' => $this->labourPrice + $travelFee])" />
        @if ($bookingAction === 'link')
            <p class="rounded-xl bg-blue-50 p-4 text-sm wrap-anywhere">{{ __('We’ll email :email a secure link. The customer has 30 minutes to pay the $20 deposit.', ['email' => $details->email]) }}</p>
        @else
            <flux:checkbox wire:model="depositReceived" wire:key="received-{{ $bookingAction }}"
                :label="$bookingAction === 'cash' ? __('I received the $20 cash deposit.') : __('I checked our bank account and verified the $20 PayID deposit.')" />
            <p class="rounded-xl bg-blue-50 p-4 text-sm wrap-anywhere">
                {{ filled($details->email) ? __('We’ll email the booking confirmation to :email.', ['email' => $details->email]) : __('No email will be sent to the customer. Give them the booking reference.') }}
            </p>
        @endif
    @endif
    @if ($bookingAction === 'offer' || $start->lt(now()->addHours(4)))
        <p class="text-sm text-slate-700">{{ __('For urgent visits, allow 30 minutes to get ready after payment, plus travel time.') }}</p>
    @endif
    <flux:error name="submission" />
    <flux:error name="paymentMethod" />
    <flux:error name="schedule" />
    @if ($bookingAction)
        <flux:button type="submit" variant="primary" class="bg-sunshine! text-slate-950! hover:bg-yellow-300!">
            {{ match ($bookingAction) {
                'offer' => __('Send for approval'),
                'link' => __('Send deposit link'),
                default => __('Confirm booking'),
            } }}
        </flux:button>
    @endif
</form>
