@use('App\Actions\BookingSchedule')

<div wire:poll.60s="checkReservations"
    class="grid grid-cols-1 gap-5 [--color-accent:var(--color-royal)] [--color-accent-content:var(--color-royal)] [&_button:enabled]:cursor-pointer [&_[data-flux-button]]:min-h-11">
    <header class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="mb-1 font-bold text-royal">{{ __('Administration') }}</p>
            <flux:heading level="1" class="font-display text-4xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-5xl!">{{ __('Calendar') }}</flux:heading>
        </div>
        <div class="flex w-full flex-wrap gap-2 @xl/page:w-auto [&_button]:grow [&_button]:rounded-xl! [&_button]:font-bold!">
            <flux:button wire:click="editHours" icon="clock" class="border-royal! text-royal! hover:bg-blue-50!">{{ __('Working hours') }}</flux:button>
            <flux:button wire:click="newBlock" icon="plus" class="border-royal! text-royal! hover:bg-blue-50!">{{ __('Block time') }}</flux:button>
            <x-administration-create-button booking />
        </div>
    </header>

    <div role="status" @class(['sr-only' => ! session('calendar.status')])>
        @if (session('calendar.status'))
            <flux:callout variant="success" icon="check-circle">
                <flux:callout.heading class="text-green-800!">{{ session('calendar.status') }}</flux:callout.heading>
            </flux:callout>
        @endif
    </div>

    <section aria-labelledby="calendar-period" class="min-w-0 rounded-2xl border border-slate-200 bg-white shadow-xs">
        <div class="flex flex-wrap items-center justify-between gap-3 p-4 @3xl/page:p-5">
            <div class="flex w-full flex-wrap items-center justify-between gap-3 md:w-auto md:justify-start">
                <flux:button.group role="group" aria-label="{{ __('Calendar navigation') }}">
                    <flux:button wire:click="move(-1)" icon="chevron-left" :aria-label="__('Previous :period', ['period' => $period])" class="min-w-11" />
                    <flux:button wire:click="move(0)" class="font-bold! text-royal!">{{ __('Today') }}</flux:button>
                    <flux:button wire:click="move(1)" icon="chevron-right" :aria-label="__('Next :period', ['period' => $period])" class="min-w-11" />
                </flux:button.group>
                <flux:heading level="2" id="calendar-period" tabindex="-1" aria-live="polite" class="max-md:order-first font-display text-xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-2xl!">
                    {{ match ($period) {
                        'month' => $day->format('F Y'),
                        'week' => $from->format($from->year === $until->year ? 'j M' : 'j M Y').' '.__('to').' '.$until->format('j M Y'),
                        default => $day->format('l j M Y'),
                    } }}
                </flux:heading>
            </div>
            <flux:button.group role="group" aria-label="{{ __('Calendar view') }}" class="hidden! md:flex! xl:not-pointer-coarse:hidden!">
                <flux:button wire:click="switchView('list')" :variant="$mode !== 'day' ? 'primary' : 'outline'"
                    :aria-pressed="$mode !== 'day' ? 'true' : 'false'" class="font-bold!">{{ __('List') }}</flux:button>
                <flux:button wire:click="switchView('day')" :variant="$mode === 'day' ? 'primary' : 'outline'"
                    :aria-pressed="$mode === 'day' ? 'true' : 'false'" class="font-bold!">{{ __('Day') }}</flux:button>
            </flux:button.group>
            <flux:button.group role="group" aria-label="{{ __('Calendar view') }}" class="hidden! xl:not-pointer-coarse:flex!">
                @foreach (['list' => __('List'), 'day' => __('Day'), 'week' => __('Week'), 'month' => __('Month')] as $key => $label)
                    <flux:button wire:click="switchView('{{ $key }}')" :variant="$mode === $key ? 'primary' : 'outline'"
                        :aria-pressed="$mode === $key ? 'true' : 'false'" class="grow font-bold!">{{ $label }}</flux:button>
                @endforeach
            </flux:button.group>
        </div>
        @if ($mode !== 'list')
            <div class="hidden flex-wrap gap-x-4 gap-y-2 px-4 pb-4 text-sm font-medium text-slate-700 @3xl/page:px-5 {{ $mode === 'day' ? 'md:flex' : 'xl:not-pointer-coarse:flex' }}">
                @foreach (['bg-emerald-600' => __('Confirmed'), 'bg-royal' => __('Underway'), 'bg-amber-500' => __('Reserved'), 'bg-slate-400' => __('Completed or unavailable'), 'bg-violet-500' => __('Travel')] as $colour => $label)
                    @if ($mode !== 'month' || $colour !== 'bg-violet-500')
                        <span class="inline-flex items-center gap-1.5"><span class="size-2.5 rounded-full {{ $colour }}"></span>{{ $label }}</span>
                    @endif
                @endforeach
            </div>
        @endif
        <div wire:key="grid-{{ $mode }}-{{ $date }}" wire:loading.class="opacity-60" wire:target="move,switchView">
            <x-calendar-grid :$days :$mode :$day />
        </div>
    </section>

    <x-calendar-controls :$hours :$conflicts :$block />
    <flux:modal name="calendar-visit" class="@container/page w-full min-w-0! max-w-[min(46rem,94%)] rounded-2xl!"
        x-init="$el.querySelector('dialog').setAttribute('aria-labelledby', 'calendar-visit-heading')">
        @if ($visit)
            @php($start = ($replacement ? $visit->replacement_at : $visit->starts_at)?->timezone(BookingSchedule::ZONE))
            <flux:heading id="calendar-visit-heading" level="2" tabindex="-1" autofocus class="mb-3 pe-8 font-display text-xl! font-extrabold! text-slate-950 @2xl/page:text-2xl!">
                {{ $replacement ? __('Proposed time') : __('Visit') }} · {{ $start?->format('l j F Y') }}
            </flux:heading>
            <x-administration-visit :$visit :proposed="$replacement" calendar />
        @else
            <p id="calendar-visit-heading" tabindex="-1" autofocus>{{ __('This visit is unavailable.') }}</p>
        @endif
    </flux:modal>
</div>
