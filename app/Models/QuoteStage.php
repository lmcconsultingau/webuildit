<?php

namespace App\Models;

enum QuoteStage: string
{
    case Verification = 'verification';
    case Review = 'awaiting_review';
    case Response = 'awaiting_customer_response';
    case Provided = 'provided';
    case Accepted = 'accepted';
    case VisitReview = 'visit_review';
    case AwaitingVisitApproval = 'awaiting_visit_approval';
    case AwaitingDeposit = 'awaiting_deposit';
    case Processing = 'payment_processing';
    case Booked = 'booked';
    case Declined = 'declined';
    case Unable = 'unable_to_assist';
    case Withdrawn = 'withdrawn';
    case Expired = 'expired';
    case Spam = 'spam';

    public const HISTORY = [self::Booked, self::Declined, self::Unable, self::Withdrawn, self::Expired];

    public const REPLY_STAGES = [
        self::Provided, self::Accepted, self::VisitReview, self::AwaitingVisitApproval,
        self::AwaitingDeposit, self::Processing, self::Booked,
    ];

    public function label(): string
    {
        return match ($this) {
            self::Verification => __('Verify your email'),
            self::Review => __('Awaiting our review'),
            self::Response => __('Awaiting customer response'),
            self::Provided => __('Quote provided'),
            self::Accepted => __('Accepted, awaiting booking'),
            self::VisitReview => __('Booking under review'),
            self::AwaitingVisitApproval => __('Awaiting visit approval'),
            self::AwaitingDeposit => __('Awaiting deposit'),
            self::Processing => __('Payment processing'),
            self::Booked => __('Booked'),
            self::Declined => __('Declined'),
            self::Unable => __('Unable to assist'),
            self::Withdrawn => __('Withdrawn'),
            self::Expired => __('Expired'),
            self::Spam => __('Closed'),
        };
    }

    public function guidance(): string
    {
        return match ($this) {
            self::Verification => __('Confirm your email so we can review your request.'),
            self::Review => __('We’ll review your request and get back to you within one business day.'),
            self::Response => __('Please reply to our question so we can prepare your estimate.'),
            self::Provided => __('Review your estimate and choose whether to go ahead.'),
            self::Accepted => __('Choose a time and pay the $20 deposit to confirm your visit.'),
            self::VisitReview => __('We’ll review your booking request and contact you to confirm a time.'),
            self::AwaitingVisitApproval => __('We’ve emailed the proposed visit. Review the time and price before paying your deposit.'),
            self::AwaitingDeposit => __('We’re holding your time while we wait for your deposit.'),
            self::Processing => __('Your payment is being processed. Please don’t pay again.'),
            self::Booked => __('We’ve created a booking from this quote. Check your booking for updates.'),
            self::Declined => __('You declined this quote. No visit was booked.'),
            self::Unable => __('We couldn’t take on this job. We’ve explained why in your messages.'),
            self::Withdrawn => __('You withdrew this request. No visit was booked.'),
            self::Expired => __('You can update your details and request a fresh review.'),
            self::Spam => __('This request is closed.'),
        };
    }
}
