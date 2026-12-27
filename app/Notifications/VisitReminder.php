<?php

namespace App\Notifications;

use App\Models\BookingRequest;
use App\Models\BookingStage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Notifications;

class VisitReminder extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public bool $deleteWhenMissingModels = true;

    private function __construct(public BookingRequest $booking, private int $start)
    {
        $this->afterCommit();
    }

    private static function eligible(BookingRequest $booking): bool
    {
        return $booking->stage === BookingStage::Confirmed && $booking->status === 'paid'
            && $booking->starts_at?->isFuture() && $booking->starts_at->lte(now()->addHours(24))
            && filled($booking->details['email'] ?? null);
    }

    public static function sendFor(BookingRequest $booking): bool
    {
        if (! self::eligible($booking)) {
            return false;
        }

        Notifications::route('mail', $booking->details['email'])->notify(new self($booking, $booking->starts_at->getTimestamp()));

        return true;
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(AnonymousNotifiable $notifiable, string $channel): bool
    {
        return self::eligible($this->booking) && $this->booking->starts_at->getTimestamp() === $this->start
            && $notifiable->routeNotificationFor($channel) === $this->booking->details['email'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $booking = $this->booking;
        $start = $booking->starts_at->timezone('Australia/Melbourne');

        return (new MailMessage)
            ->from(config('mail.from.address'), 'We Build It')
            ->subject(__('Visit reminder').' | '.$booking->customerReference())
            ->greeting(__('A reminder about your visit'))
            ->line(__('We’ll see you on :date at :time Melbourne time.', [
                'date' => $start->format('l j F Y'), 'time' => $start->format('g:i a'),
            ]))
            ->line($booking->job['address'])
            ->line(__('Booking reference :reference', ['reference' => $booking->customerReference()]))
            ->action(__('View booking'), $booking->user_id ? route('dashboard') : $booking->accessUrl())
            ->line(__('If anything has changed, please [contact us](:url) and include your booking reference.', [
                'url' => route('contact'),
            ]));
    }
}
