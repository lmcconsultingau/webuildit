<x-mail::layout>
<x-slot:header>
<x-mail::header :url="config('app.url')">We Build It</x-mail::header>
</x-slot:header>

# {{ $heading }}

**{{ __('Enquiry reference') }}** {{ $enquiry->customerReference() }}

**{{ __('Customer') }}**

<p>{{ $enquiry->details['firstName'] }} {{ $enquiry->details['lastName'] }}<br>
{{ $enquiry->details['email'] }}
@if (filled($enquiry->details['mobile']))
<br>{{ $enquiry->details['mobile'] }}
@endif
</p>

@if ($enquiry->related_reference !== null)
<p><strong>{{ $enquiry->relatedReferenceLabel() }}</strong> {{ $enquiry->related_reference }}</p>
@endif

<p><strong>{{ $enquiry->subject }}</strong></p>

<p>{!! nl2br(e($entry['text'] ?? $enquiry->message)) !!}</p>

@foreach ($entry['links'] ?? [] as $link)
<p><a href="{{ $link }}">{{ $link }}</a></p>

@endforeach
@if (! empty($entry['photos']))
{{ trans_choice('One photo attached.|:count photos attached.', count($entry['photos'])) }}
@endif
</x-mail::layout>
