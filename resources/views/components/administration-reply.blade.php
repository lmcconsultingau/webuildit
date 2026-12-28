@props(['editing', 'preview', 'email', 'canResolve' => false])

@if ($editing)
    <div wire:key="customer-reply" class="grid grid-cols-1 gap-4 border-t border-slate-200 pt-4">
        <flux:heading level="3" id="reply-heading" tabindex="-1">
            {{ $preview !== null ? __('Reply preview') : __('Reply to customer') }}
        </flux:heading>
        @if ($preview !== null)
            <div wire:key="reply-preview" class="grid grid-cols-1 gap-4">
                <p class="text-sm text-slate-700">{{ __('Send to') }} <strong>{{ $email }}</strong></p>
                <p class="rounded-xl bg-blue-50 p-4 wrap-anywhere whitespace-pre-line">{{ $preview }}</p>
                <p class="text-sm text-slate-700">{{ __('We’ll email the customer a secure link to read your reply.') }}</p>
                <flux:button wire:click="sendReview" variant="primary" class="min-h-12 cursor-pointer rounded-xl! bg-sunshine! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
                    {{ __('Send reply') }}
                </flux:button>
                @if ($canResolve)
                    <flux:button wire:click="sendReview(true)" class="min-h-12 cursor-pointer rounded-xl! border-royal! font-display text-base! font-bold! text-royal! hover:bg-blue-50!">
                        {{ __('Send and resolve') }}
                    </flux:button>
                @endif
                <flux:button wire:click="editReview" :variant="$canResolve ? 'ghost' : 'outline'"
                    @class(['min-h-12 cursor-pointer rounded-xl! font-display text-base! font-bold! text-royal! hover:bg-blue-50!', 'border-royal!' => ! $canResolve])>
                    {{ __('Edit reply') }}
                </flux:button>
            </div>
        @else
            <form wire:key="reply-form" wire:submit="previewReview" class="grid grid-cols-1 gap-4 [&_[data-flux-control]]:text-base!">
                <flux:textarea wire:model="message" rows="5" maxlength="5000" required :label="__('Your reply')"
                    error:id="reply-error" aria-describedby="reply-error" />
                <flux:button type="submit" variant="primary" class="min-h-12 cursor-pointer rounded-xl! bg-sunshine! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
                    {{ __('Preview reply') }}
                </flux:button>
                <flux:button type="button" wire:click="cancelReview" variant="ghost" class="min-h-11 cursor-pointer font-bold! text-royal!">
                    {{ __('Cancel') }}
                </flux:button>
            </form>
        @endif
        <flux:error name="review" />
    </div>
@else
    <flux:button wire:click="replyToCustomer" data-form-action="reply" variant="primary" class="min-h-12 cursor-pointer rounded-xl! bg-sunshine! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
        {{ __('Reply to customer') }}
    </flux:button>
@endif
