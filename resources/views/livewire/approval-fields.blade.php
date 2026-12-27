@use('App\Actions\QuoteLifecycle')

<flux:select wire:model.live="approvalMethod" :label="__('How did the customer approve?')" :placeholder="__('Choose a method')" required>
    @foreach ($approvalMethods ?? QuoteLifecycle::APPROVAL_METHODS as $value => $label)
        <flux:select.option :value="$value">{{ __($label) }}</flux:select.option>
    @endforeach
</flux:select>
<flux:textarea wire:model="approvalNotes" :label="$approvalMethod === 'other' ? __('Approval notes') : __('Approval notes (optional)')"
    :description="__('Only visible to administrators.')" rows="3" maxlength="1000" :required="$approvalMethod === 'other'" />
