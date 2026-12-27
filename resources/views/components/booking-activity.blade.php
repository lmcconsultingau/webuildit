@props(['booking', 'expanded'])

@use('Carbon\CarbonImmutable')

@php
    $events = [
        ['event' => __('Booking received'), 'actor' => 'system', 'date' => $booking->created_at, 'message' => null],
        ...($booking->activity ?? []),
    ];
    $recent = array_reverse($events, preserve_keys: true);
    $limit = 5;
@endphp

<flux:card class="order-last grid min-w-0 grid-cols-1 gap-5" aria-labelledby="activity-heading">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <flux:heading level="2" id="activity-heading">{{ __('Booking activity') }}</flux:heading>
        @if (count($events) > $limit)
            <flux:button type="button" wire:click="$toggle('showAllActivity')" aria-controls="booking-activity"
                aria-expanded="{{ $expanded ? 'true' : 'false' }}" :icon:trailing="$expanded ? 'chevron-up' : 'chevron-down'"
                class="min-h-11 cursor-pointer rounded-xl! border-royal! font-bold! text-royal! hover:bg-blue-50!">
                {{ $expanded ? __('Show latest five') : __('Show all (:count)', ['count' => count($events)]) }}
            </flux:button>
        @endif
    </div>

    <flux:timeline id="booking-activity" align="start" aria-labelledby="activity-heading" class="min-w-0 [--flux-timeline-item-gap:1.25rem]">
        @foreach ($expanded ? $recent : array_slice($recent, 0, $limit, true) as $index => $entry)
            @php
                $time = CarbonImmutable::parse($entry['date'])->timezone('Australia/Melbourne');
                [$actor, $icon, $colour] = match ($entry['actor']) {
                    'system' => [__('System'), 'cog-6-tooth', 'bg-slate-100! text-slate-700!'],
                    'customer' => [__('Customer'), 'user', 'bg-sunshine! text-slate-950!'],
                    default => [$entry['actor'], 'user-circle', 'bg-royal! text-white!'],
                };
                $title = match ($entry['event']) {
                    'Start work' => __('Work started'),
                    'Pause work' => __('Work paused'),
                    'Resume work' => __('Work resumed'),
                    'Finish work' => __('Work finished'),
                    'Add approved time' => __('Extra time approved'),
                    'Record a no show' => __('No show recorded'),
                    'Request information' => __('Information requested'),
                    'Decline request' => __('Booking request declined'),
                    'Reopen request' => __('Booking request reopened'),
                    'Review cancellation', 'Cancel visit' => __('Visit cancelled'),
                    'Decline cancellation' => __('Cancellation declined'),
                    'Decline rescheduling' => __('Rescheduling declined'),
                    'Confirm PayID refund' => __('PayID refund confirmed'),
                    'Confirm cash refund' => __('Cash refund confirmed'),
                    default => $entry['event'],
                };
            @endphp
            <flux:timeline.item wire:key="activity-{{ $booking->id }}-{{ $index }}">
                <flux:timeline.indicator :class="$colour" aria-hidden="true">
                    <flux:icon :icon="$icon" variant="micro" />
                </flux:timeline.indicator>
                <flux:timeline.content class="min-w-0 wrap-anywhere">
                    <h3 class="font-bold text-slate-950">{{ $title }}</h3>
                    <p class="mt-1 flex flex-wrap gap-x-2 text-sm text-slate-600">
                        <span class="font-semibold">{{ $actor }}</span>
                        <time datetime="{{ $time->toIso8601String() }}">{{ $time->format('j M Y, g:i:s a T') }}</time>
                    </p>
                    @if (filled($entry['message']))
                        <p class="mt-2 whitespace-pre-line text-slate-800">{{ $entry['message'] }}</p>
                    @endif
                </flux:timeline.content>
            </flux:timeline.item>
        @endforeach
    </flux:timeline>
</flux:card>
