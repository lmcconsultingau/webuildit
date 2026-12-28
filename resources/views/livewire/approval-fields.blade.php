@use('App\Actions\QuoteLifecycle')

<flux:select wire:model.live="approvalMethod" :label="__('How did the customer approve?')" :placeholder="__('Choose a method')" required
    error:id="approval-method-error" aria-describedby="approval-method-error">
    @foreach ($approvalMethods ?? QuoteLifecycle::APPROVAL_METHODS as $value => $label)
        <flux:select.option :value="$value">{{ __($label) }}</flux:select.option>
    @endforeach
</flux:select>
<flux:field>
    <flux:label x-text="$wire.approvalMethod === 'other' ? @js(__('Approval notes')) : @js(__('Approval notes (optional)'))" />
    <flux:description id="approval-notes-hint">{{ __('Only visible to administrators.') }}</flux:description>
    <flux:textarea wire:model="approvalNotes" x-bind:required="$wire.approvalMethod === 'other'"
        rows="3" maxlength="1000" aria-describedby="approval-notes-hint approval-notes-error" />
    <flux:error name="approvalNotes" id="approval-notes-error" />
</flux:field>
