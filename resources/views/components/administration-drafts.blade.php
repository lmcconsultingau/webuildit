@props(['drafts'])

@if ($drafts->total())
    <flux:accordion class="rounded-2xl border border-blue-100 bg-blue-50 px-5">
        <flux:accordion.item :expanded="$drafts->currentPage() > 1">
            <flux:accordion.heading data-pagination-heading="{{ $drafts->getPageName() }}" class="min-h-14 cursor-pointer font-display text-lg! font-extrabold!">
                {{ __('My drafts') }}
                <flux:badge color="blue" class="ms-2">{{ $drafts->total() }}</flux:badge>
            </flux:accordion.heading>
            <flux:accordion.content>
                <p class="text-sm text-slate-700">{{ __('Drafts are deleted after 30 days without changes.') }}</p>
                <ul class="mt-3 divide-y divide-blue-100">
                    @foreach ($drafts as $draft)
                        @php
                            $details = $draft->payload['details'];
                            $name = trim($details['firstName'].' '.$details['lastName']);
                        @endphp
                        <li wire:key="draft-{{ $draft->id }}" class="grid grid-cols-1 items-center gap-3 py-4 @xl/page:grid-cols-[minmax(0,1fr)_auto]">
                            <div class="grid grid-cols-1 gap-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <flux:badge color="amber" size="sm">{{ __('Draft') }}</flux:badge>
                                    <strong class="text-lg text-slate-950">{{ $name ?: __('Customer details incomplete') }}</strong>
                                </div>
                                <p class="text-slate-800">{{ $details['mobile'] ?: $details['email'] }}</p>
                                <p class="text-sm text-slate-700">{{ __('Last edited') }} {{ $draft->updated_at->timezone('Australia/Melbourne')->format('j M Y, g:i a') }}</p>
                            </div>
                            <flux:button :href="route($draft->booking ? 'administration.bookings.create' : 'administration.quotes.create', ['draft' => $draft->id])"
                                icon:trailing="arrow-right" class="min-h-11 rounded-xl! border-royal! font-bold! text-royal! hover:bg-blue-50!">
                                {{ __('Resume draft') }} <span class="sr-only">{{ $name ?: $details['mobile'] ?: $details['email'] }}</span>
                            </flux:button>
                        </li>
                    @endforeach
                </ul>
                @if ($drafts->hasPages())
                    <flux:pagination :paginator="$drafts->onEachSide(1)" class="flex-wrap [&_button:enabled]:cursor-pointer" />
                @endif
            </flux:accordion.content>
        </flux:accordion.item>
    </flux:accordion>
@endif
