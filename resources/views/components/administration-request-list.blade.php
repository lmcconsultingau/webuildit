@props(['resource', 'results', 'tabs', 'tab', 'filter', 'term', 'defaultSort', 'drafts' => null])

@php
    $isQuote = $resource === 'quote';
    $placeholder = $isQuote ? __('Name, email, mobile, address or reference') : __('Name, email, mobile, reference, subject or message');
@endphp

<div class="grid grid-cols-1 gap-6 [--color-accent:var(--color-royal)] [--color-accent-content:var(--color-royal)] [&_[data-flux-control]]:min-h-11 [&_[data-flux-control]]:text-base!">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <p class="mb-1 font-bold text-royal">{{ __('Administration') }}</p>
            <flux:heading level="1" class="font-display text-4xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-5xl!">
                {{ $isQuote ? __('Quotes') : __('Enquiries') }}
            </flux:heading>
        </div>
        @if ($isQuote)
            <x-administration-create-button />
        @endif
    </div>

    @if ($drafts)
        <x-administration-drafts :$drafts />
    @endif

    <form wire:submit="{{ $isQuote ? 'searchQuotes' : 'searchEnquiries' }}" role="search" class="grid grid-cols-[minmax(0,1fr)_auto] items-start gap-3 @2xl/page:grid-cols-[minmax(0,1fr)_auto_auto]">
        <div class="min-w-0">
            <flux:input wire:model="search" icon="magnifying-glass" maxlength="255" autocomplete="off"
                :aria-label="$isQuote ? __('Search quotes by name, email, mobile, address or reference') : __('Search enquiries by name, email, mobile, reference, subject or message')"
                :placeholder="$placeholder" class:input="min-h-12 rounded-xl!" />
            <flux:error name="search" />
        </div>
        <flux:button type="submit" variant="primary" class="min-h-12 cursor-pointer rounded-xl! bg-sunshine! px-5! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
            {{ __('Search') }}
        </flux:button>
        <div class="col-span-full @2xl/page:col-span-1">
            <flux:select wire:model.live="filter" :aria-label="$isQuote ? __('Filter quote requests') : __('Filter enquiries')" class="min-h-12 rounded-xl!">
                <flux:select.option value="">{{ $isQuote ? __('Verified requests') : __('Verified enquiries') }}</flux:select.option>
                <flux:select.option value="verification">{{ $isQuote ? __('Unverified requests') : __('Unverified enquiries') }}</flux:select.option>
                <flux:select.option value="spam">{{ __('Spam') }}</flux:select.option>
            </flux:select>
        </div>
    </form>

    <flux:tab.group>
        <div @class(['hidden' => $term !== '' || $filter !== ''])>
            <flux:tabs wire:model.live="tab" scrollable scrollable:fade aria-label="{{ $isQuote ? __('Quote lists') : __('Enquiry lists') }}"
                class="h-12! gap-2! @3xl/page:gap-5! [&_[data-flux-tab]]:cursor-pointer [&_[data-flux-tab]]:font-display [&_[data-flux-tab]]:text-base! [&_[data-flux-tab]]:font-extrabold! [&_[data-flux-tab]:not([data-selected])]:text-slate-700!">
                @foreach ($tabs as $key => $label)
                    <flux:tab :name="$key" wire:key="{{ $resource }}-tab-{{ $key }}">{{ __($label) }}</flux:tab>
                @endforeach
            </flux:tabs>
        </div>
        @if ($term !== '')
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-blue-50 px-4 py-2">
                <span>{{ match (true) {
                    ! $isQuote => __('Enquiries matching'),
                    $filter !== '' => __('Requests matching'),
                    default => __('All quotes matching'),
                } }} <strong>“{{ $term }}”</strong></span>
                <flux:button variant="ghost" wire:click="clearSearch" icon="x-mark" class="min-h-11 cursor-pointer text-royal!">{{ __('Clear search') }}</flux:button>
            </div>
        @endif
        @foreach ($tabs as $key => $label)
            <flux:tab.panel :name="$key" wire:key="{{ $resource }}-panel-{{ $key }}" class="pt-5!">
                @if ($tab === $key)
                    <div id="{{ $resource }}-results" class="grid grid-cols-1 gap-4">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <h2 class="font-display text-xl font-extrabold" aria-live="polite">
                                {{ trans_choice($isQuote ? '1 quote|:count quotes' : '1 enquiry|:count enquiries', $results->total()) }}
                            </h2>
                            <div class="flex min-w-0 items-center gap-3">
                                <flux:label for="{{ $resource }}-sort" class="shrink-0">{{ __('Sort by') }}</flux:label>
                                <flux:select id="{{ $resource }}-sort" wire:key="{{ $resource }}-sort-{{ $defaultSort }}" wire:model.live="sort">
                                    @if ($defaultSort !== 'newest')
                                        <flux:select.option value="default">{{ match ($defaultSort) {
                                            'accepted' => __('Oldest acceptance'),
                                            'history' => __('Recently closed'),
                                            'resolved' => __('Recently resolved'),
                                            default => __('Longest waiting'),
                                        } }}</flux:select.option>
                                    @endif
                                    @foreach (['newest' => 'Newest received', 'oldest' => 'Oldest received', 'activity' => 'Latest activity', 'name' => 'Customer name'] as $value => $option)
                                        <flux:select.option wire:key="{{ $resource }}-option-{{ $value }}" :value="$value === $defaultSort ? 'default' : $value">{{ __($option) }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                            </div>
                        </div>
                        {{ $slot }}
                        @if ($results->hasPages())
                            <flux:pagination :paginator="$results->onEachSide(1)" scroll-to="#{{ $resource }}-results"
                                class="flex-wrap [&_button:enabled]:cursor-pointer [&_button]:size-10! [&>div:nth-last-child(2)]:hidden! [&>div:last-child]:flex! [&>div:last-child]:max-w-full [&>div:last-child]:overflow-x-auto [&_button]:shrink-0" />
                        @endif
                    </div>
                @endif
            </flux:tab.panel>
        @endforeach
    </flux:tab.group>
</div>
