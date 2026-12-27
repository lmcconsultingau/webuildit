@use('Illuminate\Support\Str')

<x-administration-request-list resource="enquiry" :results="$enquiries" :$tabs :$tab :$filter :$term :$defaultSort>
    @forelse ($enquiries as $enquiry)
        @php
            $latest = collect($enquiry->messages())->last(fn ($entry) => $entry['from'] !== 'system');
            $preview = Str::limit(Str::squish($latest['text'] ?? ''), 115);
        @endphp
        <article wire:key="enquiry-{{ $enquiry->id }}" class="relative grid min-w-0 grid-cols-1 items-center gap-3 rounded-2xl border border-slate-200 bg-white p-5 transition-colors hover:border-royal focus-within:ring-2 focus-within:ring-royal @3xl/page:grid-cols-[minmax(0,2fr)_minmax(0,3fr)_auto] @3xl/page:gap-5 @3xl/page:px-6">
            <div>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-sm font-bold text-royal">{{ $enquiry->customerReference() }}</span>
                    <x-administration-enquiry-status :$enquiry />
                </div>
                <h3 class="mt-2 font-display text-lg font-extrabold">{{ $enquiry->customerName() }}</h3>
                @if ($enquiry->related_reference)
                    <p class="text-sm text-slate-700">{{ __('Related reference') }} {{ $enquiry->related_reference }}</p>
                @endif
            </div>
            <div class="grid min-w-0 gap-1">
                <p class="font-bold">{{ $enquiry->subject }}</p>
                @if ($preview !== '')
                    <p class="line-clamp-2 text-slate-700">{{ ($latest['from'] === 'business' ? __('We Build It') : __('Customer')).' · '.$preview }}</p>
                @endif
                <p class="mt-1 text-sm text-slate-700">{{ __('Received') }} {{ $enquiry->created_at->timezone('Australia/Melbourne')->format('j M Y') }}</p>
                <p class="text-sm text-slate-700">{{ __('Latest activity') }} {{ $enquiry->updated_at->timezone('Australia/Melbourne')->format('j M Y, g:i a') }}</p>
            </div>
            <div class="grid border-t border-slate-200 pt-3 @3xl/page:border-0 @3xl/page:pt-0">
                <flux:button :href="route('administration.enquiries.show', $enquiry)" icon:trailing="arrow-right"
                    class="static! min-h-11 rounded-xl! border-royal! font-display font-extrabold! text-royal! after:absolute after:inset-0 after:rounded-2xl hover:bg-blue-50!">
                    {{ __('View enquiry') }} <span class="sr-only">{{ $enquiry->customerReference() }}</span>
                </flux:button>
            </div>
        </article>
    @empty
        <p class="rounded-2xl border border-slate-200 bg-white p-5 text-slate-700">
            {{ match (true) {
                $term !== '' => __('No enquiries match your search.'),
                $filter !== '' => __('No enquiries match this filter.'),
                $tab === 'attention' => __('No enquiries need attention.'),
                default => __('No enquiries in this list.'),
            } }}
        </p>
    @endforelse
</x-administration-request-list>
