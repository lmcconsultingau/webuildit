<x-mail::layout>
<x-slot:header>
<x-mail::header :url="config('app.url')">We Build It</x-mail::header>
</x-slot:header>

# {{ $heading }}

@if ($forOwner && $summary)
{{ $summary }}

@if ($reply)
<p>{!! nl2br(e($reply['text'])) !!}</p>

@foreach (array_diff($reply['links'], $quote->job['productLinks']) as $link)
<p><a href="{{ $link }}">{{ $link }}</a></p>

@endforeach
@elseif ($quote->feedback)
<p>{{ $quote->feedback['reason'] }}<br>{!! nl2br(e($quote->feedback['comment'])) !!}</p>

@endif
@elseif ($forOwner)
{{ __('Please review the job and reply within one business day.') }}
@else
{{ __('We’ll review your request and get back to you within one business day.') }}
@endif

**{{ __('Quote reference') }}** {{ $quote->customerReference() }}

**{{ $forOwner ? __('Customer') : __('Your details') }}**

<p>{{ $quote->details['firstName'] }} {{ $quote->details['lastName'] }}<br>
{{ $quote->details['email'] }}<br>
{{ $quote->details['mobile'] }}</p>

@if ($forOwner)
<x-reply-to-customer :email="$quote->details['email']" :subject="__('We Build It quote :reference', ['reference' => $quote->customerReference()])" />

@endif
**{{ $quote->serviceNames() }}**

<p>{!! nl2br(e($quote->job['description'])) !!}</p>

<p>{{ $quote->job['address'] }}</p>

@if ($forOwner)
@if ($quote->job['metres'] === null)
**{{ __('Please check the travel distance manually. Google couldn’t confirm it.') }}**
@else
**{{ __('Driving distance') }}** {{ number_format($quote->job['metres'] / 1000, 1) }} km {{ __('one way') }}
@endif
@endif

@foreach ($quote->job['productLinks'] as $link)
<p>{{ __('Product :number', ['number' => $loop->iteration]) }} <a href="{{ $link }}" style="overflow-wrap: anywhere;">{{ $link }}</a></p>

@endforeach
@if ($photoLinks)
@foreach ($photoLinks as $link)
[{{ __('View photo :number', ['number' => $loop->iteration]) }}]({{ $link }})

@endforeach
{{ __('Keep these links private. They expire at :time (Melbourne time).', ['time' => $expires->format('g:i a, j F Y')]) }}
@elseif ($quote->job['photos'])
{{ trans_choice('One photo received.|:count photos received.', count($quote->job['photos'])) }}
@endif
@unless ($forOwner)
[{{ __('Manage your quote') }}]({{ $quote->accessUrl() }})

{{ __('Keep this link private. It expires in 24 hours.') }}
@endunless
</x-mail::layout>
