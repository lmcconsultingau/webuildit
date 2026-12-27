@props(['quote'])
@use('App\Models\BookingRequest')

<section id="print-quote" class="hidden print:grid print:gap-6">
    <div class="flex items-center justify-between gap-4 border-b border-slate-300 pb-4">
        <h1 class="rounded-lg bg-royal px-3 py-2 [print-color-adjust:exact]">
            <img src="{{ asset('images/we-build-it.webp') }}" alt="We Build It" width="1400" height="260" class="w-40">
        </h1>
        <p class="text-lg font-bold">{{ __('Quote') }} {{ $quote->customerReference() }}</p>
    </div>
    <div>
        <p class="text-lg font-bold">{{ $quote->customerName() }}</p>
        <p>{{ $quote->job['address'] }}</p>
        <p>{{ __('Valid until') }} {{ $quote->expires_at->timezone('Australia/Melbourne')->format('j F Y, g:i a') }} {{ __('Melbourne time') }}</p>
    </div>
    <div class="grid gap-2">
        <h2 class="text-lg font-bold">{{ $quote->serviceNames() }}</h2>
        <p class="whitespace-pre-line">{{ $quote->job['description'] }}</p>
        @if ($note = $quote->versions[$quote->version() - 1]['note'] ?? '')
            <p class="whitespace-pre-line">{{ $note }}</p>
        @endif
    </div>
    <div class="break-inside-avoid border-t border-slate-300 pt-4">
        <x-quote-estimate :minutes="$quote->minutes" :labour="$quote->labourPrice()" :travel="$quote->travel_fee"
            :metres="$quote->job['metres'] ?? null" show-deposit />
        @php($contact = 'webuildit.au'.route('contact', absolute: false))
        <h2 class="mt-5 text-lg font-bold">{{ __('Ready to get your weekend back?') }}</h2>
        <p class="mt-2">
            {{ __('Visit') }}
            <flux:link :href="'https://'.$contact" class="whitespace-nowrap text-royal! decoration-current! underline-offset-2!">{{ $contact }}</flux:link>
            {{ __('and include your quote reference. We’ll help you find a time that suits you and take care of the rest.') }}
        </p>
        <p class="mt-2">{{ __('Your $:deposit deposit goes towards your final bill.', ['deposit' => BookingRequest::DEPOSIT]) }}</p>
    </div>
</section>
