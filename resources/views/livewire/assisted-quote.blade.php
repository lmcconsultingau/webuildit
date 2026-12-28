@use('App\Actions\IssueAssistedQuote')
@use('App\Actions\QuoteLifecycle')

<flux:card class="grid grid-cols-1 gap-4">
    <flux:heading level="2">{{ __('Estimate') }}</flux:heading>
    @if ($step === 'pricing')
        <form wire:submit="previewEstimate" novalidate class="grid grid-cols-1 gap-4 [&_[data-flux-checkbox]]:mt-0 [&_[data-flux-checkbox]]:self-center [&_[data-flux-checkbox]+[data-flux-label]]:min-h-11">
            @include('livewire.estimate-fields')
            <flux:button type="submit" variant="primary" icon:trailing="arrow-right" class="bg-sunshine! text-slate-950! hover:bg-yellow-300!">
                {{ __('Preview estimate') }}
            </flux:button>
        </form>
    @else
        <x-quote-estimate :minutes="$estimate['minutes']" :labour="$estimate['labour']" :travel="$estimate['travel']" :$metres show-deposit />
        @if (filled($message))
            <p class="rounded-xl bg-blue-50 p-4 whitespace-pre-line">{{ $message }}</p>
        @endif
        <flux:button wire:click="editEstimate" class="border-royal! text-royal! hover:bg-blue-50!">{{ __('Edit estimate') }}</flux:button>
        <form wire:submit="issueQuote" class="grid grid-cols-1 gap-4 border-t border-slate-200 pt-4">
            <flux:radio.group wire:model.live="delivery" :label="__('How will the customer receive the quote?')"
                error:id="delivery-error" aria-describedby="delivery-error"
                x-on:focus.capture="if (!$el.contains($event.relatedTarget)) $event.stopPropagation()"
                class="gap-3 [&_[data-flux-radio]]:mt-0 [&_[data-flux-radio]]:self-center [&_[data-flux-radio]+[data-flux-label]]:min-h-11">
                @foreach (IssueAssistedQuote::METHODS as $value => $label)
                    @if ($value !== 'email' || filled($details->email))
                        <flux:radio :value="$value" :label="__($label)" wire:key="delivery-{{ $value }}" />
                    @endif
                @endforeach
            </flux:radio.group>
            @if (blank($details->email))
                <flux:link as="button" type="button" wire:click="editCustomer" class="min-h-11 text-start font-bold text-royal!">{{ __('Add an email address to send a private link') }}</flux:link>
            @endif
            <div aria-live="polite" class="grid gap-2 rounded-xl bg-blue-50 p-4 text-sm">
                <p x-bind:hidden="!!$wire.delivery">{{ __('This draft hasn’t been shared with the customer.') }}</p>
                @if (filled($details->email))
                    <p x-cloak x-bind:hidden="$wire.delivery !== 'email'">{{ __('We’ll email a private link to :email so the customer can review and respond.', ['email' => $details->email]) }}</p>
                @endif
                <p x-cloak x-bind:hidden="$wire.delivery !== 'print'">{{ __('You can print the quote on the next screen. We won’t send an email.') }}</p>
                <p x-cloak x-bind:hidden="$wire.delivery !== 'verbal'">{{ __('Choose this when you’ve told the customer the price. We won’t send an email.') }}</p>
                <p>{{ __('The quote will be valid for :days days. Creating it won’t record approval or book a visit.', ['days' => QuoteLifecycle::VALID_DAYS]) }}</p>
            </div>
            <flux:error name="submission" />
            <flux:button type="submit" variant="primary" class="bg-sunshine! text-slate-950! hover:bg-yellow-300!">
                <span x-bind:hidden="!!$wire.delivery">{{ __('Create quote') }}</span>
                @if (filled($details->email))
                    <span x-cloak x-bind:hidden="$wire.delivery !== 'email'">{{ __('Create and email quote') }}</span>
                @endif
                <span x-cloak x-bind:hidden="$wire.delivery !== 'print'">{{ __('Create quote for printing') }}</span>
                <span x-cloak x-bind:hidden="$wire.delivery !== 'verbal'">{{ __('Record verbal quote') }}</span>
            </flux:button>
        </form>
    @endif
</flux:card>
