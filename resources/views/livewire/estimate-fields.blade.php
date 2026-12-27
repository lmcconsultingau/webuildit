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
    @if ($customLabour)
        <flux:input wire:key="custom-price" type="number" wire:model.live.debounce.400ms="labour" min="0" max="65535" required :label="__('Labour ($)')" />
    @endif
</div>
<flux:input type="number" wire:model.live.debounce.400ms="travel" min="0" max="65535" required :label="__('Travel ($)')"
    :description="match (true) {
        ! isset($metres) => __('Distance unknown. Enter the travel charge.'),
        BookingRequest::travelFeeFor($metres) === null => __('Over 20 km. Enter the travel charge.'),
        default => null,
    }" />
@unless ($visitPricing ?? false)
    <flux:textarea wire:model.live.debounce.400ms="message" rows="4" maxlength="5000" :label="__('Message to customer (optional)')" />
@endunless
