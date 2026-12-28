@if ($action === 'approval')
    <form wire:submit="recordApproval" class="grid grid-cols-1 gap-4 border-t border-slate-200 pt-4 [&_[data-flux-checkbox]]:mt-0 [&_[data-flux-checkbox]]:self-center">
        <h3 id="approval-heading" tabindex="-1" class="font-bold">{{ __('Customer approval') }}</h3>
        @include('livewire.approval-fields')
        <x-confirmation-checkbox wire:model="approvalConfirmed" :label="__('The customer approved the $:total estimate.', ['total' => $quote->total()])" />
        <p class="text-sm text-slate-700">{{ __('A visit still needs to be booked separately.') }}</p>
        <flux:button variant="primary" type="submit" class="min-h-12 cursor-pointer rounded-xl! bg-sunshine! font-bold! text-slate-950! hover:bg-yellow-300!">
            {{ __('Confirm approval') }}
        </flux:button>
        <flux:button wire:click="cancelReview" type="button" variant="ghost" class="min-h-11 cursor-pointer font-bold! text-royal!">{{ __('Cancel') }}</flux:button>
    </form>
@elseif ($action === '')
    <flux:button wire:click="startApproval" data-form-action="approval" variant="primary" class="min-h-12 cursor-pointer rounded-xl! bg-sunshine! font-bold! text-slate-950! hover:bg-yellow-300!">
        {{ __('Record customer approval') }}
    </flux:button>
@endif
