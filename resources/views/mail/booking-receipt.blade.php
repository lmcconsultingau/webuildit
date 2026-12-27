@use('App\Actions\BookingBill')
@use('App\Models\QuoteRequest')
<x-mail::layout>
<x-slot:header>
<x-mail::header :url="config('app.url')">We Build It</x-mail::header>
</x-slot:header>

# {{ __('Receipt') }} {{ $booking->customerReference() }}

@if (filled(config('app.business_abn')))
{{ __('ABN') }} {{ config('app.business_abn') }}

@endif
{{ __('Thank you for choosing We Build It. We’ve received your payment in full.') }}

**{{ QuoteRequest::serviceNamesFor($booking->job['services']) }}**<br>
{{ ($booking->work_finished_at ?? $booking->starts_at ?? $booking->final_paid_at)->timezone('Australia/Melbourne')->format('j F Y') }}

<x-mail::table>
| {{ __('Charges') }} | {{ __('Amount') }} |
| :--- | ---: |
| {{ __('Labour') }} | {{ BookingBill::money($bill->labourCents) }} |
| {{ __('Travel') }} | {{ $bill->travelCents ? BookingBill::money($bill->travelCents) : __('Free') }} |
| **{{ __('Final total') }}** | **{{ BookingBill::money($bill->totalCents) }}** |
| {{ __('Deposit paid') }} | −${{ $booking::DEPOSIT }} |
@if ($booking->final_paid_cents)
| {{ __('Final payment') }} ({{ BookingBill::methodLabel($booking->final_payment_method) }}) | −{{ BookingBill::money($booking->final_paid_cents) }} |
@endif
| **{{ __('Balance due') }}** | **$0** |
</x-mail::table>

**{{ __('Paid in full') }}** {{ $booking->final_paid_at->timezone('Australia/Melbourne')->format('j F Y, g:i a') }} {{ __('Melbourne time') }}

<x-mail::button :url="$booking->user_id ? route('dashboard') : $booking->accessUrl()">
{{ $booking->user_id ? __('View in My account') : __('View and print receipt') }}
</x-mail::button>

@if (! $booking->user_id)
{{ __('This private booking link expires in 24 hours. Please keep it to yourself.') }}
@endif
</x-mail::layout>
