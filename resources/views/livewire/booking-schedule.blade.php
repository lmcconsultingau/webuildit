<section aria-labelledby="duration-heading">
    <flux:heading id="duration-heading" level="2" tabindex="-1" class="focus:outline-none font-display text-3xl! leading-tight font-extrabold! tracking-tight text-balance text-slate-950 @3xl/page:text-4xl! @5xl/page:text-5xl!">
        {{ ($assisted ?? false) ? __('Visit duration') : ($quoteReference ? __('Your quoted visit') : __('How long do you need us?')) }}
    </flux:heading>
    @if ($quoteReference)
        <p class="mt-2 text-lg @3xl/page:text-xl">{{ $this->durationLabel }}{{ ($assisted ?? false) ? '' : ' · '.$address }}</p>
        <p class="mt-2">{{ ($assisted ?? false) ? __('The duration and price match the accepted quote.') : __('Choose a time at least 4 hours from now. For an earlier visit, contact us.') }}</p>
    @else
        <p class="mt-2 text-lg @3xl/page:text-xl">{{ __('The first hour is $60. Each extra 30 minutes is $25.') }}</p>

        <div x-ref="durationOptions" role="group" tabindex="-1" aria-labelledby="duration-heading" aria-describedby="duration-choice"
            @class([
                'mt-5' => $needsHelp,
                'mt-6 flex max-w-2xl items-center justify-between gap-2 rounded-xl border border-slate-400 p-2 @3xl/page:p-4' => ! $needsHelp,
            ])
            x-on:click.capture="if ($event.target.closest('[aria-disabled=true]')) $event.stopPropagation()">
            @if ($needsHelp)
                <div id="duration-choice">
                    @include('livewire.booking-summary')
                </div>
            @else
                <flux:button type="button" icon="minus" variant="primary" wire:click="adjustDuration(-30)" :aria-disabled="$minutes <= 60 ? 'true' : 'false'"
                    :aria-label="__('Remove 30 minutes')" class="size-11! shrink-0 [&_svg]:size-7! cursor-pointer rounded-xl! bg-royal! aria-[disabled=false]:hover:bg-blue-800! aria-disabled:cursor-not-allowed! aria-disabled:opacity-50 @3xl/page:size-14!" />
                <output id="duration-choice" class="text-center font-display text-xl font-extrabold tracking-tight @min-[30rem]/page:text-3xl @3xl/page:text-4xl">{{ $this->durationLabel }}</output>
                <flux:button type="button" icon="plus" variant="primary" wire:click="adjustDuration(30)" :aria-disabled="$minutes >= 240 ? 'true' : 'false'"
                    :aria-label="__('Add 30 minutes')" class="size-11! shrink-0 [&_svg]:size-7! cursor-pointer rounded-xl! bg-royal! aria-[disabled=false]:hover:bg-blue-800! aria-disabled:cursor-not-allowed! aria-disabled:opacity-50 @3xl/page:size-14!" />
            @endif
        </div>
        <flux:link as="button" type="button" x-on:click="await $wire.$toggle('needsHelp'); $nextTick(() => $refs.durationOptions.focus())"
            class="mt-1 min-h-11 cursor-pointer text-left font-semibold text-royal! @3xl/page:text-lg!">
            {{ $needsHelp ? __('Choose a duration instead') : __('Not sure or need more than 4 hours?') }}
        </flux:link>
    @endif
</section>

@if (! $needsHelp)
    <div class="grid grid-cols-1 items-start gap-7 @3xl/page:grid-cols-2 @5xl/page:gap-10">
        <section aria-labelledby="date-heading" class="grid min-w-0 gap-4">
            <flux:heading id="date-heading" level="2" class="font-display text-2xl! leading-tight font-extrabold! tracking-tight text-slate-950 @3xl/page:text-3xl! @5xl/page:text-4xl!">
                {{ __('Choose a date') }}
            </flux:heading>
            <flux:error name="visitDate" id="visit-date-error" />
            @if ($this->visitDays)
                <flux:calendar wire:model.live="visitDate" aria-labelledby="date-heading" aria-describedby="visit-date-error" locale="en-AU" start-day="1"
                    :unavailable="array_keys(array_diff_key($this->dailySlots, $this->visitDays)) ?: null"
                    :min="array_key_first($this->visitDays)" :max="array_key_last($this->visitDays)"
                    class="block w-full rounded-2xl border border-slate-400 py-2
                        [&_table]:w-full [&_ui-calendar-months>div]:w-full [&_tr>*]:w-[14.2857%]! [&_td]:flex [&_td]:justify-center [&_td_ui-tooltip]:w-full [&_td_button]:mx-auto [&_td_button]:w-full! [&_td_button]:max-w-11 [&_td_button]:rounded-full! [&_td_button]:text-base! [&_td_button]:font-semibold! [&_td_button:enabled]:cursor-pointer
                        [&_th]:text-slate-600 [&_header]:text-slate-950 [&_header_svg]:size-6 [&_header_ui-calendar-previous]:cursor-pointer [&_header_ui-calendar-next]:cursor-pointer [&_header_:is(ui-calendar-previous,ui-calendar-next)]:text-slate-950
                        [&_[data-month]>div>div]:font-display [&_[data-month]>div>div]:text-lg! [&_[data-month]>div>div]:font-extrabold!" />
            @else
                <p>{{ __('There are no available dates for this visit in the next 30 days.') }}
                    @unless ($assisted ?? false)
                        <flux:link :href="route('contact')" class="text-royal!">{{ __('Contact us to arrange a time.') }}</flux:link>
                    @endunless
                </p>
            @endif
        </section>

        @if ($this->visitDays)
            <section aria-labelledby="time-heading" class="grid gap-4">
                <flux:heading id="time-heading" level="2" class="font-display text-2xl! leading-tight font-extrabold! tracking-tight text-slate-950 @3xl/page:text-3xl! @5xl/page:text-4xl!">
                    {{ __('Choose a start time') }}
                </flux:heading>
                <flux:error name="startTime" id="start-time-error" />
                @if ($this->startTimes)
                    {{-- Flux selects on keyboard focus. Only allow focus to select when moving between times. --}}
                    <flux:radio.group wire:key="start-times-{{ $visitDate }}" wire:model.live="startTime" variant="buttons" aria-labelledby="time-heading" aria-describedby="start-time-error"
                        x-on:focus.capture="if (!$el.contains($event.relatedTarget)) $event.stopPropagation()"
                        class="grid! grid-cols-2 gap-2 @min-[23rem]/page:grid-cols-3 @5xl/page:gap-3!">
                        @foreach (collect($this->startTimes)->groupBy(fn ($time) => $time->hour < 12 ? __('Morning') : __('Afternoon'), preserveKeys: true) as $period => $times)
                            <flux:heading wire:key="period-{{ $period }}" level="3" class="col-span-full mt-3 font-display text-xl! font-extrabold! text-slate-950 first:mt-0">
                                {{ $period }}
                            </flux:heading>
                            @foreach ($times as $value => $time)
                                <flux:radio wire:key="time-{{ $value }}" :value="$value"
                                    class="h-12! cursor-pointer rounded-xl! border-slate-400! px-1! text-base! hover:border-royal! focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-royal data-checked:bg-royal! data-checked:font-bold! data-checked:text-white! @5xl/page:text-lg!">
                                    {{ $time->format('g:i a') }}
                                </flux:radio>
                            @endforeach
                        @endforeach
                    </flux:radio.group>
                @else
                    <p>{{ __('Choose another date to see start times.') }}</p>
                @endif
            </section>
        @endif
    </div>

    @if ($this->visitDays)
        @include('livewire.booking-summary')
    @endif
@endif
