@use('App\Models\BookingRequest')

<div class="grid grid-cols-1 gap-8 @3xl/page:gap-10">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <p class="mb-1 font-bold text-royal">{{ __('Administration') }}</p>
            <flux:heading level="1" class="font-display text-4xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-5xl!">
                {{ __('Dashboard') }}
            </flux:heading>
        </div>
        <div class="flex w-full flex-wrap gap-2 @xl/page:w-auto">
            <x-administration-create-button secondary />
            <x-administration-create-button booking />
        </div>
    </div>

    <section aria-labelledby="todays-visits" class="grid grid-cols-1 gap-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <flux:heading id="todays-visits" level="2" class="flex items-center gap-3 font-display text-2xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-3xl!">
                {{ __('Today’s visits') }}
                <flux:badge color="blue" class="tabular-nums">{{ $todayVisits->count() }}</flux:badge>
            </flux:heading>
            <p class="flex items-center gap-2 text-lg font-semibold text-slate-700">
                <flux:icon.calendar-days class="size-5 text-royal" />
                {{ $today->format('l j F Y') }}
            </p>
        </div>
        @forelse ($todayVisits as $visit)
            <x-administration-visit :visit="$visit" wire:key="today-{{ $visit->id }}" />
        @empty
            <p class="rounded-2xl border border-slate-200 bg-white p-5 text-slate-700">{{ __('No visits scheduled for today.') }}</p>
        @endforelse
    </section>

    <section aria-labelledby="needs-attention" class="grid grid-cols-1 gap-4">
        <flux:heading id="needs-attention" level="2" class="font-display text-2xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-3xl!">
            {{ __('Needs attention') }}
        </flux:heading>
        @if ($attention)
            <ul class="divide-y divide-slate-200 rounded-2xl border border-slate-200 bg-white px-5 @3xl/page:px-6">
                @foreach ($attention as $category => $count)
                    <li class="relative flex items-center justify-between gap-4 py-4 font-semibold @3xl/page:text-lg">
                        @if (isset(BookingRequest::ATTENTION[$category]))
                            <a href="{{ route('administration.bookings', ['attention' => $category]) }}" class="text-royal after:absolute after:inset-0 hover:underline">
                                {{ __(BookingRequest::ATTENTION[$category]) }}
                            </a>
                        @elseif ($category === 'quotes')
                            <a href="{{ route('administration.quotes') }}" class="text-royal after:absolute after:inset-0 hover:underline">
                                {{ __('Quotes awaiting review') }}
                            </a>
                        @else
                            <a href="{{ route('administration.enquiries') }}" class="text-royal after:absolute after:inset-0 hover:underline">
                                {{ __('Enquiries awaiting a reply') }}
                            </a>
                        @endif
                        <flux:badge color="amber" class="min-w-8 justify-center tabular-nums">{{ $count }}</flux:badge>
                    </li>
                @endforeach
            </ul>
        @else
            <p class="flex items-center gap-3 rounded-2xl bg-emerald-50 p-5 text-lg font-semibold text-emerald-900">
                <flux:icon.check-circle variant="solid" class="size-6 shrink-0 text-emerald-700" />
                {{ __('You’re all caught up.') }}
            </p>
        @endif
    </section>

    <section aria-labelledby="upcoming-visits" class="grid grid-cols-1 gap-5">
        <div>
            <flux:heading id="upcoming-visits" level="2" class="font-display text-2xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-3xl!">
                {{ __('Upcoming visits') }}
            </flux:heading>
            <p class="mt-1 text-slate-600">{{ $today->addDay()->format('j F') }} {{ __('to') }} {{ $today->addDays(7)->format('j F Y') }}</p>
        </div>
        @forelse ($upcoming as $day => $visits)
            <div wire:key="day-{{ $day }}" class="grid grid-cols-1 gap-3">
                <flux:heading level="3" class="font-display text-lg! font-extrabold! text-royal">
                    {{ $visits->first()->starts_at->setTimezone('Australia/Melbourne')->format('l j F') }}
                </flux:heading>
                @foreach ($visits as $visit)
                    <x-administration-visit :visit="$visit" compact wire:key="upcoming-{{ $visit->id }}" />
                @endforeach
            </div>
        @empty
            <p class="rounded-2xl border border-slate-200 bg-white p-5 text-slate-700">{{ __('No visits scheduled for the next seven days.') }}</p>
        @endforelse
    </section>
</div>
