@props(['enquiry'])

@use('App\Models\EnquiryStage')

@php
    [$colour, $label] = match ($enquiry->stage) {
        EnquiryStage::AwaitingUs => ['amber', __('Needs attention')],
        EnquiryStage::AwaitingCustomer => ['blue', __('Waiting on customer')],
        EnquiryStage::Resolved => ['green', __('Resolved')],
        EnquiryStage::Verification => ['zinc', __('Unverified')],
        EnquiryStage::Spam => ['zinc', __('Spam')],
    };
@endphp

<flux:badge :color="$colour" size="sm" class="whitespace-normal!">{{ $label }}</flux:badge>
