@props(['hours', 'conflicts', 'block'])
@use('App\Actions\BookingSchedule')
@use('Carbon\CarbonImmutable')

@foreach (['working-hours' => __('Working hours'), 'block-time' => __('Block time')] as $modal => $heading)
    <flux:modal :name="$modal" wire:key="{{ $modal }}" class="w-full min-w-0! max-w-[min(36rem,94%)] rounded-2xl!"
        x-init="
            const dialog = $el.querySelector('dialog')
            dialog.setAttribute('aria-labelledby', '{{ $modal }}-heading')
            dialog.setAttribute('aria-describedby', '{{ $modal }}-timezone {{ $modal }}-instructions')
        ">
        <form wire:submit="{{ $modal === 'working-hours' ? 'saveHours' : 'saveBlock' }}" class="@container grid grid-cols-1 gap-5 [&_input[data-flux-control]]:min-h-11 [&_input]:text-base! [&_ui-time-picker-trigger>[data-flux-group-target]]:min-h-11">
            <div>
                <flux:heading id="{{ $modal }}-heading" level="2" tabindex="-1" autofocus class="pe-8 font-display text-2xl! font-extrabold!">{{ $heading }}</flux:heading>
                <p id="{{ $modal }}-timezone" class="mt-1 text-sm text-slate-700">{{ __('All times are in Melbourne time.') }}</p>
            </div>
            @if ($modal === 'working-hours')
                <p id="working-hours-instructions">{{ __('Choose start and finish times on the hour or half hour. Visits must finish within these hours.') }}</p>
                <div class="grid gap-3">
                    <div aria-hidden="true" class="hidden grid-cols-[8rem_1fr_1fr] gap-2 text-sm font-bold text-slate-700 @md:grid">
                        <span>{{ __('Day') }}</span>
                        <span>{{ __('Start') }}</span>
                        <span>{{ __('Finish') }}</span>
                    </div>
                    @foreach (array_keys($hours) as $number)
                        @php($weekday = CarbonImmutable::getDays()[$number % 7])
                        <div wire:key="weekday-{{ $number }}" role="group" aria-label="{{ $weekday }}"
                            class="grid grid-cols-1 items-center gap-2 border-t border-slate-200 pt-3 @min-[16rem]:grid-cols-2 @md:grid-cols-[8rem_1fr_1fr] @max-[19rem]:[&_[data-flux-time-picker-button]>svg:first-child]:hidden">
                            <div class="col-span-full @md:col-span-1">
                                <flux:switch wire:model="hours.{{ $number }}.open" :label="$weekday" align="left" />
                            </div>
                            @foreach (['starts' => __('Start'), 'ends' => __('Finish')] as $field => $label)
                                <div x-show="$wire.hours[{{ $number }}].open" class="min-w-0">
                                    <flux:time-picker wire:model="hours.{{ $number }}.{{ $field }}" interval="30" locale="en-AU" time-format="12-hour"
                                        :label="$label" label:class="@md:sr-only" />
                                </div>
                            @endforeach
                            <span x-cloak x-show="!$wire.hours[{{ $number }}].open" class="text-sm text-slate-600 @min-[16rem]:col-span-2">{{ __('Unavailable') }}</span>
                        </div>
                    @endforeach
                </div>
            @else
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <flux:input type="date" :label="__('Start date')" wire:model="firstDate" :min="now(BookingSchedule::ZONE)->toDateString()" required />
                    <flux:input type="date" :label="__('End date (optional)')" wire:model="lastDate" x-bind:min="$wire.firstDate" />
                </div>
                <flux:switch wire:model="wholeDay" :label="__('All day')" align="left" />
                <div x-show="!$wire.wholeDay" class="grid grid-cols-1 gap-3 @sm:grid-cols-2">
                    <flux:time-picker wire:model="starts" type="input" locale="en-AU" time-format="12-hour" :label="__('Start time')" />
                    <flux:time-picker wire:model="ends" type="input" locale="en-AU" time-format="12-hour" :label="__('Finish time')" />
                </div>
                <flux:switch wire:model="weekly" :label="__('Repeat weekly')" align="left" />
                <p id="block-time-instructions" class="text-sm text-slate-700">
                    <span x-show="$wire.weekly" x-cloak>
                        {{ __('Repeats on the same weekday. Leave the end date blank to repeat until you remove the block.') }}
                    </span>
                    <span x-show="!$wire.weekly">
                        {{ __('Leave the end date blank for one day. For multiple days, the same hours are blocked each day, including the end date.') }}
                    </span>
                </p>
                <flux:input wire:model="reason" :label="__('Private reason (optional)')" maxlength="250" :description="__('Only visible in Administration.')" />
            @endif
            @if ($conflicts)
                <flux:callout variant="warning" icon="exclamation-triangle" role="alert">
                    <flux:callout.heading>{{ __('This change conflicts with a booking or hold') }}</flux:callout.heading>
                    <flux:callout.text>
                        {{ __('Adjust the hours, reschedule the affected visits or wait for any temporary holds to expire.') }}
                    </flux:callout.text>
                    <ul class="mt-2 max-h-36 overflow-y-auto text-sm font-semibold">
                        @foreach ($conflicts as $conflict)
                            <li>{{ $conflict }}</li>
                        @endforeach
                    </ul>
                </flux:callout>
            @endif
            <div class="flex flex-wrap justify-end gap-3">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button variant="primary" type="submit" class="rounded-xl! bg-sunshine! font-bold! text-slate-950! hover:bg-yellow-300!">
                    {{ $modal === 'working-hours' ? __('Save working hours') : __('Block time') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>
@endforeach

<flux:modal name="remove-block" class="w-full min-w-0! max-w-[min(28rem,94%)] rounded-2xl!"
    x-on:close="if ($wire.blockId === null) document.getElementById('calendar-period')?.focus()"
    x-init="
        const dialog = $el.querySelector('dialog')
        dialog.setAttribute('aria-labelledby', 'remove-block-heading')
        dialog.setAttribute('aria-describedby', 'remove-block-description')
    ">
    @if ($block)
        <div class="grid gap-4">
            <flux:heading id="remove-block-heading" level="2" class="pe-8 font-display text-2xl! font-extrabold!">{{ __('Blocked time') }}</flux:heading>
            <div>
                <p class="font-bold">{{ CarbonImmutable::parse($block['first_date'])->format('l j F Y') }}
                    @if ($block['last_date'] && $block['last_date'] !== $block['first_date'])
                        {{ __('to') }} {{ CarbonImmutable::parse($block['last_date'])->format('j F Y') }}
                    @endif
                </p>
                <p>{{ $block['end_minute'] === 1440 ? __('All day') : BookingSchedule::time($block['start_minute']).' '.__('to').' '.BookingSchedule::time($block['end_minute']) }}</p>
                @if ($block['reason'])
                    <p class="mt-2 wrap-anywhere text-slate-700">{{ Illuminate\Support\Facades\Crypt::decryptString($block['reason']) }}</p>
                @endif
            </div>
            <p id="remove-block-description">{{ $block['weekly'] ? __('Removing this weekly block removes every occurrence.') : __('Remove this entire block to make the time available within working hours.') }}</p>
            <div class="flex flex-wrap justify-end gap-3">
                <flux:modal.close><flux:button autofocus variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button variant="danger" wire:click="removeBlock">{{ $block['weekly'] ? __('Remove weekly block') : __('Remove block') }}</flux:button>
            </div>
        </div>
    @else
        <span id="remove-block-heading" class="sr-only">{{ __('Blocked time') }}</span>
        <p id="remove-block-description" tabindex="-1" autofocus>{{ __('This block is no longer available.') }}</p>
    @endif
</flux:modal>
