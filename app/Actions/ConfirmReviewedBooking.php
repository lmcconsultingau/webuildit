<?php

namespace App\Actions;

use App\Models\BookingRequest;
use Illuminate\Validation\ValidationException;

class ConfirmReviewedBooking
{
    public function __construct(private BookingHolds $holds, private BookingDeposit $deposits) {}

    public function __invoke(BookingRequest $booking, string $version): void
    {
        if (! $booking->canConfirm() || $booking->offerVersion() !== $version) {
            throw ValidationException::withMessages(['confirmation' => __('This booking has changed. Please review the latest details before confirming.')]);
        }

        $start = $booking->starts_at->setTimezone('Australia/Melbourne');
        $job = $booking->job;
        $reserved = $booking->response_type === 'offer';
        if (! $reserved && ! $this->holds->reserve($booking->reference, $start, $booking->minutes, $job['address'], $job['simulated_travel'] ?? false)) {
            throw ValidationException::withMessages(['confirmation' => __('That time is no longer available. Please contact us to arrange another time.')]);
        }

        try {
            $this->deposits->prepare($booking);
            if (! $this->holds->submit($booking, $version)) {
                throw ValidationException::withMessages(['confirmation' => __('We couldn’t hold this time. Please check your booking and try again.')]);
            }
        } finally {
            if (! $reserved) {
                $this->holds->release($booking->reference);
            }
        }
    }
}
