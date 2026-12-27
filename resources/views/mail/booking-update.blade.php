@php
    $start = $booking->starts_at?->setTimezone('Australia/Melbourne');
    $due = $booking->payment_due_at?->setTimezone('Australia/Melbourne');
    $deposit = '$'.$booking::DEPOSIT;
@endphp
<x-mail::layout>
<x-slot:header>
<x-mail::header :url="config('app.url')">We Build It</x-mail::header>
</x-slot:header>

# {{ $heading }}

@if (! $forOwner)
{{ __('Hi :name,', ['name' => $booking->details['firstName']]) }}

@endif
@if ($booking->status === 'pending')
@if ($booking->payment_method === 'cash')
{{ __('Check whether you’ve received the :deposit cash deposit. Confirm receipt in Administration before the deadline.', ['deposit' => $deposit]) }}
@else
{{ __('The :deposit deposit is still pending. Check :method for payment before contacting the customer.', ['deposit' => $deposit, 'method' => $booking->payment_method === 'payid' ? __('your bank account') : 'Stripe']) }}
@endif

{{ __('Payment deadline') }} **{{ $due->format('g:i a, j F Y') }}**
@elseif ($booking->status === 'requested')
@if ($forOwner)
@if (! empty($booking->job['reviewReasons']))
**{{ __('Why this booking needs approval') }}**

@foreach ($booking->job['reviewReasons'] as $reason)
- {{ $reason }}
@endforeach

@endif
{{ __('Review the job and contact the customer to agree on the visit and price. No deposit has been taken.') }}
@else
{{ __('We’ll review your job and get in touch to confirm the details. Your visit hasn’t been booked yet and there’s nothing to pay now.') }}
@endif
@elseif ($forOwner)
{{ __('The customer has paid the :deposit deposit.', ['deposit' => $deposit]) }}
@else
{{ __('Thanks for your :deposit deposit. It counts towards the cost of your visit.', ['deposit' => $deposit]) }}
@endif

**{{ __('Booking reference') }}** {{ $booking->customerReference() }}

@if ($forOwner)
**{{ __('Customer') }}** {{ $booking->details['firstName'] }} {{ $booking->details['lastName'] }}

{{ $booking->details['mobile'] }}

@if (filled($booking->details['email']))
{{ $booking->details['email'] }}

<x-reply-to-customer :email="$booking->details['email']" :subject="__('We Build It booking :reference', ['reference' => $booking->customerReference()])" />

@endif
@endif
@if ($start)
**{{ $booking->status === 'paid' ? __('Visit') : __('Requested time') }}**

{{ $start->format('l j F Y, g:i a') }} {{ __('to') }} {{ $start->addMinutes($booking->minutes)->format('g:i a') }} {{ __('Melbourne time') }}

@endif
**{{ __('Address') }}** {{ $booking->job['address'] }}

**{{ __('Services') }}** {{ collect(['flatpack' => __('Flatpack assembly'), 'setup' => __('Product setup')])->only($booking->job['services'])->join(' '.__('and').' ') }}

@if ($forOwner && $booking->status !== 'pending')
{{ $booking->job['description'] }}

@if (filled($booking->job['accessNotes'] ?? null))
**{{ __('Parking and access') }}**

{{ $booking->job['accessNotes'] }}

@endif
@foreach ($booking->job['productLinks'] ?? [] as $product)
[{{ __('Product :number', ['number' => $loop->iteration]) }} ({{ parse_url($product, PHP_URL_HOST) }})]({{ $product }})

@endforeach
@if ($photoLinks)
**{{ __('Job photos') }}**

@foreach ($photoLinks as $link)
[{{ __('View photo :number', ['number' => $loop->iteration]) }}]({{ $link }})

@endforeach
{{ __('Keep these links private. They expire at :time on :date (Melbourne time).', [
    'time' => $photoLinksExpireAt->format('g:i a'),
    'date' => $photoLinksExpireAt->format('j F Y'),
]) }}

@endif
@endif
@if ($booking->status === 'paid' && $booking->labour !== null)
**{{ __('Estimated total') }}** {{ '$'.($booking->labour + $booking->travel_fee) }}

**{{ __('Deposit paid') }}** {{ $deposit }}

**{{ __('Estimated balance') }}** {{ '$'.($booking->labour + $booking->travel_fee - $booking::DEPOSIT) }}

@if (! $forOwner)
{{ __('The final price depends on the time worked, with a one hour minimum. We accept cash when we finish. If you’d like to pay online, we can email you a link.') }}
@endif
@endif

@if (! $forOwner)
{{ __('Thanks,') }}<br>
We Build It
@endif
</x-mail::layout>
