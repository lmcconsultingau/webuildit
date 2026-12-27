@use('Illuminate\Support\Str')

<x-administration-request-list resource="quote" :results="$quotes" :$drafts :$tabs :$tab :$filter :$term :$defaultSort>
    @forelse ($quotes as $quote)
        @php
            $locality = Str::beforeLast($quote->job['address'], ', Australia');
            $suburb = Str::of($locality)->replaceMatches('/[,\s]+(?:VIC|Victoria)(?:[,\s]+\d{4})?$/iu', '')->afterLast(',')->trim();
        @endphp
        <article wire:key="quote-{{ $quote->id }}" class="relative grid min-w-0 grid-cols-1 items-center gap-3 rounded-2xl border border-slate-200 bg-white p-5 transition-colors hover:border-royal focus-within:ring-2 focus-within:ring-royal @3xl/page:grid-cols-[1fr_1fr_auto] @3xl/page:gap-5 @3xl/page:px-6">
            <div>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-sm font-bold text-royal">{{ $quote->customerReference() }}</span>
                    <x-administration-quote-status :$quote />
                </div>
                <h3 class="mt-2 font-display text-lg font-extrabold">{{ $quote->customerName() }}</h3>
                <p class="text-slate-700">{{ $suburb }}</p>
            </div>
            <div class="grid gap-1">
                <p class="font-bold">{{ $quote->serviceNames() }}</p>
                <p class="text-sm text-slate-700">{{ $quote->assistance ? __('Created') : __('Received') }} {{ $quote->created_at->timezone('Australia/Melbourne')->format('j M Y') }}</p>
                <p class="text-sm text-slate-700">{{ __('Latest activity') }} {{ $quote->updated_at->timezone('Australia/Melbourne')->format('j M Y, g:i a') }}</p>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-3 @3xl/page:grid @3xl/page:justify-items-end @3xl/page:border-0 @3xl/page:pt-0">
                @if ($quote->total() !== null)
                    <p class="font-semibold">{{ __('Estimate') }} <strong>{{ '$'.$quote->total() }}</strong></p>
                @endif
                <flux:button :href="route('administration.quotes.show', $quote)" icon:trailing="arrow-right"
                    class="static! min-h-11 rounded-xl! border-royal! font-display font-extrabold! text-royal! after:absolute after:inset-0 after:rounded-2xl hover:bg-blue-50!">
                    {{ __('View quote') }} <span class="sr-only">{{ $quote->customerReference() }}</span>
                </flux:button>
            </div>
        </article>
    @empty
        <p class="rounded-2xl border border-slate-200 bg-white p-5 text-slate-700">
            {{ match (true) {
                $term !== '' => __('No quotes match your search.'),
                $filter !== '' => __('No requests match this filter.'),
                $tab === 'attention' => __('No quotes need attention.'),
                default => __('No quotes in this list.'),
            } }}
        </p>
    @endforelse
</x-administration-request-list>
