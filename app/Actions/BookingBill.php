<?php

namespace App\Actions;

use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Notifications\BookingReceipt;
use Illuminate\Validation\ValidationException;

final readonly class BookingBill
{
    public const METHODS = [
        'cash' => 'Cash',
        'payid' => 'PayID',
        'card' => 'Card',
        'apple_pay' => 'Apple Pay',
        'google_pay' => 'Google Pay',
    ];

    public int $totalCents;

    public int $balanceCents;

    private function __construct(public int $labourCents, public int $travelCents)
    {
        $this->totalCents = $labourCents + $travelCents;
        $this->balanceCents = $this->totalCents - BookingRequest::DEPOSIT * 100;
    }

    private static function hourlyLabourCents(BookingRequest $booking): ?int
    {
        if (! $booking->work_finished_at || ! $booking->minutes || $booking->work_running_since) {
            return null;
        }

        $workedMinutes = intdiv(min($booking->worked_seconds, BookingWork::limit($booking)), 60);
        $bookedMinutesWorked = min($workedMinutes, $booking->minutes);
        $originalCharge = 6000 + self::minuteChargeCents(max(0, $bookedMinutesWorked - 60));
        if ($booking->labour !== null) {
            $firstHourPremiumCents = max(0, $booking->labour - BookingRequest::labourFor($booking->minutes)) * 100;
            $originalCharge = min($originalCharge + $firstHourPremiumCents, $booking->labour * 100);
        }

        return $originalCharge + self::minuteChargeCents($workedMinutes - $bookedMinutesWorked);
    }

    private static function minuteChargeCents(int $minutes): int
    {
        return intdiv($minutes * 5000 + 30, 60);
    }

    public static function pending(BookingRequest $booking): bool
    {
        return $booking->stage === BookingStage::AwaitingFinalPayment && $booking->status === 'paid'
            && ! $booking->final_paid_at && $booking->final_paid_cents === null && ! $booking->work_running_since
            && $booking->travel_fee !== null && $booking->refund_amount === null && ! $booking->refund_status;
    }

    public static function for(BookingRequest $booking): ?self
    {
        if ($booking->travel_fee === null || (! self::pending($booking) && $booking->stage !== BookingStage::Completed)) {
            return null;
        }

        $labour = $booking->stage === BookingStage::Completed
            ? $booking->final_labour_cents
            : self::hourlyLabourCents($booking) ?? $booking->final_labour_cents;

        return $labour === null ? null : new self($labour, $booking->travel_fee * 100);
    }

    public static function canSetEmail(BookingRequest $booking, bool $editing = false): bool
    {
        if (! $booking->isAssisted() || $booking->final_checkout_id || ! self::pending($booking) || ! self::for($booking)) {
            return false;
        }

        $hasEmail = filled($booking->details['email'] ?? null);

        return $editing ? $hasEmail && $booking->user_id === null : ! $hasEmail;
    }

    public static function receiptFor(BookingRequest $booking): ?self
    {
        if ($booking->stage !== BookingStage::Completed || $booking->status !== 'paid' || ! $booking->final_paid_at
            || $booking->refund_status || $booking->refund_amount !== null || $booking->final_paid_cents === null) {
            return null;
        }

        $bill = self::for($booking);

        return $bill?->balanceCents === $booking->final_paid_cents ? $bill : null;
    }

    public static function money(int $cents): string
    {
        return '$'.number_format($cents / 100, $cents % 100 === 0 ? 0 : 2);
    }

    public static function confirmLabour(BookingRequest $booking, string $amount, string $admin): void
    {
        if (! self::pending($booking) || self::for($booking)) {
            throw ValidationException::withMessages(['management' => __('Refresh to check the current bill.')]);
        }

        [$dollars, $fraction] = array_pad(explode('.', $amount), 2, '');
        $cents = (int) $dollars * 100 + (int) str_pad($fraction, 2, '0');
        if ($cents < 0 || $cents + $booking->travel_fee * 100 < BookingRequest::DEPOSIT * 100) {
            throw ValidationException::withMessages(['finalLabour' => __('The total must cover the deposit.')]);
        }
        if ($booking->labour !== null && $cents > $booking->labour * 100) {
            throw ValidationException::withMessages(['finalLabour' => __('The agreed labour price is $:amount. Enter that amount or less.', ['amount' => $booking->labour])]);
        }

        $booking->final_labour_cents = $cents;
        $booking->recordActivity('Final labour confirmed', $admin, self::money($cents));
    }

    public static function methodLabel(string $method): ?string
    {
        return match ($method) {
            'payto' => 'PayTo',
            'stripe' => 'Stripe',
            default => self::METHODS[$method] ?? null,
        };
    }

    public static function record(BookingRequest $booking, string $method, string $admin, ?string $checkoutId = null): void
    {
        if ($booking->final_checkout_id !== $checkoutId) {
            throw ValidationException::withMessages(['management' => __('Check the online payment before accepting another payment.')]);
        }
        $bill = self::for($booking);
        if (! self::pending($booking) || ! $bill || $bill->labourCents < 0 || $bill->balanceCents < 0) {
            throw ValidationException::withMessages(['management' => __('Check the booking and balance before recording payment.')]);
        }

        $label = $checkoutId ? self::methodLabel($method) : (self::METHODS[$method] ?? null);
        if ($bill->balanceCents === 0) {
            $label = __('Covered by deposit');
        }
        if (! $label) {
            throw ValidationException::withMessages(['finalMethod' => __('Choose how the customer paid.')]);
        }

        $booking->final_labour_cents = $bill->labourCents;
        $booking->final_paid_cents = $bill->balanceCents;
        $booking->final_payment_method = $bill->balanceCents === 0 ? null : $method;
        $booking->final_paid_at = now();
        $booking->stage = BookingStage::Completed;
        $booking->recordActivity('Final payment recorded', $admin, $label.' · '.self::money($bill->balanceCents));
        BookingReceipt::sendFor($booking);
    }
}
