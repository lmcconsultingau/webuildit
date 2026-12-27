<?php

namespace App\Notifications;

use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Notifications\Channels\AmazonSms;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as Notifications;
use Illuminate\Support\Facades\URL;

class BookingUpdate extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @param 'requested'|'paid'|'pending' $status */
    private function __construct(public BookingRequest $booking, private string $status, public bool $forOwner)
    {
        // Write the database queue rows in the same transaction as the booking change.
        $this->beforeCommit();
    }

    public static function sendFor(BookingRequest $booking): void
    {
        $status = $booking->status;
        if (! in_array($status, ['requested', 'paid', 'pending'], true)) {
            return;
        }

        if ($status !== 'pending' && filled($booking->details['email'])) {
            Notifications::route('mail', $booking->details['email'])->notify(new self($booking, $status, forOwner: false));
        }

        $email = config('app.owner.email');
        if (blank($email) && app()->environment('local', 'testing')) {
            $email = config('mail.from.address');
        }

        $routes = array_filter([
            'mail' => $email,
            AmazonSms::class => AmazonSms::ownerMobile(),
        ], 'filled');

        if (app()->isProduction() && blank($email)) {
            Log::warning('Set OWNER_EMAIL to receive booking emails.');
        }

        if ($routes) {
            Notifications::routes($routes)->notify(new self($booking, $status, forOwner: true));
        }
    }

    /** @return list<string> */
    public function via(AnonymousNotifiable $notifiable): array
    {
        return array_keys($notifiable->routes);
    }

    public function shouldSend(AnonymousNotifiable $notifiable, string $channel): bool
    {
        return $this->booking->status === $this->status
            && ($this->status !== 'paid' || $this->booking->stage === BookingStage::Confirmed)
            && ($this->forOwner || $notifiable->routeNotificationFor($channel) === $this->booking->details['email']);
    }

    public function toSms(): string
    {
        $message = match ($this->status) {
            'paid' => __('Booking confirmed for :visit. Deposit received.', [
                'visit' => $this->booking->starts_at->setTimezone('Australia/Melbourne')->format('D j M, g:i a'),
            ]),
            'requested' => __('New booking request. Check your email to review the job.'),
            'pending' => $this->booking->payment_method === 'cash'
                ? __('Check whether you’ve received the $:amount cash deposit.', ['amount' => BookingRequest::DEPOSIT])
                : __('The $:amount deposit is still pending. Check :method for payment.', [
                    'amount' => BookingRequest::DEPOSIT,
                    'method' => $this->booking->payment_method === 'payid' ? __('your bank account') : 'Stripe',
                ]),
        };

        return 'We Build It '.$this->booking->customerReference().'. '.$message;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $heading = match ($this->status) {
            'paid' => $this->forOwner ? __('New confirmed booking') : __('Your booking is confirmed'),
            'requested' => $this->forOwner ? __('Booking request to review') : __('We’ve received your request'),
            'pending' => __('Check the outstanding deposit'),
        };

        $photoLinks = [];
        $photoLinksExpireAt = now('Australia/Melbourne')->addWeek();
        if ($this->forOwner && $this->status !== 'pending') {
            if ($this->status === 'paid' && $this->booking->starts_at) {
                $visitDayEnd = $this->booking->starts_at->setTimezone('Australia/Melbourne')->endOfDay();
                $photoLinksExpireAt = $photoLinksExpireAt->max($visitDayEnd);
            }

            foreach ($this->booking->job['photos'] ?? [] as $path) {
                $photoLinks[] = URL::temporarySignedRoute('job-photos.show', $photoLinksExpireAt, ['path' => $path]);
            }
        }

        $message = (new MailMessage)
            ->from(config('mail.from.address'), 'We Build It')
            ->subject($heading.' | '.$this->booking->customerReference())
            ->markdown('mail.booking-update', [
                'booking' => $this->booking,
                'heading' => $heading,
                'forOwner' => $this->forOwner,
                'photoLinks' => $photoLinks,
                'photoLinksExpireAt' => $photoLinksExpireAt,
            ]);

        $ownerEmail = config('app.owner.email');
        if (! $this->forOwner && filled($ownerEmail)) {
            $message->replyTo($ownerEmail, 'We Build It');
        }

        return $message;
    }
}
