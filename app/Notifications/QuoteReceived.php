<?php

namespace App\Notifications;

use App\Models\QuoteRequest;
use App\Models\QuoteStage;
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

class QuoteReceived extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public QuoteRequest $quote,
        public bool $forOwner,
        private ?string $summary = null,
        private ?int $replyIndex = null,
    ) {
        // Write the database queue rows in the same transaction as the quote.
        $this->beforeCommit();
    }

    private static function ownerEmail(): ?string
    {
        $owner = config('app.owner.email');
        if (blank($owner) && app()->environment('local', 'testing')) {
            $owner = config('mail.from.address');
        }

        if (blank($owner)) {
            Log::warning('Set OWNER_EMAIL to receive quote requests.');
        }

        return $owner;
    }

    public static function ownerUpdate(QuoteRequest $quote, string $summary, ?int $replyIndex): void
    {
        if ($email = self::ownerEmail()) {
            Notifications::route('mail', $email)->notify(new self($quote, true, $summary, $replyIndex));
        }
    }

    public static function sendFor(QuoteRequest $quote): void
    {
        $routes = array_filter([
            'mail' => self::ownerEmail(),
            AmazonSms::class => AmazonSms::ownerMobile(),
        ], 'filled');

        if ($routes) {
            Notifications::routes($routes)->notify(new self($quote, forOwner: true));
        }

        Notifications::route('mail', $quote->details['email'])->notify(new self($quote, forOwner: false));
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $this->quote->stage !== QuoteStage::Spam;
    }

    /** @return list<string> */
    public function via(AnonymousNotifiable $notifiable): array
    {
        return $this->forOwner ? array_keys($notifiable->routes) : ['mail'];
    }

    public function toSms(): string
    {
        return __('We Build It :reference. New quote request to review.', [
            'reference' => $this->quote->customerReference(),
        ]);
    }

    public function toMail(AnonymousNotifiable $notifiable): MailMessage
    {
        $heading = match (true) {
            ! $this->forOwner => __('Your quote request has been received.'),
            $this->summary !== null => __('Quote update'),
            default => __('New quote request'),
        };
        $expires = now('Australia/Melbourne')->addWeek();
        $links = [];
        if ($this->forOwner) {
            foreach ($this->quote->job['photos'] as $path) {
                $links[] = URL::temporarySignedRoute('job-photos.show', $expires, ['path' => $path]);
            }
        }

        $message = (new MailMessage)
            ->from(config('mail.from.address'), 'We Build It')
            ->subject($heading.' | '.$this->quote->customerReference())
            ->markdown('mail.quote-received', [
                'heading' => $heading,
                'summary' => $this->summary,
                'reply' => $this->quote->conversation[$this->replyIndex] ?? null,
                'quote' => $this->quote,
                'forOwner' => $this->forOwner,
                'photoLinks' => $links,
                'expires' => $expires,
            ]);

        $ownerEmail = config('app.owner.email');
        if (! $this->forOwner && filled($ownerEmail)) {
            $message->replyTo($ownerEmail);
        }

        return $message;
    }
}
