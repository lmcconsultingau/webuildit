<div>
    <x-request-header :title="__('My')" :highlight="__('account.')" :description="__('Welcome, :name.', ['name' => $firstName])" />

    <div class="mx-auto grid w-[90%] max-w-5xl gap-8 py-7 [--color-accent-content:var(--color-royal)] @3xl/page:gap-10 @3xl/page:py-10">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div class="grid w-full gap-3 @min-[30rem]/page:flex @min-[30rem]/page:w-auto">
                <flux:button :href="route('booking')" variant="primary" icon:trailing="arrow-right"
                    class="min-h-13 rounded-xl! bg-sunshine! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300! @3xl/page:text-lg!">
                    {{ __('Book a visit') }}
                </flux:button>
                <flux:button :href="route('quote')" variant="primary" icon:trailing="arrow-right"
                    class="min-h-13 rounded-xl! bg-royal! font-display text-base! font-extrabold! text-white! hover:bg-blue-800! @3xl/page:text-lg!">
                    {{ __('Request a free quote') }}
                </flux:button>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @can('access administration')
                    <flux:button :href="route('administration')" variant="ghost" icon="lock-closed" class="min-h-11 text-base! font-semibold! text-royal! hover:bg-blue-50!">
                        {{ __('Administration') }}
                    </flux:button>
                @endcan
                <flux:button :href="route('profile.edit')" variant="ghost" icon="cog" class="min-h-11 text-base! font-semibold! text-royal! hover:bg-blue-50!">
                    {{ __('Account settings') }}
                </flux:button>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <flux:button type="submit" variant="ghost" class="min-h-11 cursor-pointer text-base! font-semibold! text-royal! hover:bg-blue-50!">
                        {{ __('Log out') }}
                    </flux:button>
                </form>
            </div>
        </div>

        @if ($upcoming->isNotEmpty())
            <section aria-labelledby="upcoming-visits" class="grid gap-4">
                <flux:heading level="2" id="upcoming-visits" class="font-display text-3xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-4xl!">
                    {{ __('Upcoming visits') }}
                </flux:heading>
                @foreach ($upcoming as $visit)
                    <x-account-booking wire:key="visit-{{ $visit->id }}" :booking="$visit" upcoming />
                @endforeach
            </section>
        @endif

        @if ($upcoming->isEmpty() && $bookings->isEmpty() && $history->isEmpty() && $quotes->isEmpty() && $quoteHistory->isEmpty() && $enquiries->isEmpty() && $enquiryHistory->isEmpty()
            && ! $bookings->hasPages() && ! $history->hasPages() && ! $quotes->hasPages() && ! $quoteHistory->hasPages() && ! $enquiries->hasPages() && ! $enquiryHistory->hasPages())
            <section class="rounded-2xl bg-blue-50 p-6 @3xl/page:p-8">
                <flux:heading level="2" class="font-display text-2xl! font-extrabold! text-slate-950">
                    {{ __('You’re all set.') }}
                </flux:heading>
                <p class="mt-2 text-lg text-pretty">{{ __('When you book a visit, request a quote or send us a message while logged in, you’ll find it here.') }}</p>
            </section>
        @else
            <section id="activity" aria-label="{{ __('Your activity') }}">
                <flux:tab.group>
                    <flux:tabs wire:model="tab" aria-label="{{ __('Account activity') }}"
                        class="h-12! gap-1! border-slate-300! @3xl/page:gap-5! [&_[data-flux-tab]]:cursor-pointer [&_[data-flux-tab]]:font-display [&_[data-flux-tab]]:font-extrabold! [&_[data-flux-tab]:not([data-selected])]:text-slate-700! @min-[24rem]/page:[&_[data-flux-tab]]:text-lg!">
                        <flux:tab name="bookings">{{ __('Bookings') }}</flux:tab>
                        <flux:tab name="quotes">{{ __('Quotes') }}</flux:tab>
                        <flux:tab name="enquiries">
                            {{ __('Enquiries') }}
                            @if ($unreadEnquiries)
                                <span class="inline-flex min-w-5 justify-center rounded-full bg-royal px-1 text-sm text-white">{{ $unreadEnquiries }}<span class="sr-only"> {{ __('unread') }}</span></span>
                            @endif
                        </flux:tab>
                    </flux:tabs>

                    <flux:tab.panel name="bookings">
                        <div class="grid gap-8" @if ($bookings->contains('status', 'pending')) wire:poll.30s.visible @endif>
                            @foreach (['bookings' => $bookings, 'history' => $history] as $group => $records)
                                @if ($records->isNotEmpty() || $records->hasPages())
                                    <section wire:key="{{ $group }}" id="{{ $group }}-list" aria-labelledby="{{ $group }}-heading" class="grid gap-4">
                                        <flux:heading level="2" id="{{ $group }}-heading" tabindex="-1" data-pagination-heading="{{ $records->getPageName() }}"
                                            class="font-display text-2xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-3xl!">
                                            {{ $group === 'bookings' ? __('Active bookings') : __('Booking history') }}
                                        </flux:heading>
                                        @foreach ($records as $booking)
                                            <x-account-booking wire:key="{{ $group }}-{{ $booking->id }}" :booking="$booking" />
                                        @endforeach
                                        @if ($records->hasPages())
                                            <flux:pagination :paginator="$records" scroll-to="#{{ $group }}-list" />
                                        @endif
                                    </section>
                                @endif
                            @endforeach
                            @if ($bookings->isEmpty() && $history->isEmpty() && ! $bookings->hasPages() && ! $history->hasPages())
                                <p>{{ $upcoming->isEmpty() ? __('You haven’t made any bookings while logged in.') : __('Your upcoming visits are listed above.') }}</p>
                            @endif
                        </div>
                    </flux:tab.panel>

                    <flux:tab.panel name="quotes">
                        <div class="grid gap-8">
                            @foreach (['quotes' => $quotes, 'quoteHistory' => $quoteHistory] as $group => $records)
                                @if ($records->isNotEmpty() || $records->hasPages())
                                    <section wire:key="{{ $group }}" id="{{ $group }}-list" aria-labelledby="{{ $group }}-heading" class="grid gap-4">
                                        <flux:heading level="2" id="{{ $group }}-heading" tabindex="-1" data-pagination-heading="{{ $records->getPageName() }}"
                                            class="font-display text-2xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-3xl!">
                                            {{ $group === 'quotes' ? __('Active quotes') : __('Quote history') }}
                                        </flux:heading>
                                        @foreach ($records as $quote)
                                            <x-account-quote wire:key="{{ $group }}-{{ $quote->id }}" :quote="$quote" />
                                        @endforeach
                                        @if ($records->hasPages())
                                            <flux:pagination :paginator="$records" scroll-to="#{{ $group }}-list" />
                                        @endif
                                    </section>
                                @endif
                            @endforeach
                            @if ($quotes->isEmpty() && $quoteHistory->isEmpty() && ! $quotes->hasPages() && ! $quoteHistory->hasPages())
                                <p>{{ __('You haven’t requested any quotes while logged in.') }}</p>
                            @endif
                        </div>
                    </flux:tab.panel>

                    <flux:tab.panel name="enquiries">
                        <div class="grid gap-8">
                            @foreach (['enquiries' => $enquiries, 'enquiryHistory' => $enquiryHistory] as $group => $records)
                                @if ($records->isNotEmpty() || $records->hasPages())
                                    <section wire:key="{{ $group }}" id="{{ $group }}-list" aria-labelledby="{{ $group }}-heading" class="grid gap-4">
                                        <flux:heading level="2" id="{{ $group }}-heading" tabindex="-1" data-pagination-heading="{{ $records->getPageName() }}"
                                            class="font-display text-2xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-3xl!">
                                            {{ $group === 'enquiries' ? __('Active enquiries') : __('Enquiry history') }}
                                        </flux:heading>
                                        @foreach ($records as $enquiry)
                                            <x-account-enquiry wire:key="{{ $group }}-{{ $enquiry->id }}" :enquiry="$enquiry" :related-url="$relatedUrls[strtoupper((string) $enquiry->related_reference)] ?? null" />
                                        @endforeach
                                        @if ($records->hasPages())
                                            <flux:pagination :paginator="$records" scroll-to="#{{ $group }}-list" />
                                        @endif
                                    </section>
                                @endif
                            @endforeach
                            @if ($enquiries->isEmpty() && $enquiryHistory->isEmpty() && ! $enquiries->hasPages() && ! $enquiryHistory->hasPages())
                                <p>{{ __('You haven’t sent any enquiries yet.') }}</p>
                            @endif
                        </div>
                    </flux:tab.panel>
                </flux:tab.group>
            </section>
        @endif
    </div>
</div>

@include('partials.pagination-focus')
