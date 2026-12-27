@props(['booking', 'bill'])
@use('App\Models\QuoteRequest')

<section id="print-receipt" class="hidden print:grid print:gap-6">
    <div class="flex items-center justify-between gap-4 border-b border-slate-300 pb-4">
        <h1 class="rounded-lg bg-royal px-3 py-2 [print-color-adjust:exact]">
            <img src="{{ asset('images/we-build-it.webp') }}" alt="We Build It" width="1400" height="260" class="w-40">
        </h1>
        <div class="text-right">
            <p class="text-lg font-bold">{{ __('Receipt') }} {{ $booking->customerReference() }}</p>
            @if (filled(config('app.business_abn')))
                <p>{{ __('ABN') }} {{ config('app.business_abn') }}</p>
            @endif
        </div>
    </div>
    <div class="grid grid-cols-2 gap-4">
        <div>
            <p class="text-lg font-bold">{{ trim($booking->details['firstName'].' '.$booking->details['lastName']) }}</p>
            <p>{{ $booking->job['address'] }}</p>
        </div>
        <div class="text-right">
            <p class="text-lg font-bold">{{ __('Paid in full') }}</p>
            <p>{{ $booking->final_paid_at->timezone('Australia/Melbourne')->format('j F Y, g:i a') }}</p>
        </div>
    </div>
    <div>
        <h2 class="text-lg font-bold">{{ QuoteRequest::serviceNamesFor($booking->job['services']) }}</h2>
        <p>{{ ($booking->work_finished_at ?? $booking->starts_at ?? $booking->final_paid_at)->timezone('Australia/Melbourne')->format('j F Y') }}</p>
    </div>
    <x-booking-bill :$booking :$bill class="break-inside-avoid border-t border-slate-300 pt-4" />
    <div class="border-t border-slate-300 pt-4">
        <p class="font-bold">{{ __('Thank you for choosing We Build It.') }}</p>
        @php($contact = 'webuildit.au'.route('contact', absolute: false))
        <p>{{ __('Questions about your receipt?') }}
            <flux:link :href="'https://'.$contact" class="text-royal! underline-offset-2!">{{ $contact }}</flux:link>
        </p>
    </div>
</section>
