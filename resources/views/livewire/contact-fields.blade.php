<section aria-labelledby="details-heading" class="grid gap-6 @3xl/page:gap-7">
    <div>
        <flux:heading id="details-heading" level="2" tabindex="-1" class="focus:outline-none font-display text-3xl! leading-tight font-extrabold! tracking-tight text-slate-950 @3xl/page:text-4xl! @5xl/page:text-5xl!">
            {{ $detailsHeading ?? __('Your details') }}
        </flux:heading>
        @if (auth()->guest() && ! ($lockEmail ?? false))
            <p class="mt-2 text-lg @3xl/page:text-xl">
                {{ $guestHint }}
                <flux:link as="button" type="button" wire:click="{{ $loginAction }}" wire:loading.attr="disabled" wire:target="photos" class="cursor-pointer font-semibold text-royal!">{{ __('Log in') }}</flux:link>
            </p>
        @endif
    </div>

    <div class="grid gap-6 @min-[32rem]/page:grid-cols-2">
        <flux:input wire:model.live.debounce.400ms="details.firstName" error:id="first-name-error" aria-describedby="first-name-error"
            :label="__('First name')" :autocomplete="($assisted ?? false) ? 'off' : 'given-name'" required />
        <flux:input wire:model.live.debounce.400ms="details.lastName" error:id="last-name-error" aria-describedby="last-name-error"
            :label="__('Last name')" :autocomplete="($assisted ?? false) ? 'off' : 'family-name'" required />
    </div>

    <flux:input wire:model.live.debounce.400ms="details.email" error:id="email-error" aria-describedby="email-error"
        :label="$details::EMAIL_REQUIRED ? __('Email address') : __('Email address (optional)')" type="email" :readonly="$lockEmail ?? false" icon="envelope" :autocomplete="($assisted ?? false) ? 'off' : 'email'" :required="$details::EMAIL_REQUIRED" />

    <flux:input wire:model.live.debounce.400ms="details.mobile" error:id="mobile-error" aria-describedby="mobile-error"
        :label="$details::MOBILE_REQUIRED ? __('Mobile number') : __('Mobile number (optional)')" type="tel" icon="phone" :autocomplete="($assisted ?? false) ? 'off' : 'tel'" :required="$details::MOBILE_REQUIRED" />
</section>
