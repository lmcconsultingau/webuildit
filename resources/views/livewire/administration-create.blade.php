<div x-init="$watch('$wire.step', () => $nextTick(() => $el.querySelector('h2[tabindex]')?.focus()))"
    class="grid grid-cols-1 gap-6 [--color-accent:var(--color-royal)] [--color-accent-content:var(--color-royal)] [&_button:enabled]:cursor-pointer [&_[data-flux-button]]:min-h-11 [&_[data-flux-button]]:rounded-xl! [&_[data-flux-button]]:font-bold! [&_[data-flux-control]:not([data-flux-checkbox],[data-flux-radio])]:min-h-12">
    <header class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <p class="mb-1 font-bold text-royal">{{ __('Administration') }}</p>
            <flux:heading level="1" class="font-display text-4xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-5xl!">
                {{ $heading }}
            </flux:heading>
            @php($hasDraft = $draftId && ! $draftConflict && ! $this->quoteUnavailable)
            @php($savedMessage = $step === 'visit' ? __('Visit details saved') : __('Draft saved'))
            <span role="status" class="sr-only">
                @if ($hasDraft)
                    <span wire:key="draft-saved-{{ $draftRevision }}">{{ $savedMessage }}</span>
                @endif
            </span>
        </div>
        @if ($hasDraft)
            <div class="flex flex-wrap items-center gap-3">
                @if ($step === 'visit')
                    <flux:badge aria-hidden="true" color="green" icon="check">{{ $savedMessage }}</flux:badge>
                @else
                    <span aria-hidden="true" wire:dirty.remove>
                        <flux:badge color="green" icon="check">{{ $savedMessage }}</flux:badge>
                    </span>
                    <span wire:dirty>{{ __('Saving…') }}</span>
                @endif
                <flux:button wire:click="finishLater" wire:loading.attr="disabled" wire:target="photos" class="border-royal! text-royal! hover:bg-blue-50!">
                    {{ __('Finish later') }}
                </flux:button>
            </div>
        @endif
    </header>

    @if ($this->quoteUnavailable)
        <flux:callout variant="warning" role="group" tabindex="-1" x-init="$nextTick(() => $el.focus())"
            aria-labelledby="unavailable-quote-heading" aria-describedby="unavailable-quote-message">
            <flux:callout.heading id="unavailable-quote-heading">{{ __('This quote is no longer available for booking') }}</flux:callout.heading>
            <p id="unavailable-quote-message">{{ __('It may have changed, expired or already been booked. Check the quote before continuing.') }}</p>
        </flux:callout>
        <flux:button :href="$this->sourceQuote ? route('administration.quotes.show', $this->sourceQuote) : route('administration.quotes')" icon="arrow-left" class="w-fit border-royal! text-royal!">
            {{ __('Back to quotes') }}
        </flux:button>
    @elseif ($draftConflict)
        <flux:callout variant="warning" role="group" tabindex="-1" x-init="$nextTick(() => $el.focus())"
            aria-labelledby="draft-conflict-heading" aria-describedby="draft-conflict-message">
            <flux:callout.heading id="draft-conflict-heading">{{ __('Your changes weren’t saved') }}</flux:callout.heading>
            <p id="draft-conflict-message">{{ __('This draft has changed or expired. Return to My drafts to check the latest version.') }}</p>
        </flux:callout>
        <flux:button :href="route($booking ? 'administration.bookings' : 'administration.quotes')" icon="arrow-left" class="w-fit border-royal! text-royal! hover:bg-blue-50!">{{ __('Back to my drafts') }}</flux:button>
    @elseif ($step === 'search')
        <flux:card wire:key="customer-search" class="grid grid-cols-1 gap-5 rounded-2xl!">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <flux:heading level="2" tabindex="-1" class="font-display text-2xl! font-extrabold! tracking-tight text-slate-950 focus:outline-none">
                    {{ __('Find a customer') }}
                </flux:heading>
                <flux:button wire:click="enterManually" icon="user-plus" class="border-royal! text-royal! hover:bg-blue-50!">
                    {{ __('Enter details manually') }}
                </flux:button>
            </div>
            <x-administration-search submit="searchCustomers" :label="__('Search customers by name, email or mobile')"
                :placeholder="__('Name, email or mobile')" input-class="rounded-xl!" class="grid grid-cols-1 items-start gap-3 @md/page:grid-cols-[1fr_auto]">
                <flux:button type="submit" variant="primary" class="min-h-12! bg-sunshine! text-slate-950! hover:bg-yellow-300!">{{ __('Search') }}</flux:button>
            </x-administration-search>
            <div role="status" class="text-slate-700">
                @if ($term === '')
                    {{ __('Search previous bookings, quotes, enquiries and registered accounts.') }}
                @elseif (! $total)
                    {{ __('No customers found for “:term”. Try another search or enter their details manually.', ['term' => $term]) }}
                @else
                    {{ trans_choice('1 customer found for “:term”|:count customers found for “:term”', $total, ['term' => $term]) }}
                @endif
            </div>
            @if ($matches)
                <ul class="divide-y divide-slate-200 border-t border-slate-200">
                    @foreach ($matches as $index => $match)
                        @php($contact = $match['details'])
                        <li wire:key="match-{{ $page }}-{{ $index }}" class="grid min-w-0 grid-cols-1 items-center gap-3 py-4 last:pb-0 @xl/page:grid-cols-[minmax(0,1fr)_auto]">
                            <div class="grid min-w-0 grid-cols-1 gap-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <strong class="font-display text-lg font-extrabold">{{ $contact['firstName'] }} {{ $contact['lastName'] }}</strong>
                                    @if ($match['verified'])
                                        <flux:badge color="green" size="sm">{{ __('Verified account') }}</flux:badge>
                                    @endif
                                </div>
                                <div class="flex flex-wrap gap-x-5 gap-y-1 text-slate-700">
                                    @if ($contact['mobile'])
                                        <span>{{ preg_replace('/^\+614(\d{2})(\d{3})(\d{3})$/', '04$1 $2 $3', $contact['mobile']) }}</span>
                                    @endif
                                    <span>{{ $contact['email'] }}</span>
                                </div>
                            </div>
                            <flux:button wire:click="selectCustomer({{ $index }})" wire:loading.attr="disabled" icon:trailing="arrow-right" class="border-royal! text-royal! hover:bg-blue-50!">
                                {{ __('Select') }} <span class="sr-only">{{ $contact['firstName'] }} {{ $contact['lastName'] }}</span>
                            </flux:button>
                        </li>
                    @endforeach
                </ul>
                @if ($lastPage > 1)
                    <div class="flex flex-wrap items-center justify-between gap-2"
                        x-on:click.capture="if ($event.target.closest('[aria-disabled=true]')) $event.stopPropagation()">
                        <flux:button wire:click="changePage(-1)" :aria-disabled="$page === 1 ? 'true' : 'false'" class="aria-disabled:cursor-not-allowed! aria-disabled:opacity-50">{{ __('Previous') }}</flux:button>
                        <span role="status">{{ __('Page :page of :last', ['page' => $page, 'last' => $lastPage]) }}</span>
                        <flux:button wire:click="changePage(1)" :aria-disabled="$page === $lastPage ? 'true' : 'false'" class="aria-disabled:cursor-not-allowed! aria-disabled:opacity-50">{{ __('Next') }}</flux:button>
                    </div>
                @endif
            @endif
        </flux:card>
    @elseif ($step === 'details')
        <flux:card wire:key="customer-details" class="rounded-2xl!">
            <form wire:submit="useCustomer" class="grid grid-cols-1 gap-6" novalidate>
                @include('livewire.contact-fields', ['assisted' => true, 'detailsHeading' => __('Customer details')])

                @if ($addresses && ! $jobStarted)
                    <flux:select wire:model.live="address" :label="__('Job address')">
                        @foreach ($addresses as $index => $previous)
                            <flux:select.option wire:key="address-{{ $index }}" :value="$previous">{{ $previous }}</flux:select.option>
                        @endforeach
                        <flux:select.option value="">{{ __('Use a new address for this job') }}</flux:select.option>
                    </flux:select>
                @endif
                <p class="text-sm text-slate-700">{{ __('Changes here won’t update the customer’s account or previous requests.') }}</p>
                <div class="flex flex-wrap justify-between gap-3">
                    @if (! $jobStarted)
                        <flux:button type="button" wire:click="changeCustomer" icon="arrow-left" class="border-royal! text-royal! hover:bg-blue-50!">{{ __('Back to search') }}</flux:button>
                    @endif
                    <flux:button type="submit" variant="primary" icon:trailing="check" class="bg-sunshine! text-slate-950! hover:bg-yellow-300!">{{ __('Use customer details') }}</flux:button>
                </div>
            </form>
        </flux:card>
    @elseif ($step === 'selected')
        <flux:card wire:key="selected-customer" class="grid grid-cols-1 gap-4 rounded-2xl!">
            <div class="flex flex-wrap items-center gap-3">
                <flux:heading level="2" tabindex="-1" class="font-display text-2xl! font-extrabold! text-slate-950 focus:outline-none">{{ __('Selected customer') }}</flux:heading>
                <flux:badge :color="$accountId ? 'green' : 'zinc'">{{ $accountId ? __('Verified account') : __('Guest') }}</flux:badge>
            </div>
            <div class="grid grid-cols-1 gap-1">
                <strong class="text-lg">{{ $details->firstName }} {{ $details->lastName }}</strong>
                <p>{{ $details->mobile }}</p>
                <p>{{ $details->email ?: __('No email address provided') }}</p>
                @if ($address)
                    <p>{{ $address }}</p>
                @endif
            </div>
            <div class="flex flex-wrap gap-3">
                <flux:button wire:click="editCustomer" class="border-royal! text-royal! hover:bg-blue-50!">{{ __('Edit details') }}</flux:button>
                <flux:button wire:click="changeCustomer">{{ __('Change customer') }}</flux:button>
                <flux:button wire:click="editJob" variant="primary" icon:trailing="arrow-right" class="bg-sunshine! text-slate-950! hover:bg-yellow-300! @xl/page:ms-auto">
                    {{ __('Continue to job details') }}
                </flux:button>
            </div>
            <p class="text-sm text-slate-700">{{ $booking ? __('No time has been reserved and the customer hasn’t been contacted.') : __('The customer hasn’t been contacted.') }}</p>
        </flux:card>
    @else
        @include('livewire.assisted-job')
    @endif
</div>

@include('partials.form-error-focus')
