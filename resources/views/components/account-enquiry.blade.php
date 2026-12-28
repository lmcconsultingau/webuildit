@props(['enquiry', 'relatedUrl' => null, 'detail' => false])
@use('App\Models\EnquiryStage')
@php
    $colour = match ($enquiry->stage) {
        EnquiryStage::AwaitingCustomer => 'amber',
        EnquiryStage::Resolved => 'green',
        default => 'blue',
    };
@endphp
<article {{ $attributes->class(['grid min-w-0 grid-cols-1 gap-5 rounded-2xl p-5 @3xl/page:p-7',
    'bg-blue-50' => $detail, 'border border-slate-300 @3xl/page:grid-cols-[1fr_auto] @3xl/page:items-center' => ! $detail]) }}>
    <div class="grid min-w-0 gap-2 wrap-anywhere">
        <div class="flex flex-wrap items-center gap-2">
            <flux:badge :color="$colour">{{ $enquiry->stage->label() }}</flux:badge>
            @if ($enquiry->unread && ! $detail)
                <flux:badge color="blue" variant="solid">{{ __('New reply') }}</flux:badge>
            @endif
        </div>
        <flux:heading :level="$detail ? 2 : 3" class="font-display text-xl! font-extrabold! text-slate-950 @3xl/page:text-2xl!">{{ $enquiry->subject }}</flux:heading>
        <span class="font-bold text-royal">{{ $enquiry->customerReference() }}</span>
        <p class="flex items-center gap-2">
            <flux:icon.clock class="size-5 shrink-0 text-royal" />
            {{ __('Last activity :date', ['date' => $enquiry->updated_at->timezone('Australia/Melbourne')->format('j F Y, g:i a')]) }}
        </p>
        @if ($enquiry->related_reference)
            <p>{{ __('Related reference') }}
                @if ($relatedUrl)
                    <flux:link :href="$relatedUrl" class="text-royal!">{{ $enquiry->related_reference }}</flux:link>
                @else
                    {{ $enquiry->related_reference }}
                @endif
            </p>
        @endif
        @unless ($detail)
            <p class="line-clamp-2 text-slate-700">{{ $enquiry->message }}</p>
        @endunless
    </div>
    @unless ($detail)
        <flux:button :href="route('enquiries.show', $enquiry->reference)" variant="outline"
            class="min-h-12 rounded-xl! border-royal! text-base! font-semibold! text-royal! hover:bg-blue-50!">
            {{ __('View enquiry') }} <span class="sr-only">{{ $enquiry->customerReference() }}</span>
        </flux:button>
    @endunless
</article>
