@props(['quote'])

@use('App\Models\QuoteStage')

@php
    $stage = $quote->currentStage();
    $colour = match ($stage) {
        QuoteStage::Booked, QuoteStage::Accepted => 'green',
        QuoteStage::Spam, QuoteStage::Verification, QuoteStage::Expired, QuoteStage::Withdrawn, QuoteStage::Declined, QuoteStage::Unable => 'zinc',
        QuoteStage::Review => 'amber',
        default => 'blue',
    };
    $label = match ($stage) {
        QuoteStage::Spam => __('Spam'),
        QuoteStage::Verification => __('Unverified'),
        QuoteStage::Review => $quote->version() > 0 ? __('Revision requested') : $stage->label(),
        QuoteStage::Provided => match ($quote->version() === 1 ? ($quote->assistance[0]['method'] ?? null) : null) {
            'print' => __('Ready to print'),
            'verbal' => __('Given verbally'),
            default => __('Estimate sent'),
        },
        default => $stage->label(),
    };
@endphp

<flux:badge :color="$colour" size="sm" class="whitespace-normal!">{{ $label }}</flux:badge>
@if ($quote->hasUnansweredQuestion())
    <flux:badge color="amber" size="sm">{{ __('Customer question') }}</flux:badge>
@endif
