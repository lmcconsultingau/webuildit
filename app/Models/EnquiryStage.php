<?php

namespace App\Models;

enum EnquiryStage: string
{
    case Verification = 'verification';
    case AwaitingUs = 'awaiting_us';
    case AwaitingCustomer = 'awaiting_customer';
    case Resolved = 'resolved';
    case Spam = 'spam';

    public function label(): string
    {
        return match ($this) {
            self::Verification => __('Verify your email'),
            self::AwaitingUs => __('Awaiting our reply'),
            self::AwaitingCustomer => __('Awaiting your reply'),
            self::Resolved => __('Resolved'),
            self::Spam => __('Closed'),
        };
    }
}
