<?php

namespace App\Notifications;

use App\Actions\BookingBill;
use App\Models\BookingRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Notifications;

class BookingReceipt extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public bool $deleteWhenMissingModels = true;

    private function __construct(public BookingRequest $booking)
    {
        $this->afterCommit();
    }

    public static function sendFor(BookingRequest $booking): bool
    {
        $email = $booking->details['email'] ?? null;
        if (blank($email) || ! BookingBill::receiptFor($booking)) {
            return false;
        }

        Notifications::route('mail', $email)->notify(new self($booking));

        return true;
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(AnonymousNotifiable $notifiable, string $channel): bool
    {
        return $notifiable->routeNotificationFor($channel) === ($this->booking->details['email'] ?? null)
            && BookingBill::receiptFor($this->booking) !== null;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->from(config('mail.from.address'), 'We Build It')
            ->subject(__('Your We Build It receipt').' | '.$this->booking->customerReference())
            ->markdown('mail.booking-receipt', [
                'booking' => $this->booking,
                'bill' => BookingBill::receiptFor($this->booking),
            ]);
    }
}
