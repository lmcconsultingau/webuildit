@php
    $running = $booking->work_running_since !== null;
    $finished = $booking->work_finished_at !== null;
@endphp

<div wire:key="timer-{{ $booking->managementVersion() }}" class="grid gap-2 rounded-xl border border-blue-200 bg-white p-4"
    id="work-timer" role="group" tabindex="-1" aria-labelledby="work-timer-heading booking-stage" aria-describedby="work-duration"
    x-data="{
        seconds: {{ $elapsed }},
        limit: {{ $limit }},
        interval: null,
        init() {
            if (! @js($running) || this.seconds >= this.limit) return

            const start = Date.now() - this.seconds * 1000
            this.interval = setInterval(() => {
                this.seconds = Math.min(this.limit, Math.floor((Date.now() - start) / 1000))
                if (this.seconds >= this.limit) clearInterval(this.interval)
            }, 1000)
        },
        destroy() { clearInterval(this.interval) },
        format(seconds) {
            return [Math.floor(seconds / 3600), Math.floor(seconds / 60) % 60, seconds % 60]
                .map(value => String(value).padStart(2, '0')).join(':')
        }
    }">
    <h3 id="work-timer-heading" class="flex items-center gap-2 font-bold">
        <flux:icon.clock class="size-5 shrink-0 text-royal" />
        {{ $finished ? __('Time worked') : __('Work timer') }}
    </h3>
    @if ($running && $workWarning)
        <flux:callout variant="warning" icon="exclamation-triangle" role="alert"
            :heading="$workWarning['heading']" :text="$workWarning['text']" />
    @endif
    <p role="timer" aria-label="{{ __('Time worked') }}" class="font-display text-3xl font-extrabold text-royal tabular-nums" x-text="format(seconds)">
        {{ sprintf('%02d:%02d:%02d', intdiv($elapsed, 3600), intdiv($elapsed, 60) % 60, $elapsed % 60) }}
    </p>
    <p id="work-duration" class="text-sm text-slate-700">
        {{ __(':minutes minutes booked', ['minutes' => $booking->minutes]) }}
        @if ($booking->extra_minutes)
            <br>{{ trans_choice('1 extra minute approved|:count extra minutes approved', $booking->extra_minutes) }}
        @endif
    </p>
    @if ($finished)
        <p class="text-sm">{{ __('Finished :date', ['date' => $booking->work_finished_at->timezone('Australia/Melbourne')->format('j M Y, g:i a')]) }}</p>
    @else
        <p x-bind:hidden="seconds >= limit" @if ($elapsed >= $limit) hidden @endif class="text-sm font-semibold">
            {{ $running ? __('Time remaining') : __('Time left when paused') }}
            <span class="tabular-nums" x-text="format(limit - seconds)"></span>
        </p>
        <p x-bind:hidden="seconds < limit" @if ($elapsed < $limit) hidden @endif role="alert" class="text-sm font-semibold text-amber-900">
            {{ __('Time is up. The timer has stopped. Get the customer’s approval before continuing.') }}
        </p>
    @endif
</div>
