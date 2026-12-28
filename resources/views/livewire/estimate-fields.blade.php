@use('App\Models\BookingRequest')

<flux:select wire:model.live.number="minutes" :label="__('Estimated duration')">
    @for ($duration = 60; $duration <= 600; $duration += 30)
        <flux:select.option wire:key="duration-{{ $duration }}" :value="$duration">{{ BookingRequest::durationFor($duration) }}</flux:select.option>
    @endfor
</flux:select>
<div class="grid gap-3 rounded-xl bg-blue-50 p-4">
    <p class="flex justify-between gap-2" aria-live="polite">
        {{ __('Standard labour') }} <strong>{{ '$'.BookingRequest::labourFor($minutes) }}</strong>
    </p>
    <flux:checkbox wire:model.live="customLabour" :label="__('Custom labour price')" />
    <div x-cloak x-bind:hidden="!$wire.customLabour">
        <flux:input wire:key="custom-price" type="number" wire:model.live.debounce.400ms="labour" min="0" max="65535"
            x-bind:disabled="!$wire.customLabour" x-bind:required="$wire.customLabour"
            :label="__('Labour ($)')" error:id="labour-error" aria-describedby="labour-error" />
    </div>
</div>
@php
    $travelHint = match (true) {
        ! isset($metres) => __('Distance unknown. Enter the travel charge.'),
        BookingRequest::travelFeeFor($metres) === null => __('Over 20 km. Enter the travel charge.'),
        default => null,
    };
@endphp
<flux:input type="number" wire:model.live.debounce.400ms="travel" min="0" max="65535" required :label="__('Travel ($)')"
    :description="$travelHint" description:id="travel-hint" error:id="travel-error"
    :aria-describedby="$travelHint ? 'travel-hint travel-error' : 'travel-error'" />
@unless ($visitPricing ?? false)
    <flux:textarea wire:model.live.debounce.400ms="message" rows="4" maxlength="5000" :label="__('Message to customer (optional)')"
        error:id="message-error" aria-describedby="message-error" />
@endunless
