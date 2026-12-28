@use('App\Models\BookingRequest')
@use('App\Models\BookingStage')

<div class="grid grid-cols-1 gap-6 [--color-accent:var(--color-royal)] [--color-accent-content:var(--color-royal)] [&_[data-flux-control]]:min-h-11 [&_[data-flux-control]]:text-base!">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <p class="mb-1 font-bold text-royal">{{ __('Administration') }}</p>
            <flux:heading level="1" class="font-display text-4xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-5xl!">
                {{ __('Bookings') }}
            </flux:heading>
        </div>
        <x-administration-create-button booking />
    </div>

    <x-administration-drafts :$drafts />

    <div x-data="{ filtersOpen: false }" class="grid grid-cols-1 gap-4">
        <x-administration-search submit="searchBookings" :label="__('Search all bookings by name, mobile, address or reference')"
            :placeholder="__('Name, mobile, address or reference')" field-class="col-span-full @2xl/page:col-span-1"
            class="grid grid-cols-2 gap-3 @2xl/page:grid-cols-[1fr_auto_auto]">
            <flux:button type="submit" variant="primary" class="min-h-12 cursor-pointer rounded-xl! bg-sunshine! px-6! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
                {{ __('Search') }}
            </flux:button>
            <flux:button x-ref="filtersButton" x-on:click="filtersOpen = !filtersOpen" x-bind:aria-expanded="filtersOpen" aria-controls="booking-filters"
                icon="adjustments-horizontal" class="min-h-12 cursor-pointer rounded-xl! border-royal! font-display text-base! font-extrabold! text-royal! hover:bg-blue-50!">
                {{ __('Filters') }}
                @if ($filterCount = count(array_filter([$stage, $payment, $from, $until])))
                    ({{ $filterCount }})
                @endif
            </flux:button>
        </x-administration-search>

        <div id="booking-filters" x-cloak x-show="filtersOpen" class="grid min-w-0 grid-cols-1 gap-4 rounded-2xl bg-blue-50 p-5 @md/page:grid-cols-2 @4xl/page:grid-cols-4">
            <flux:input type="date" wire:model.live="from" :label="__('Visit from')" :max="$until ?: null" />
            <flux:input type="date" wire:model.live="until" :label="__('Visit to')" :min="$from ?: null" />
            <flux:select wire:model.live="stage" :label="__('Booking status')">
                <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
                @foreach (BookingStage::cases() as $status)
                    <flux:select.option :value="$status->value">{{ $status->label() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model.live="payment" :label="__('Payment status')">
                <flux:select.option value="">{{ __('All payments') }}</flux:select.option>
                <flux:select.option value="pending">{{ __('Deposit pending') }}</flux:select.option>
                <flux:select.option value="deposit">{{ __('Deposit paid') }}</flux:select.option>
                <flux:select.option value="balance">{{ __('Outstanding balance') }}</flux:select.option>
                <flux:select.option value="paid">{{ __('Paid in full') }}</flux:select.option>
                <flux:select.option value="refunded">{{ __('Refunded') }}</flux:select.option>
            </flux:select>
            <flux:button wire:click="clearFilters" x-on:click="$refs.filtersButton.focus()" variant="ghost" class="col-span-full min-h-11 cursor-pointer justify-self-end text-base! font-bold! text-royal!">
                {{ __('Clear filters') }}
            </flux:button>
        </div>
    </div>

    <flux:tab.group>
        <div @class(['hidden' => $term !== ''])>
            <flux:tabs wire:model.live="tab" scrollable scrollable:fade aria-label="{{ __('Booking lists') }}"
                class="h-12! gap-2! @3xl/page:gap-5! [&_[data-flux-tab]]:cursor-pointer [&_[data-flux-tab]]:font-display [&_[data-flux-tab]]:text-base! [&_[data-flux-tab]]:font-extrabold! [&_[data-flux-tab]:not([data-selected])]:text-slate-700!">
                @foreach ($tabs as $key => $label)
                    <flux:tab :name="$key">{{ __($label) }}</flux:tab>
                @endforeach
            </flux:tabs>
        </div>
        @if ($term !== '')
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-blue-50 px-4 py-2">
                <span>{{ __('All bookings matching') }} <strong>“{{ $term }}”</strong></span>
                <flux:button variant="ghost" wire:click="clearSearch" icon="x-mark" class="min-h-11 cursor-pointer text-royal!">{{ __('Clear search') }}</flux:button>
            </div>
        @elseif (isset(BookingRequest::ATTENTION[$attention]))
            <div class="mt-4 flex flex-wrap items-center justify-between gap-2 rounded-xl bg-blue-50 px-4 py-2">
                <strong>{{ __(BookingRequest::ATTENTION[$attention]) }}</strong>
                <flux:button variant="ghost" wire:click="$set('attention', '')" x-on:click="$wire.$el.querySelector('[role=tab][aria-selected=true]').focus()"
                    icon="x-mark" class="min-h-11 cursor-pointer text-royal!">{{ __('Show all needing attention') }}</flux:button>
            </div>
        @endif
        @foreach ($tabs as $key => $label)
            <flux:tab.panel :name="$key" class="pt-5!">
                @if ($tab === $key)
                    <div id="booking-results" class="grid grid-cols-1 gap-4">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <h2 class="font-display text-xl font-extrabold" aria-live="polite" tabindex="-1" data-pagination-heading="{{ $bookings->getPageName() }}">
                                {{ trans_choice('1 booking|:count bookings', $bookings->total()) }}
                            </h2>
                            <div class="flex min-w-0 items-center gap-3">
                                <flux:label for="booking-sort" class="shrink-0">{{ __('Sort by') }}</flux:label>
                                <flux:select id="booking-sort" wire:key="booking-sort-{{ $defaultSort }}" wire:model.live="{{ $term !== '' ? 'searchSort' : 'sort' }}">
                                    @if ($defaultSort === 'waiting')
                                        <flux:select.option value="default">{{ __('Longest waiting') }}</flux:select.option>
                                    @elseif ($defaultSort === 'finished')
                                        <flux:select.option value="default">{{ __('Recently finished') }}</flux:select.option>
                                    @endif
                                    @foreach (['earliest' => 'Earliest visit', 'latest' => 'Latest visit', 'newest' => 'Newest booking', 'oldest' => 'Oldest booking'] as $value => $option)
                                        <flux:select.option :value="$defaultSort === $value ? 'default' : $value">{{ __($option) }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                            </div>
                        </div>
                        @forelse ($bookings as $booking)
                            <x-administration-visit :visit="$booking" listing wire:key="booking-{{ $booking->id }}" />
                        @empty
                            <p class="rounded-2xl border border-slate-200 bg-white p-5 text-slate-700">
                                {{ match (true) {
                                    $term !== '' || $filterCount > 0 => __('No bookings match your search or filters.'),
                                    $tab === 'attention' => __('No bookings need attention.'),
                                    $tab === 'today' => __('No visits scheduled for today.'),
                                    default => __('No bookings in this list.'),
                                } }}
                            </p>
                        @endforelse
                        @if ($bookings->hasPages())
                            <flux:pagination :paginator="$bookings->onEachSide(1)" scroll-to="#booking-results"
                                class="flex-wrap [&_button:enabled]:cursor-pointer [&_button]:size-10! [&>div:nth-last-child(2)]:hidden! [&>div:last-child]:flex! [&>div:last-child]:max-w-full [&>div:last-child]:overflow-x-auto [&_button]:shrink-0" />
                        @endif
                    </div>
                @endif
            </flux:tab.panel>
        @endforeach
    </flux:tab.group>
</div>

@include('partials.pagination-focus')
