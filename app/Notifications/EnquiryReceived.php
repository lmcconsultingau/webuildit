<?php

namespace App\Notifications;

use App\Actions\EnquiryAccess;
use App\Models\Enquiry;
use App\Models\EnquiryStage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Notifications;
use RuntimeException;

class EnquiryReceived extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public Enquiry $enquiry,
        public bool $forOwner,
        public string $notice,
        private bool $verification = false,
        private bool $reminder = false,
        private ?int $entry = null,
    ) {
        $this->beforeCommit();
    }

    public static function sendFor(Enquiry $enquiry): void
    {
        self::owner($enquiry, __('New enquiry'));
        self::customer($enquiry, $enquiry->pendingChange?->customerRescheduling()
            ? __('We’ve released your original appointment. We’ll contact you to arrange a new time and transfer your $20 deposit.')
            : __('We’ve received your enquiry. We’ll get back to you within one business day.'));
    }

    public static function link(Enquiry $enquiry): void
    {
        self::customer($enquiry, $enquiry->stage === EnquiryStage::Verification
            ? __('Confirm your email to send your enquiry to us. We delete unconfirmed enquiries and photos after 24 hours.')
            : __('Here’s your new private link to view your enquiry.'));
    }

    public static function customer(Enquiry $enquiry, string $notice, bool $reminder = false): void
    {
        Notifications::route('mail', $enquiry->details['email'])->notify(new self(
            $enquiry, false, $notice, $enquiry->stage === EnquiryStage::Verification, $reminder, array_key_last($enquiry->conversation ?? [])
        ));
    }

    public static function owner(Enquiry $enquiry, string $notice): void
    {
        $owner = config('app.owner.email');
        if (blank($owner) && app()->environment('local', 'testing')) {
            $owner = config('mail.from.address');
        }
        if (blank($owner)) {
            throw new RuntimeException('Set OWNER_EMAIL to receive enquiries.');
        }
        Notifications::route('mail', $owner)->notify(new self($enquiry, true, $notice, entry: array_key_last($enquiry->conversation ?? [])));
    }

    /** @return list<string> */
    public function via(AnonymousNotifiable $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return EnquiryAccess::available($this->enquiry)
            && $this->verification === ($this->enquiry->stage === EnquiryStage::Verification)
            && (! $this->reminder || ($this->enquiry->stage === EnquiryStage::AwaitingCustomer
                && $this->entry === array_key_last($this->enquiry->conversation ?? []) && $this->enquiry->deadline_at?->isFuture()));
    }

    public function toMail(AnonymousNotifiable $notifiable): MailMessage
    {
        $heading = $this->forOwner ? $this->notice : ($this->verification ? __('Confirm your email') : __('Your enquiry'));
        $mail = (new MailMessage)
            ->from(config('mail.from.address'), 'We Build It')
            ->subject($heading.' | '.$this->enquiry->customerReference());

        if ($this->forOwner) {
            return $mail->markdown('mail.enquiry-received', [
                'heading' => $heading,
                'enquiry' => $this->enquiry,
                'entry' => $this->enquiry->conversation[$this->entry] ?? null,
            ]);
        }

        $expires = $this->verification ? $this->enquiry->deadline_at : now()->addHours(24);

        return $mail->line($this->notice)
            ->line(__('Enquiry reference :reference', ['reference' => $this->enquiry->customerReference()]))
            ->action($this->verification ? __('Review and confirm') : __('View and reply'), $this->enquiry->accessUrl())
            ->line(__('Keep this link private. It expires on :date (Melbourne time).', [
                'date' => $expires->timezone('Australia/Melbourne')->format('j F Y, g:i a'),
            ]));
    }
}
