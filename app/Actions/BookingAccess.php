<?php

namespace App\Actions;

use App\Concerns\HandlesPrivateLinks;
use App\Models\BookingRequest;

class BookingAccess
{
    use HandlesPrivateLinks;

    private const ROUTES = 'bookings';

    public static function hasLink(string $reference): bool
    {
        return session('bookings.access.'.$reference, 0) > now()->getTimestamp();
    }

    public static function requiresNewLink(BookingRequest $booking): bool
    {
        return isset($booking->job['linkRevision']) && ! self::allowed($booking);
    }

    public static function allowed(BookingRequest $booking): bool
    {
        if ($booking->user_id === null) {
            return self::hasLink($booking->reference)
                && session('bookings.revision.'.$booking->reference) === ($booking->job['linkRevision'] ?? null);
        }

        $user = auth()->user();

        return $user?->hasVerifiedEmail() && $booking->user_id === $user->id;
    }
}
