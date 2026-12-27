<?php

namespace App\Notifications;

use App\Models\BookingRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Notifications;

class BookingAccessLink extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public BookingRequest $booking)
    {
        $this->beforeCommit();
    }

    public static function sendFor(BookingRequest $booking): void
    {
        if (blank($booking->details['email'] ?? null)) {
            return;
        }

        Notifications::route('mail', $booking->details['email'])->notify(new self($booking));
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(AnonymousNotifiable $notifiable, string $channel): bool
    {
        return $notifiable->routeNotificationFor($channel) === $this->booking->details['email'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Manage your booking').' | '.$this->booking->customerReference())
            ->line(__('Use this private link to check your booking and manage it without logging in.'))
            ->action(__('Manage booking'), $this->booking->accessUrl())
            ->line(__('The link expires in 24 hours. Open it again after it expires to request a new one. Your payment deadlines stay the same.'))
            ->line(__('Anyone with this link can access your booking. Please keep it private.'));
    }
}
