@props(['mode', 'days', 'day'])
@use('App\Actions\BookingSchedule')

@php
    $styles = [
        'green' => 'border-emerald-600 bg-emerald-100 text-emerald-950',
        'blue' => 'border-royal bg-blue-100 text-blue-950',
        'amber' => 'border-amber-500 bg-amber-100 text-amber-950',
        'grey' => 'border-slate-400 bg-slate-200 text-slate-900',
        'travel' => 'border-violet-500 bg-violet-100 text-violet-950',
    ];
    $today = now(BookingSchedule::ZONE)->toDateString();
    $timeRange = static fn (array $event): string => match (true) {
        $event['start'] === 0 && $event['end'] === 1440 => __('All day'),
        $event['start'] === $event['end'] => __('Finished at :time', ['time' => BookingSchedule::time($event['end'])]),
        default => BookingSchedule::time($event['start']).' '.__('to').' '.BookingSchedule::time($event['end']),
    };
    $action = static fn (array $event): ?string => match (true) {
        isset($event['booking']) => 'showVisit('.$event['booking'].', '.($event['replacement'] ? 'true' : 'false').')',
        isset($event['block']) => 'inspectBlock('.$event['block'].')',
        default => null,
    };
@endphp

<div @class([
    'divide-y divide-slate-200 border-t border-slate-200',
    'md:hidden' => $mode === 'day',
    'xl:not-pointer-coarse:hidden' => in_array($mode, ['week', 'month'], true),
]) role="region" aria-label="{{ __('Schedule in Melbourne time') }}">
    @foreach ($days as $key => $column)
        @continue($mode === 'month' && $column['date']->month !== $day->month)
        <section wire:key="agenda-{{ $key }}" class="grid min-w-0 grid-cols-1 gap-3 p-4">
            <div class="flex flex-wrap items-center justify-between gap-x-2 gap-y-1">
                <h3 @class(['font-display font-extrabold', 'text-royal' => $key === $today])>
                    {{ $column['date']->format('l j M') }}
                </h3>
                @if ($key === $today)
                    <flux:badge size="sm" color="blue">{{ __('Today') }}</flux:badge>
                @endif
            </div>
            @if ($column['events'])
                <ol class="grid grid-cols-1 gap-2">
                    @foreach ($column['events'] as $event)
                        @php
                            $click = $action($event);
                        @endphp
                        <li class="min-w-0">
                            <button type="button" @if ($click) wire:click="{{ $click }}" @else disabled @endif
                                class="flex w-full min-w-0 items-center gap-2 rounded-xl border-l-4 p-3 text-left wrap-anywhere enabled:active:brightness-95 focus-visible:outline-2 focus-visible:outline-royal {{ $styles[$event['colour']] }}">
                                <span class="grid min-w-0 grow grid-cols-1 gap-1">
                                    <span class="sr-only">{{ $column['date']->format('l j F Y') }}</span>
                                    <span class="text-sm font-semibold tabular-nums">{{ $timeRange($event) }}</span>
                                    <strong class="font-display font-extrabold">{{ $event['title'] }}</strong>
                                    @if (filled($event['address'] ?? null))
                                        <span class="text-sm">{{ $event['address'] }}</span>
                                    @endif
                                    <span class="text-sm font-semibold">{{ $event['label'] }}</span>
                                </span>
                                @if ($click)
                                    <flux:icon.chevron-right class="size-5 shrink-0" />
                                @endif
                            </button>
                        </li>
                    @endforeach
                </ol>
            @else
                <p class="text-sm text-slate-600">{{ $column['closes'] ? __('No visits scheduled') : __('Day off') }}</p>
            @endif
        </section>
    @endforeach
</div>

@if ($mode === 'month')
    <div class="hidden grid-cols-7 overflow-hidden rounded-b-2xl border-t border-slate-200 xl:not-pointer-coarse:grid">
        @foreach (array_slice($days, 0, 7) as $column)
            <div class="bg-slate-50 py-3 text-center text-xs font-bold text-slate-600 @xl/page:text-sm">{{ $column['date']->format('D') }}</div>
        @endforeach
        @foreach ($days as $key => $column)
            @php
                $date = $column['date'];
            @endphp
            <button type="button" wire:click="switchView('day', '{{ $key }}')"
                @class(['flex min-h-20 flex-col items-center gap-1 border-t border-l border-slate-200 p-1 hover:bg-blue-50 focus-visible:z-10 @xl/page:min-h-32 @xl/page:items-start @xl/page:p-2',
                    'bg-slate-50 text-slate-500' => $day->month !== $date->month || ! $column['closes'],
                    'bg-blue-50/60' => $key === $today])>
                <span class="sr-only">{{ $date->format('l j F Y') }}</span>
                <span aria-hidden="true" @class(['grid size-7 place-items-center rounded-full text-sm font-bold', 'bg-royal text-white' => $key === $today])>{{ $date->day }}</span>
                @unless ($column['closes'])
                    <span class="text-xs font-medium text-slate-600">{{ __('Off') }}</span>
                @endunless
                @foreach (array_slice($column['events'], 0, 2) as $event)
                    <span class="w-full truncate rounded border-l-2 px-1 py-0.5 text-left text-xs font-semibold {{ $styles[$event['colour']] }}">
                        <span class="hidden @xl/page:inline">{{ $event['end'] === 1440 ? __('All day') : BookingSchedule::time($event['start']) }} {{ $event['title'] }}</span>
                        <span class="block h-1 @xl/page:hidden"></span>
                        <span class="sr-only">{{ $event['label'] }}</span>
                    </span>
                @endforeach
                @if (count($column['events']) > 2)
                    <span class="text-xs font-bold text-royal">+{{ count($column['events']) - 2 }}</span>
                @endif
            </button>
        @endforeach
    </div>
@elseif ($mode !== 'list')
    @php
        $first = 480;
        $last = 1080;
        foreach ($days as $column) {
            if ($column['closes']) {
                $first = min($first, $column['opens']);
                $last = max($last, $column['closes']);
            }
            foreach ($column['events'] as $event) {
                if ($event['start'] !== 0 || $event['end'] !== 1440) {
                    $first = min($first, $event['start']);
                    $last = max($last, $event['end']);
                }
            }
        }
        $first = (int) floor($first / 60) * 60;
        $last = min(1440, (int) ceil($last / 60) * 60);
        $span = $last - $first;
    @endphp
    <div class="hidden rounded-b-2xl border-t border-slate-200 {{ $mode === 'day' ? 'md:block' : 'xl:not-pointer-coarse:block' }}" role="region" aria-label="{{ __('Schedule in Melbourne time') }}">
        <div @class(['grid', 'grid-cols-[4.5rem_repeat(7,minmax(0,1fr))]' => $mode === 'week', 'grid-cols-[3.75rem_minmax(0,1fr)]' => $mode === 'day'])>
            <div class="sticky left-0 z-20 flex items-center justify-center border-b border-slate-200 bg-slate-50 text-xs font-bold text-slate-600">{{ __('Time') }}</div>
            @foreach ($days as $key => $column)
                <button type="button" wire:click="switchView('day', '{{ $key }}')" aria-label="{{ $column['date']->format('l j F Y') }}"
                    class="flex min-h-14 flex-wrap items-center justify-center gap-1 border-b border-l border-slate-200 bg-slate-50 py-2 text-sm font-bold hover:bg-blue-50">
                    {{ $column['date']->format('D') }}
                    <span @class(['grid size-7 place-items-center rounded-full', 'bg-royal text-white' => $key === $today])>{{ $column['date']->day }}</span>
                    @if (! $column['closes']) <span class="text-xs text-slate-600">{{ __('Off') }}</span> @endif
                </button>
            @endforeach
            <div class="sticky left-0 z-10 bg-white text-right text-xs font-medium text-slate-600 tabular-nums">
                @for ($hour = $first; $hour < $last; $hour += 60)
                    <div class="h-24 pe-2 pt-1">{{ str_replace(':00', '', BookingSchedule::time($hour)) }}</div>
                @endfor
            </div>
            @foreach ($days as $key => $column)
                <div @class(['relative border-l border-slate-200', 'bg-blue-50/40' => $key === $today])>
                    @for ($hour = $first; $hour < $last; $hour += 30)
                        <div @class(['h-12 border-slate-200', 'border-t' => $hour !== $first, 'border-dashed' => $hour % 60,
                            'bg-slate-100' => $hour < $column['opens'] || $hour >= $column['closes']])></div>
                    @endfor
                    @foreach ($column['events'] as $event)
                        @php
                            $start = max($first, $event['start']);
                            $end = min($last, $event['end']);
                            $time = $timeRange($event);
                            $caption = implode(' · ', [$event['title'], $time, $event['label']]);
                            $click = $action($event);
                        @endphp
                        <button type="button" @if ($click) wire:click="{{ $click }}" @else disabled @endif
                            aria-label="{{ $column['date']->format('l j F Y') }} · {{ $caption }}" aria-description="" title="{{ $caption }}"
                            style="top: {{ ($start - $first) * 100 / $span }}%; height: max(1.5rem, calc({{ ($end - $start) * 100 / $span }}% - 2px)); left: {{ $event['lane'] * 100 / $event['lanes'] }}%; width: calc({{ 100 / $event['lanes'] }}% - 2px)"
                            class="absolute flex flex-col overflow-hidden rounded-md border-l-[3px] px-1.5 py-1 text-left text-xs leading-4 enabled:hover:brightness-95 focus-visible:z-10 focus-visible:outline-2 focus-visible:outline-royal {{ $styles[$event['colour']] }}">
                            <strong class="w-full truncate">{{ $event['title'] }}</strong>
                            <span class="w-full truncate">{{ $time }}</span>
                            <span class="w-full truncate font-semibold">{{ $event['label'] }}</span>
                            @if ($mode === 'day' && isset($event['address']))
                                <span class="mt-1 line-clamp-2 w-full">{{ $event['address'] }}</span>
                            @endif
                        </button>
                    @endforeach
                </div>
            @endforeach
        </div>
    </div>
@endif
