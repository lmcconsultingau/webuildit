@props(['reasons'])

<flux:select wire:model.live="reason" :label="__('Reason')" required>
    <flux:select.option value="">{{ __('Choose a reason') }}</flux:select.option>
    @foreach ($reasons as $key => $label)
        <flux:select.option :value="$key">{{ __($label) }}</flux:select.option>
    @endforeach
</flux:select>
