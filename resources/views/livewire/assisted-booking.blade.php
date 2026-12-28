@use('App\Actions\BookingSchedule')

@if ($step === 'schedule')
    @php
        $start = $this->proposedStart;
        $reasons = $this->reviewReasons($start);
    @endphp
    <div class="rounded-2xl bg-blue-50 p-5">
        <p class="text-lg font-bold">{{ $details->firstName }} {{ $details->lastName }}</p>
        <p>{{ $this->visitAddress }}</p>
    </div>
    <flux:card class="rounded-2xl!">
        <form wire:submit="reviewVisit" class="grid grid-cols-1 gap-6" novalidate>
            @include('livewire.booking-schedule', ['assisted' => true, 'labour' => $this->labourPrice])

            @if ($reasons)
                <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('Review needed')">
                    @foreach ($reasons as $reason)
                        <flux:callout.text>{{ $reason }}</flux:callout.text>
                    @endforeach
                </flux:callout>
            @endif
            <flux:button type="button" wire:click="adjustVisit" icon="adjustments-horizontal" class="w-full text-royal! @sm/page:w-fit">
                {{ $quoteReference ? __('Set a time manually') : __('Adjust time and price') }}
            </flux:button>
            <div class="flex flex-wrap justify-between gap-3">
                <flux:button type="button" wire:click="editJob" icon="arrow-left" class="border-royal! text-royal! hover:bg-blue-50!">{{ __('Back to job details') }}</flux:button>
                <flux:button type="submit" variant="primary" icon:trailing="arrow-right" class="bg-sunshine! text-slate-950! hover:bg-yellow-300!">
                    {{ __('Review booking') }}
                </flux:button>
            </div>
        </form>
    </flux:card>
@elseif ($step === 'adjust')
    <flux:card class="grid min-w-0 grid-cols-1 gap-4">
        <flux:heading level="2">{{ __('Proposed visit') }}</flux:heading>
        <form wire:submit="previewAdjustment" novalidate class="grid min-w-0 grid-cols-1 gap-4 [&_[data-flux-checkbox]]:mt-0 [&_[data-flux-checkbox]]:self-center [&_[data-flux-checkbox]+[data-flux-label]]:min-h-11">
            <p>{{ __('All times are in Melbourne time. We’ll check the calendar and travel time before you approve any exceptions.') }}</p>
            <flux:input type="date" wire:model.live="visitDate" :min="now(BookingSchedule::ZONE)->toDateString()" :label="__('Visit date')" required
                error:id="visit-date-error" aria-describedby="visit-date-error" />
            <flux:time-picker wire:model.live="startTime" type="input" locale="en-AU" time-format="12-hour" :label="__('Start time')" required
                error:id="visit-start-error" role="group"
                x-init="$el.querySelectorAll('ui-time-picker-trigger input').forEach(input => input.setAttribute('aria-describedby', 'visit-start-error'))" />
            @if ($quoteReference)
                <p>{{ __('The duration and price match the accepted quote.') }}</p>
                <x-quote-estimate :$minutes :labour="$this->labourPrice" :travel="$travelFee" :$metres />
            @else
                @include('livewire.estimate-fields', ['visitPricing' => true])
            @endif
            <flux:button type="submit" variant="primary" icon:trailing="arrow-right" class="bg-sunshine! text-slate-950! hover:bg-yellow-300!">
                {{ __('Review booking') }}
            </flux:button>
            <flux:button type="button" wire:click="editSchedule" variant="ghost" class="text-royal!">
                {{ $quoteReference ? __('Back to available times') : __('Use standard pricing') }}
            </flux:button>
        </form>
    </flux:card>
@else
    @php
        $start = $this->proposedStart;
        $reasons = $this->visitWarnings;
        $conflicts = $this->visitConflicts;
    @endphp
    <flux:card class="grid grid-cols-1 gap-4"
        x-init="$watch('$wire.exceptionApproval', approved => approved && $nextTick(() => $refs.approvalStatus?.focus()))">
        <flux:heading level="2">{{ __('Proposed visit') }}</flux:heading>
        @if (! $needsHelp)
            @if ($start)
                <div class="grid gap-2">
                    <p class="flex items-center gap-2">
                        <flux:icon.calendar-days class="size-5 shrink-0 text-royal" />
                        {{ $start->format('l j F Y') }}
                    </p>
                    <p class="flex items-center gap-2">
                        <flux:icon.clock class="size-5 shrink-0 text-royal" />
                        {{ $start->format('g:i a').' '.__('to').' '.$start->addMinutes($minutes)->format('g:i a') }}
                    </p>
                </div>
            @else
                <flux:callout variant="warning" :heading="__('This time is no longer available. Choose another time.')" />
            @endif
            @if ($travelFee !== null)
                <x-quote-estimate :$minutes :labour="$this->labourPrice" :travel="$travelFee" :$metres :show-deposit="$start && ! $conflicts && (! $reasons || $exceptionApproval)" />
            @else
                <dl class="grid gap-3">
                    @include('livewire.booking-costs', ['labour' => $this->labourPrice])
                </dl>
            @endif
        @endif
        @if ($conflicts)
            <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('Choose another time')" role="alert">
                @foreach ($conflicts as $conflict)
                    <flux:callout.text>{{ $conflict }}</flux:callout.text>
                @endforeach
            </flux:callout>
        @elseif ($reasons)
            <flux:callout variant="warning" icon="exclamation-triangle" :heading="$exceptionApproval ? __('Exceptions approved') : __('Review needed')">
                @foreach ($reasons as $reason)
                    <flux:callout.text>{{ $reason }}</flux:callout.text>
                @endforeach
            </flux:callout>
            @if ($exceptionApproval)
                <div x-ref="approvalStatus" role="status" tabindex="-1" aria-labelledby="approval-status" aria-describedby="approval-hint" class="grid gap-2 text-sm">
                    <flux:badge id="approval-status" color="green" icon="check" class="w-fit">{{ __('Approved by you') }}</flux:badge>
                    <p class="whitespace-pre-line wrap-anywhere">{{ $exceptionApproval['reason'] }}</p>
                    <p id="approval-hint">{{ __('Editing the visit will clear this approval.') }}</p>
                </div>
            @elseif ($start && $travelFee !== null)
                <form wire:submit="approveExceptions" novalidate class="grid grid-cols-1 gap-4 [&_[data-flux-checkbox]]:mt-0 [&_[data-flux-checkbox]]:self-center">
                    <flux:textarea wire:model="overrideReason" :label="__('Reason for approval (private)')" rows="2" maxlength="1000" required
                        error:id="override-reason-error" aria-describedby="override-reason-error" />
                    <x-confirmation-checkbox wire:model="overrideConfirmed" :label="__('I’ve checked the schedule and approve the exceptions listed above.')" />
                    <flux:button type="submit" variant="primary" class="bg-sunshine! text-slate-950! hover:bg-yellow-300!">{{ __('Approve exceptions') }}</flux:button>
                    <p class="text-sm text-slate-700">{{ __('This records your approval only. The customer still needs to agree to the visit.') }}</p>
                </form>
            @endif
        @endif
        <flux:error name="exceptions" />
        <flux:button wire:click="adjustVisit" class="border-royal! text-royal! hover:bg-blue-50!">
            {{ $quoteReference ? __('Set a time manually') : __('Adjust time and price') }}
        </flux:button>
        @unless ($manualVisit)
            <flux:button wire:click="editSchedule" variant="ghost" class="text-royal!">{{ $quoteReference ? __('Edit date and time') : __('Edit duration, date and time') }}</flux:button>
        @endunless
        <p class="rounded-xl bg-blue-50 p-4 text-sm">{{ __('This draft doesn’t reserve a time or contact the customer. Customer approval and payment details aren’t saved in drafts.') }}</p>
        @if ($start && ! $conflicts && $travelFee !== null && (! $reasons || $exceptionApproval))
            @include('livewire.assisted-checkout')
        @endif
    </flux:card>
@endif
