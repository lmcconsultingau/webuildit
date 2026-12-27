<?php

namespace App\Concerns;

trait HasDeclineReasons
{
    public string $reason = '';

    private const REASONS = [
        'area' => 'Outside our service area',
        'scope' => 'Outside our scope of work',
        'trade' => 'Specialist tradesperson required',
        'time' => 'Unable to accommodate the requested timeframe',
        'details' => 'Insufficient information',
        'other' => 'Other',
    ];

    public function updatedReason(): void
    {
        if ($this->action !== 'decline') {
            return;
        }

        $this->resetValidation(['reason', 'message']);
        $this->message = match ($this->reason) {
            'area' => __('Thanks for getting in touch. Unfortunately, your address is outside the area we can cover.'),
            'scope' => __('Thanks for your request. Unfortunately, this job falls outside the services we offer.'),
            'trade' => __('Thanks for your request. This job needs a specialist tradesperson, so we can’t take it on.'),
            'time' => __('We’re sorry we can’t fit your visit into the requested timeframe.'),
            'details' => __('We don’t have enough information to confirm this job. Please get in touch if you’d like us to review it again.'),
            default => '',
        };
    }
}
