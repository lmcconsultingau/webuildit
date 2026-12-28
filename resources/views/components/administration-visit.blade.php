@props(['visit', 'compact' => false, 'listing' => false, 'calendar' => false, 'proposed' => false])

@use('App\Actions\BookingBill')
@use('App\Models\BookingStage')
@use('Illuminate\Support\Str')

@php
    $start = ($proposed ? $visit->replacement_at : $visit->starts_at)?->setTimezone('Australia/Melbourne');
    $time = $visit->visitTimeLabel($proposed);
    $duration = $calendar || $visit->extra_minutes ? $visit->visitDurationLabel($proposed) : null;
    $details = $visit->details;
    $name = trim($details['firstName'].' '.$details['lastName']);
    $job = $visit->job;
    $services = collect(['flatpack' => __('Flatpack assembly'), 'setup' => __('Product setup')])
        ->only($job['services'])->join(' '.__('and').' ');
    $colour = $visit->stage->badgeColour();
    $bookingUrl = route('administration.bookings.show', $visit);
@endphp

@if ($compact || $listing)
    @php
        $locality = Str::beforeLast($job['address'], ', Australia');
        $suburb = Str::of($locality)->replaceMatches('/[,\s]+(?:VIC|Victoria)(?:[,\s]+\d{4})?$/iu', '')->afterLast(',')->trim();
    @endphp
@endif

@if ($listing)
    <article {{ $attributes->class('relative grid min-w-0 transition-colors hover:border-royal! focus-within:ring-2 focus-within:ring-royal grid-cols-1 items-center gap-3 rounded-2xl border border-slate-200 bg-white p-5 @3xl/page:grid-cols-[1fr_1fr_auto] @3xl/page:gap-5 @3xl/page:px-6') }}>
        <div>
            <div class="flex flex-wrap items-center gap-2">
                <a href="{{ $bookingUrl }}" class="text-sm font-bold text-royal after:absolute after:inset-0 after:rounded-2xl hover:underline">
                    <span class="sr-only">{{ __('View booking') }} </span>{{ $visit->customerReference() }}
                </a>
                <flux:badge size="sm" :color="$colour">{{ $visit->stage->label() }}</flux:badge>
            </div>
            <h3 class="mt-2 font-display text-lg font-extrabold">{{ $name }}</h3>
            <p class="text-slate-700">{{ $suburb }}</p>
        </div>
        <div>
            @if ($start)
                <p class="font-bold">{{ $visit->status === 'requested' ? __('Requested') : '' }} {{ $start->format('D j M Y') }}</p>
                <p class="tabular-nums">{{ $time }}</p>
                @if ($duration)
                    <p class="text-sm text-slate-700">{{ $duration }}</p>
                @endif
            @else
                <p class="font-bold">{{ __('Not scheduled') }}</p>
            @endif
            <p class="mt-1 text-slate-700">{{ $services }}</p>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-3 @3xl/page:block @3xl/page:border-0 @3xl/page:pt-0 @3xl/page:text-right">
            <div>
                @if ($bill = BookingBill::for($visit))
                    <p class="text-sm font-semibold text-slate-600">{{ __('Final total') }}</p>
                    <p class="font-display text-lg font-extrabold">{{ BookingBill::money($bill->totalCents) }}</p>
                @elseif ($visit->stage === BookingStage::NoShow)
                    <p class="text-sm font-semibold text-slate-600">{{ __('Deposit retained') }}</p>
                    <p class="font-display text-lg font-extrabold">{{ '$'.$visit::DEPOSIT }}</p>
                @else
                    <p class="text-sm font-semibold text-slate-600">{{ __('Estimated total') }}</p>
                    <p class="font-display text-lg font-extrabold">{{ match (true) {
                        $visit->labour === null => __('To confirm'),
                        $visit->travel_fee === null => __('$:amount plus travel', ['amount' => $visit->labour]),
                        default => '$'.($visit->labour + $visit->travel_fee),
                    } }}</p>
                @endif
            </div>
            <p class="text-sm font-semibold text-slate-700">{{ $visit->paymentLabel() }}</p>
        </div>
    </article>
@elseif ($compact)
    <article {{ $attributes->class('relative grid min-w-0 transition-colors hover:border-royal! focus-within:ring-2 focus-within:ring-royal grid-cols-1 items-center gap-2 rounded-xl border border-slate-200 bg-white p-4 @3xl/page:grid-cols-[auto_1fr_auto] @3xl/page:gap-6 @3xl/page:px-6') }}>
        <p class="font-bold tabular-nums text-royal">{{ $time }}</p>
        <div>
            <h4 class="font-display text-lg font-extrabold">
                <a href="{{ $bookingUrl }}" class="after:absolute after:inset-0 after:rounded-xl hover:text-royal">
                    <span class="sr-only">{{ __('View booking for') }} </span>{{ $name }}
                    <span class="sr-only">{{ $visit->customerReference() }}</span>
                </a>
            </h4>
            <p class="text-slate-700">{{ $suburb }} &middot; {{ $services }}</p>
            @if ($duration)
                <p class="text-sm text-slate-700">{{ $duration }}</p>
            @endif
        </div>
        <flux:badge :color="$colour" class="justify-self-start">{{ $visit->stage->label() }}</flux:badge>
    </article>
@else
    @php
        $phone = preg_replace('/[^\d+]/', '', $details['mobile'] ?? '');
        $address = $job['address'];
        $payment = $calendar ? $visit->paymentLabel() : match (true) {
            $visit->final_paid_at !== null => __('Paid in full'),
            $visit->stage === BookingStage::AwaitingFinalPayment => __('Final payment due'),
            $visit->status === 'paid' => __('$:amount deposit paid', ['amount' => $visit::DEPOSIT]),
            default => __('Deposit unpaid'),
        };
    @endphp
    <article {{ $attributes->class(['overflow-hidden rounded-2xl border border-blue-200 bg-white' => ! $calendar]) }}>
        <div @class([
            'flex flex-wrap items-center justify-between gap-2',
            'border-b border-slate-200 pb-5' => $calendar,
            'bg-blue-50 px-5 py-4 @3xl/page:px-6' => ! $calendar,
        ])>
            <p class="flex items-center gap-2 font-display text-lg font-extrabold tabular-nums text-royal @3xl/page:text-xl">
                <flux:icon.clock class="size-5 shrink-0" />
                {{ $time }}
            </p>
            <flux:badge :color="$colour">{{ $visit->stage->label() }}</flux:badge>
        </div>
        <div @class([
            'grid grid-cols-1 gap-5',
            'pt-5 @xl/page:grid-cols-2 @xl/page:gap-6' => $calendar,
            'p-5 @3xl/page:grid-cols-2 @3xl/page:gap-7 @3xl/page:p-6' => ! $calendar,
        ])>
            <div class="grid content-start gap-2">
                <h3 class="font-display text-xl font-extrabold">{{ $name }}</h3>
                @if ($phone)
                    <p class="flex items-center gap-2">
                        <flux:icon.phone class="size-5 shrink-0 text-royal" />
                        {{ preg_replace('/^\+614(\d{2})(\d{3})(\d{3})$/', '04$1 $2 $3', $phone) }}
                    </p>
                @endif
                <p class="flex items-start gap-2">
                    <flux:icon.map-pin class="mt-0.5 size-5 shrink-0 text-royal" />
                    {{ $address }}
                </p>
            </div>
            <div class="grid content-start gap-2">
                <p class="font-display text-lg font-extrabold">{{ $services }}</p>
                @if ($duration)
                    <p>{{ $duration }}</p>
                @endif
                <p class="text-slate-700">{{ $calendar ? ($job['description'] ?? '') : Str::limit($job['description'], 160, preserveWords: true) }}</p>
                <p class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm font-semibold">
                    <span class="text-slate-600">{{ $visit->customerReference() }}</span>
                    <span @class(['text-emerald-800' => $visit->final_paid_at || ($visit->status === 'paid' && $visit->stage !== BookingStage::AwaitingFinalPayment)])>{{ $payment }}</span>
                </p>
            </div>
            <div @class([
                'col-span-full grid gap-3 [&_[data-flux-button]]:min-h-12 [&_[data-flux-button]]:rounded-xl [&_[data-flux-button]]:text-base [&_[data-flux-button]]:font-bold',
                '@xl/page:grid-cols-3' => $calendar,
                '@2xl/page:grid-cols-3' => ! $calendar,
            ])>
                <flux:button :href="$bookingUrl" class="border-royal! text-royal! hover:bg-blue-50!">
                    {{ __('View booking') }} <span class="sr-only">{{ $visit->customerReference() }}</span>
                </flux:button>
                <flux:button :href="'https://www.google.com/maps/dir/?api=1&destination='.rawurlencode($address)" target="_blank" rel="noopener noreferrer" icon="map"
                    class="border-royal! text-royal! hover:bg-blue-50!">
                    {{ __('Get directions') }} <span class="sr-only">{{ __('for :reference', ['reference' => $visit->customerReference()]) }} {{ __('(opens in a new tab)') }}</span>
                </flux:button>
                @if ($phone)
                    <flux:button :href="'tel:'.$phone" variant="primary" icon="phone" class="bg-sunshine! text-slate-950! hover:bg-yellow-300!">
                        {{ __('Call customer') }} <span class="sr-only">{{ __('for :reference', ['reference' => $visit->customerReference()]) }}</span>
                    </flux:button>
                @endif
            </div>
        </div>
    </article>
@endif
