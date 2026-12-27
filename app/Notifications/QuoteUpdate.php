<?php

namespace App\Notifications;

use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Notifications;

class QuoteUpdate extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public QuoteRequest $quote,
        public string $message,
        private QuoteStage $expected,
        private bool $reply = false,
    ) {
        $this->beforeCommit();
    }

    public static function link(QuoteRequest $quote): void
    {
        self::customer($quote, $quote->stage === QuoteStage::Verification
            ? __('Please confirm your email to send your quote request to us. We’ll delete unconfirmed requests and photos after 24 hours.')
            : __('Here’s your new private link to manage your quote.'));
    }

    public static function customer(QuoteRequest $quote, string $message, bool $reply = false): void
    {
        Notifications::route('mail', $quote->details['email'])->notify(new self($quote, $message, expected: $quote->currentStage(), reply: $reply));
    }

    /** @return list<string> */
    public function via(AnonymousNotifiable $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        $stage = $this->quote->currentStage();

        return $this->quote->stage !== QuoteStage::Spam
            && ($this->reply ? in_array($stage, QuoteStage::REPLY_STAGES, true) : $stage === $this->expected)
            && ($this->expected !== QuoteStage::Verification || $this->quote->expires_at?->isFuture());
    }

    public function toMail(AnonymousNotifiable $notifiable): MailMessage
    {
        $verify = $this->quote->stage === QuoteStage::Verification;
        $mail = (new MailMessage)
            ->subject(($verify ? __('Confirm your email') : __('Quote update')).' | '.$this->quote->customerReference())
            ->line($this->message);

        if (filled(config('app.owner.email'))) {
            $mail->replyTo(config('app.owner.email'));
        }

        return $mail->action($verify ? __('Review and confirm request') : __('View quote'), $this->quote->accessUrl())
            ->line(__('Keep this link private. It expires on :date (Melbourne time).', [
                'date' => ($verify ? $this->quote->expires_at : now()->addHours(24))->setTimezone('Australia/Melbourne')->format('j F Y, g:i a'),
            ]));
    }
}
