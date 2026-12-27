@props(['email', 'subject'])

@php
    $recipient = str_replace('%40', '@', rawurlencode($email));
    $url = 'mailto:'.$recipient.'?subject='.rawurlencode($subject);
@endphp

<x-mail::button :url="$url">
{{ __('Reply to customer') }}
</x-mail::button>
