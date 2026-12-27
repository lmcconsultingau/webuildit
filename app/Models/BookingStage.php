<?php

namespace App\Models;

enum BookingStage: string
{
    case AwaitingReview = 'awaiting_review';
    case AwaitingCustomerResponse = 'awaiting_customer_response';
    case AwaitingDeposit = 'awaiting_deposit';
    case PaymentProcessing = 'payment_processing';
    case Confirmed = 'confirmed';
    case OnTheWay = 'on_the_way';
    case WorkInProgress = 'work_in_progress';
    case OnHold = 'on_hold';
    case AwaitingFinalPayment = 'awaiting_final_payment';
    case CancellationRequested = 'cancellation_requested';
    case RescheduleRequested = 'reschedule_requested';
    case NoShow = 'no_show';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Declined = 'declined';
    case Expired = 'expired';

    public const HISTORY = [self::Completed, self::Cancelled, self::Declined, self::Expired, self::NoShow];

    public const VISITS = [
        self::Confirmed, self::OnTheWay, self::WorkInProgress, self::OnHold,
        self::AwaitingFinalPayment, self::Completed, self::CancellationRequested, self::RescheduleRequested,
    ];

    public function badgeColour(): string
    {
        return match ($this) {
            self::Confirmed, self::Completed => 'green',
            self::OnTheWay, self::WorkInProgress, self::PaymentProcessing => 'blue',
            self::Declined, self::Cancelled, self::Expired, self::NoShow => 'zinc',
            default => 'amber',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::AwaitingReview => __('Awaiting our review'),
            self::AwaitingCustomerResponse => __('Awaiting customer response'),
            self::AwaitingDeposit => __('Awaiting deposit'),
            self::PaymentProcessing => __('Payment processing'),
            self::Confirmed => __('Confirmed'),
            self::OnTheWay => __('On the way'),
            self::WorkInProgress => __('Work in progress'),
            self::OnHold => __('On hold'),
            self::AwaitingFinalPayment => __('Awaiting final payment'),
            self::CancellationRequested => __('Cancellation requested'),
            self::RescheduleRequested => __('Reschedule requested'),
            self::NoShow => __('No show'),
            self::Completed => __('Completed'),
            self::Cancelled => __('Cancelled'),
            self::Declined => __('Declined'),
            self::Expired => __('Expired'),
        };
    }
}
