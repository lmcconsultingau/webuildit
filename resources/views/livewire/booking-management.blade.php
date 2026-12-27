@use('App\Actions\BookingWork')
@use('App\Actions\BookingRefund')
@use('App\Models\BookingStage')
@use('App\Models\BookingRequest')

@if ($changeEnquiry)
    <div class="grid grid-cols-1 gap-3 wrap-anywhere">
        <h3 class="font-bold">{{ __('Customer request') }}</h3>
        <x-administration-enquiry-messages :enquiry="$changeEnquiry" />
    </div>
@endif
@foreach (array_reverse($booking->activity ?? []) as $entry)
    @if ($entry['actor'] === 'customer' && filled($entry['message']))
        <div wire:key="reply-{{ $loop->index }}">
            <h3 class="font-bold">{{ __('Customer reply') }}</h3>
            <p class="whitespace-pre-line">{{ $entry['message'] }}</p>
        </div>
    @endif
@endforeach
@if ($booking->customerRescheduling())
    <p>{{ __('Original time released: :date', ['date' => $booking->released_start_at->timezone('Australia/Melbourne')->format('j M Y, g:i a')]) }}</p>
    <p>{{ __('Replacement offers sent: :count of 2', ['count' => $booking->customer_offers]) }}</p>
@endif
@if ($booking->replacement_at)
    <p><strong>{{ __('Offered time') }}</strong><br>{{ $booking->replacement_at->timezone('Australia/Melbourne')->format('D j M Y, g:i a') }}</p>
@endif
@if ($booking->response_due_at)
    <p>{{ __('Waiting for a reply until :date.', ['date' => $booking->response_due_at->timezone('Australia/Melbourne')->format('j M Y, g:i a')]) }}</p>
    @if ($booking->customer_message)
        <p class="whitespace-pre-line">{{ $booking->customer_message }}</p>
    @endif
@elseif ($booking->response_type === 'follow_up')
    <p>{{ __('Contact the customer to arrange another time or issue a full refund.') }}</p>
@elseif ($booking->refund_parts && $booking->refund_status === 'review')
    <p>{{ __('Manage the remaining refund in Stripe. Check for pending refunds first. We’ll update the totals every 15 minutes, or you can check now without sending money.') }}</p>
@elseif (BookingRefund::canCheck($booking))
    <p>{{ __('Check whether Stripe has already refunded the deposit. This check won’t send money.') }}</p>
@elseif ($booking->refund_status === 'failed')
    <p>{{ __('Check the payment in Stripe before attempting another refund.') }}</p>
@elseif (in_array($booking->payment_method, ['stripe', 'card'], true) && in_array($booking->refund_status, ['processing', 'refunded'], true))
    <p role="status">{{ $booking->refund_status === 'refunded'
        ? __('Stripe confirmed the $:amount refund.', ['amount' => $booking->refund_amount])
        : __('Stripe is processing the $:amount refund. We’ll keep checking it automatically.', ['amount' => $booking->refund_amount]) }}</p>
@endif
@if ($booking->work_running_since || $booking->worked_seconds || $booking->work_finished_at || $booking->stage === BookingStage::OnHold)
    @include('livewire.booking-work')
@elseif (isset($options['start']) && ! $action)
    <p class="text-sm text-slate-700">{{ __('Start the timer when you arrive. Travel time is excluded.') }}</p>
@endif
<flux:error name="management" />
<div class="grid min-w-0 grid-cols-1 gap-3 empty:hidden [&_[data-flux-button]]:h-auto! [&_[data-flux-button]]:min-h-11 [&_[data-flux-button]]:cursor-pointer [&_[data-flux-button]]:rounded-xl! [&_[data-flux-button]]:py-2 [&_[data-flux-button]]:text-base! [&_[data-flux-button]]:font-bold! [&_[data-flux-button]]:whitespace-normal!">
    @if (! $action)
        @if (BookingRefund::canCheck($booking))
            <flux:button type="button" wire:click="checkRefundStatus" wire:loading.attr="disabled" class="border-royal! text-royal! hover:bg-blue-50!">
                {{ __('Check refund status') }}
            </flux:button>
            @if ($checkedRefundCount !== null)
                <p role="status">{{ __('Stripe shows no completed or pending refund. Confirm to return $:amount to the original payment method.', ['amount' => $booking->refund_amount]) }}</p>
                <flux:button type="button" wire:click="retryRefund" wire:loading.attr="disabled" class="bg-sunshine! text-slate-950! hover:bg-yellow-300!">
                    {{ __('Confirm $:amount refund', ['amount' => $booking->refund_amount]) }}
                </flux:button>
            @endif
        @endif
        @foreach ($options as $key => $label)
            <flux:button wire:key="manage-{{ $key }}" wire:click="{{ in_array($key, BookingWork::IMMEDIATE, true) ? 'track' : 'begin' }}('{{ $key }}')"
                @class([
                    'bg-sunshine! border-transparent! text-slate-950! hover:bg-yellow-300!' => $loop->first,
                    'border-royal! text-royal! hover:bg-blue-50!' => ! $loop->first,
                ])>{{ $label }}</flux:button>
        @endforeach
    @elseif (isset($options[$action]))
        <form wire:submit="save" wire:key="management-{{ $action }}" class="grid min-w-0 grid-cols-1 gap-4 border-t border-blue-200 pt-4 [&_[data-flux-control]:not([data-flux-checkbox])]:min-h-11 [&_[data-flux-checkbox]]:mt-0 [&_[data-flux-checkbox]]:self-center [&_[data-flux-checkbox]+[data-flux-label]]:min-h-11">
            <h3 class="font-display text-xl font-extrabold">{{ $options[$action] }}</h3>
            @if (in_array($action, ['start', 'resume'], true))
                <flux:callout variant="warning" icon="exclamation-triangle" role="alert"
                    :heading="$workWarning['heading']" :text="$workWarning['text']" />
                <p>{{ __('Only part of this job fits. Pause or finish work by the time shown. The timer is still stopped.') }}</p>
            @elseif ($action === 'switchDeposit')
                <flux:select wire:model="newDepositMethod" :label="__('How will the customer pay the deposit?')" :placeholder="__('Choose a payment method')" required>
                    <flux:select.option value="cash">{{ __('Cash') }}</flux:select.option>
                    <flux:select.option value="payid">{{ __('PayID outside Stripe') }}</flux:select.option>
                </flux:select>
                <p>{{ __('Wait for Stripe to close the online checkout before taking payment. The original link will stop accepting payments.') }}</p>
                <p>{{ __('Confirm receipt of the $:amount deposit by :time to keep this visit.', [
                    'amount' => BookingRequest::DEPOSIT, 'time' => $booking->payment_due_at->timezone('Australia/Melbourne')->format('g:i a'),
                ]) }}</p>
            @elseif ($action === 'confirmCash')
                <flux:checkbox wire:model="depositVerified" :label="__('I received the $20 cash deposit for this booking.')" />
                <flux:error name="depositVerified" />
            @elseif ($action === 'confirmPayId')
                <p>{{ __('Match the $:amount transfer to booking :reference before confirming the visit.', ['amount' => BookingRequest::DEPOSIT, 'reference' => $booking->customerReference()]) }}</p>
                <flux:checkbox wire:model="depositVerified" :label="__('I checked our bank account and verified the $20 PayID deposit.')" />
                <flux:error name="depositVerified" />
            @elseif ($action === 'extend')
                <flux:input type="number" min="1" max="1440" wire:model.live.blur="extraMinutes" :label="__('Extra minutes')" required />
                <flux:checkbox wire:model="customerApproved" :label="__('The customer has approved this extra time.')" />
                <flux:error name="customerApproved" />
                <p class="text-sm">{{ $booking->stage === BookingStage::OnHold
                    ? __('The timer will stay paused until you resume work.')
                    : __('If the timer has reached its limit, it will restart now. Time spent waiting for approval won’t be counted.') }}</p>
            @elseif ($action === 'finish')
                <p>{{ __('Confirm when you’ve finished cleanup and paperwork. This stops the timer and moves the visit to final payment.') }}</p>
            @elseif ($action === 'noShow')
                <p>{{ __('Record what happened when you arrived. This moves the booking to History. We’ll keep the $:amount deposit and charge nothing else.', ['amount' => BookingRequest::DEPOSIT]) }}</p>
                <flux:textarea wire:model="reason" :label="__('Private note')" rows="3" maxlength="1000" required />
            @elseif ($action === 'correctNoShow')
                <p>{{ __('This visit will no longer count as missed. The original note stays in the booking history.') }}</p>
                <flux:select wire:model.live="correction" :label="__('What should happen to the visit?')" :placeholder="__('Choose an option')" required>
                    @if ($canRestore)
                        <flux:select.option value="restore">{{ __('Restore the original visit') }}</flux:select.option>
                    @endif
                    <flux:select.option value="move">{{ __('Reschedule the visit') }}</flux:select.option>
                    <flux:select.option value="cancel">{{ __('Cancel and refund the $20 deposit') }}</flux:select.option>
                </flux:select>
                @if (! $canRestore)
                    <p class="text-sm">{{ __('The original appointment has ended. You can reschedule or cancel it.') }}</p>
                @elseif ($correction === 'restore')
                    <p>{{ __('We’ll check there’s still time for the full job. The deposit stays with the booking. Start the timer when you begin work.') }}</p>
                @endif
                <flux:textarea wire:model="reason" :label="__('Reason for correction (private)')" rows="3" maxlength="1000" required />
                <p class="text-sm">{{ filled($booking->details['email'] ?? null)
                    ? __('We’ll email the customer to confirm the correction.')
                    : __('There’s no email address on file. Please let the customer know directly.') }}</p>
            @elseif ($action === 'requestMove')
                <p>{{ __('This releases the appointment immediately and uses the customer’s one change. Their $20 deposit carries over.') }}</p>
                @include('livewire.approval-fields', ['approvalMethods' => $rescheduleMethods])
                <flux:checkbox wire:model="approvalConfirmed" :label="__('The customer agreed to release their appointment.')" />
                <flux:error name="approvalConfirmed" />
            @endif
            @if ($action === 'confirmMove' || ($action === 'correctNoShow' && $correction === 'move'))
                @if ($booking->stage === BookingStage::Confirmed)
                    <p>{{ __('Use this when we need to move the visit. It won’t count as the customer’s change.') }}</p>
                @endif
                <p>{{ $action === 'correctNoShow'
                    ? __('The $20 deposit carries over to the new time.')
                    : __('The $20 deposit carries over to the new time. No email will be sent.') }}</p>
                <p class="text-sm">{{ __('If the visit starts in less than four hours, allow 30 minutes to get ready, plus travel time.') }}</p>
                <flux:input type="datetime-local" wire:model.live.blur="visit" :label="__('New appointment in Melbourne time')" required />
                @include('livewire.approval-fields', ['approvalMethods' => $rescheduleMethods])
                <flux:checkbox wire:model="approvalConfirmed" :label="__('The customer agreed to this new time.')" />
                <flux:error name="approvalConfirmed" />
            @elseif ($action === 'approve' || $action === 'move')
                <flux:input type="datetime-local" wire:model="visit" :label="__('Appointment in Melbourne time')" required />
                @if ($action === 'approve')
                    <flux:select wire:model.live.number="minutes" :label="__('Duration')">
                        @for ($duration = 60; $duration <= 600; $duration += 30)
                            <flux:select.option :value="$duration">{{ BookingRequest::durationFor($duration) }}</flux:select.option>
                        @endfor
                    </flux:select>
                    <flux:input type="number" min="0" wire:model.live.blur="labour" :label="__('Labour ($)')" required />
                    <flux:input type="number" min="0" wire:model.live.blur="travel" :label="__('Travel ($)')" required />
                    @if ($labour !== null && $travel !== null)
                        <p class="flex justify-between font-bold">{{ __('Estimated total') }} <span>{{ '$'.($labour + $travel) }}</span></p>
                    @endif
                @elseif ($booking->customerRescheduling())
                    <p>{{ __('We’ll hold the new time for up to four working hours, allowing time to prepare and drive. If the customer doesn’t reply, we’ll cancel the visit and refund $20.') }}</p>
                @else
                    <p>{{ __('Use this when we need to move the visit. The original time stays reserved and the customer keeps their change allowance.') }}</p>
                @endif
                @unless ($booking->customerRescheduling())
                    <p class="text-sm">{{ __('By default, offers expire after 24 hours or two hours before the visit, whichever comes first.') }}</p>
                    @if ($action === 'approve')
                        <p class="text-sm">{{ __('For urgent visits, leave 30 minutes for payment, 30 minutes to get ready and enough time to drive after the reply deadline.') }}</p>
                    @else
                        <p class="text-sm">{{ __('For urgent changes, set the reply deadline early enough to allow 30 minutes to get ready and time to drive.') }}</p>
                    @endif
                    <flux:input type="datetime-local" wire:model="deadline" :label="__('Custom deadline (optional)')" />
                @endunless
            @elseif ($action === 'edit')
                <p>{{ __('Changes apply to this booking only.') }}</p>
                <flux:input wire:model="contact.firstName" :label="__('First name')" required />
                <flux:input wire:model="contact.lastName" :label="__('Last name')" required />
                <flux:input type="tel" wire:model="contact.mobile" :label="__('Mobile')" required />
                @php($emailRequired = ! $booking->isAssisted())
                <flux:input type="email" wire:model="contact.email" :label="$emailRequired ? __('Email') : __('Email (optional)')" :required="$emailRequired" />
                @if ($booking->canEditAddress())
                    <flux:input wire:model.live.blur="address" :label="__('Address')" required />
                    @if ($address !== $job['address'])
                        <flux:button type="button" icon="map" wire:click="checkTravel">{{ __('Check travel') }}</flux:button>
                        @if ($checkedAddress === $address)
                            <p>{{ $calculatedTravel === null ? __('Enter a custom travel fee. We couldn’t confirm a standard fee for this address.') : __('Calculated travel charge is $:amount.', ['amount' => $calculatedTravel]) }}</p>
                            <flux:input type="number" min="0" wire:model.live.blur="travel" :label="__('Travel ($)')" />
                            @if ($travel !== $booking->travel_fee)
                                <flux:checkbox wire:model="confirmPrice" :label="__('I confirm the new travel charge.')" />
                                <flux:error name="confirmPrice" />
                            @endif
                        @endif
                    @endif
                @else
                    <flux:input readonly :value="$job['address']" :label="__('Confirmed address')"
                        :description="__('Different address? Cancel this visit at the customer’s request and create a new booking. The usual cancellation and deposit rules apply.')" />
                @endif
                <flux:checkbox.group wire:model="services" :label="__('Services')">
                    <flux:checkbox value="flatpack" :label="__('Flatpack assembly')" />
                    <flux:checkbox value="setup" :label="__('Product setup')" />
                </flux:checkbox.group>
                <flux:textarea rows="4" wire:model="description" :label="__('Job description')" required />
                <flux:textarea rows="3" wire:model="accessNotes" :label="__('Parking and access')" />
                <flux:textarea rows="3" wire:model="links" :label="__('Product links, one per line')" />
            @elseif ($action === 'ask')
                <p>{{ __('No time will be held. We’ll send one reminder after three days and close the request after seven days without a reply.') }}</p>
            @elseif ($action === 'decline')
                <x-decline-reason :$reasons />
            @elseif ($action === 'cancel')
                @if ($booking->stage === BookingStage::CancellationRequested)
                    <p>{{ __('The customer requested cancellation on :date Melbourne time.', [
                        'date' => $booking->change_requested_at->timezone('Australia/Melbourne')->format('j M Y, g:i a'),
                    ]) }}</p>
                @elseif ($booking->stage !== BookingStage::RescheduleRequested)
                    <flux:select wire:model.live="cancellationBy" :label="__('Who requested the cancellation?')" :placeholder="__('Choose an option')" required>
                        <flux:select.option value="customer">{{ __('Customer') }}</flux:select.option>
                        <flux:select.option value="business">{{ __('We Build It') }}</flux:select.option>
                    </flux:select>
                    @if ($cancellationBy === 'customer')
                        <flux:input type="datetime-local" wire:model.live.blur="contactedAt" :label="__('When did the customer ask to cancel? (Melbourne time)')" required />
                    @endif
                @endif
                @if ($suggestedRefund !== null)
                    <p role="status">{{ __('Based on the notice given, the refund is $:amount.', ['amount' => $suggestedRefund]) }}</p>
                    <flux:input type="number" min="0" max="20" wire:model.live.blur="refund" :label="__('Refund ($)')" required />
                    @if ($refund !== $suggestedRefund)
                        <flux:textarea wire:model="reason" :label="__('Reason for override (private)')" rows="2" required />
                    @endif
                @elseif ($cancellationBy === 'business')
                    <p>{{ __('This will release the appointment and refund the full $20 deposit.') }}</p>
                @endif
            @elseif ($action === 'refund')
                <p>{{ $booking->payment_method === 'cash'
                    ? __('Only confirm after you have returned $:amount in cash.', ['amount' => $booking->refund_amount])
                    : __('Only confirm after you have returned $:amount through your banking app.', ['amount' => $booking->refund_amount]) }}</p>
            @elseif ($action === 'reopen')
                <p>{{ __('The request will return to Needs attention. No time will be reserved until you send a new offer.') }}</p>
            @elseif ($action === 'keep')
                <p>{{ __('The original appointment will remain confirmed.') }}</p>
            @endif
            @if (in_array($action, ['move', 'decline', 'ask', 'keep'], true) || ($action === 'cancel' && $cancellationBy))
                <flux:textarea wire:model="message" rows="5" :label="__('Message to customer')" required />
            @endif
            <flux:error name="schedule" />
            <flux:button type="submit" variant="primary" :disabled="($action === 'cancel' && $cancellationBy !== 'business' && $suggestedRefund === null) || ($action === 'correctNoShow' && ! $correction)" class="bg-sunshine! text-slate-950! hover:bg-yellow-300!">
                {{ match ($action) {
                    'start' => __('I understand. Start work'), 'resume' => __('I understand. Resume work'),
                    'correctNoShow' => match ($correction) {
                        'restore' => __('Restore visit'), 'move' => __('Confirm new time'),
                        'cancel' => __('Cancel visit and refund $20'), default => __('Confirm correction'),
                    },
                    'extend' => __('Add approved time'), 'finish' => __('Confirm finish'), 'noShow' => __('Confirm no show'),
                    'approve', 'move' => __('Send offer'), 'confirmMove' => __('Confirm new time'),
                    'ask' => __('Send request'), 'cancel' => __('Confirm cancellation'),
                    'requestMove' => __('Release appointment'), 'keep' => __('Keep original time'), 'decline' => __('Confirm decline'), 'refund' => __('Refund sent'),
                    'switchDeposit' => __('Close online checkout'), 'confirmCash', 'confirmPayId' => __('Confirm booking'),
                    'reopen' => __('Reopen request'), default => __('Save changes'),
                } }}
            </flux:button>
            <flux:button type="button" variant="ghost" wire:click="begin('')">{{ __('Go back') }}</flux:button>
        </form>
    @endif
</div>
