<section class="grid gap-5 border-t border-slate-300 pt-6">
    <flux:heading level="2" class="font-display text-3xl! leading-tight font-extrabold! tracking-tight text-balance text-slate-950 @3xl/page:text-4xl!">
        {{ __('Where is the job?') }}
    </flux:heading>
    @if ($forVisit)
        @env('local')
            <div class="grid min-w-0 gap-2 rounded-xl bg-blue-50 p-4">
                <flux:select wire:model.live="travelScenario" :label="__('Travel test (local only)')" class="min-h-12 cursor-pointer text-base!">
                    <flux:select.option value="automatic">{{ __('Use the address') }}</flux:select.option>
                    <flux:select.option value="free">{{ __('Free travel (5 km)') }}</flux:select.option>
                    <flux:select.option value="paid">{{ __('$15 travel (15 km)') }}</flux:select.option>
                    <flux:select.option value="review">{{ __('Manual review (25 km)') }}</flux:select.option>
                </flux:select>
                <p class="text-pretty">{{ __('To test a deposit, choose free or $15 travel and a start time at least 4 hours away.') }}</p>
            </div>
        @endenv
    @endif
    <div x-data>
        <flux:field x-ref="streetAddress" wire:key="visit-address-{{ $manualAddress ? 'manual' : 'single' }}">
            <flux:label id="visit-address-label">{{ __('Street address') }}</flux:label>
            @if (! $manualAddress && $this->offersSuggestions())
                <flux:autocomplete wire:model.live.debounce.400ms="address" aria-labelledby="visit-address-label" aria-describedby="visit-address-error"
                    :filter="false" icon="map-pin" autocomplete="off" required :placeholder="($assisted ?? false) ? __('Start typing the job address') : __('Start typing your address')">
                    @foreach ($this->suggestions as $suggestion)
                        <flux:autocomplete.item wire:key="address-{{ $loop->index }}" class="min-h-11 cursor-pointer text-base!">{{ $suggestion }}</flux:autocomplete.item>
                    @endforeach
                    @if ($this->suggestions)
                        <div class="px-2 py-1 text-right text-xs text-[#5e5e5e]" translate="no">Google Maps</div>
                    @endif
                </flux:autocomplete>
            @else
                <flux:input wire:model.live.debounce.400ms="address" aria-labelledby="visit-address-label" aria-describedby="visit-address-error"
                    icon="map-pin" :autocomplete="($assisted ?? false) ? 'off' : 'street-address'" required
                    :placeholder="$manualAddress ? __('Unit, street number and street name') : __('Street, suburb and postcode')" />
            @endif
            <flux:error name="address" id="visit-address-error" />
        </flux:field>
        @if ($manualAddress)
            <div class="mt-4 grid gap-4 @min-[28rem]/page:grid-cols-[2fr_1fr]">
                <flux:input wire:model.live.debounce.400ms="suburb" error:id="suburb-error" aria-describedby="suburb-error"
                    :label="__('Suburb')" :autocomplete="($assisted ?? false) ? 'off' : 'address-level2'" required />
                <flux:input wire:model.live.debounce.400ms="postcode" error:id="postcode-error" aria-describedby="postcode-error"
                    :label="__('Postcode')" :autocomplete="($assisted ?? false) ? 'off' : 'postal-code'" inputmode="numeric" maxlength="4" required />
            </div>
        @endif
        <flux:link
            as="button"
            type="button"
            x-on:click="await $wire.$toggle('manualAddress'); $nextTick(() => $refs.streetAddress.querySelector('input:not([type=hidden])')?.focus())"
            class="min-h-11 cursor-pointer font-semibold text-royal!"
        >
            {{ $manualAddress ? __('Use a single address field') : __('Enter address manually') }}
        </flux:link>
    </div>
    @if ($forVisit)
        <flux:field>
            <flux:label>{{ __('Parking and access') }} <span class="font-sans font-medium">{{ __('(optional)') }}</span></flux:label>
            <flux:textarea wire:model.live.debounce.400ms="accessNotes" aria-describedby="access-notes-error" rows="2" :placeholder="__('Let us know about parking, stairs or gates.')" />
            <flux:error name="accessNotes" id="access-notes-error" />
        </flux:field>
    @endif
</section>
