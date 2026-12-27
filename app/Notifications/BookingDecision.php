<?php

namespace App\Notifications;

use App\Actions\BookingBalance;
use App\Actions\BookingBill;
use App\Actions\BookingDeposit;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Notifications;

class BookingDecision extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public bool $deleteWhenMissingModels = true;

    private ?int $noShowActivityCount = null;

    private function __construct(
        public BookingRequest $booking,
        public string $heading,
        public string $message,
        public bool $forOwner,
        private ?string $deadline,
        private string $recipient,
        private bool $deposit = false,
        private ?int $balance = null,
        private ?string $pendingCheckoutId = null,
        private ?string $refundStatus = null,
        private ?string $refundReference = null,
    ) {
        if (! $forOwner && $booking->stage === BookingStage::NoShow) {
            $this->noShowActivityCount = count($booking->activity ?? []);
        }
        $this->beforeCommit();
    }

    public static function send(BookingRequest $booking, string $heading, string $message, bool $owner = false, ?string $pendingCheckoutId = null, bool $refundUpdate = false): void
    {
        $email = $owner ? config('app.owner.email') : ($booking->details['email'] ?? null);
        if ($owner && blank($email) && app()->environment('local', 'testing')) {
            $email = config('mail.from.address');
        }
        if (filled($email)) {
            Notifications::route('mail', $email)->notify(new self($booking, $heading, $message, $owner,
                $booking->response_due_at?->toIso8601String(), $email, pendingCheckoutId: $pendingCheckoutId,
                refundStatus: $refundUpdate ? $booking->refund_status : null, refundReference: $refundUpdate ? $booking->refund_reference : null));
        }
    }

    public static function requestDeposit(BookingRequest $booking): void
    {
        $email = $booking->details['email'];
        Notifications::route('mail', $email)->notify(new self($booking, __('Pay your booking deposit'),
            __('We’re holding your visit for :visit. Pay the $:amount deposit by :deadline Melbourne time to confirm. It goes towards your final bill.', [
                'visit' => $booking->starts_at->timezone('Australia/Melbourne')->format('l j F, g:i a'),
                'amount' => BookingRequest::DEPOSIT,
                'deadline' => $booking->payment_due_at->timezone('Australia/Melbourne')->format('g:i a \\o\\n j F'),
            ]), false, null, $email, deposit: true, pendingCheckoutId: $booking->checkout_id));
    }

    public static function requestBalance(BookingRequest $booking): void
    {
        $email = $booking->details['email'];
        $amount = BookingBalance::amount($booking);
        Notifications::route('mail', $email)->notify(new self($booking, __('Your final bill is ready'),
            __('Thanks for choosing We Build It. Your remaining balance is :amount after your deposit. You can review your bill and pay online.', [
                'amount' => BookingBill::money($amount),
            ]), false, null, $email, balance: $amount));
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        if (isset($this->refundStatus) && ($this->booking->refund_status !== $this->refundStatus
            || $this->booking->refund_reference !== $this->refundReference)) {
            return false;
        }
        if ($this->noShowActivityCount !== null && ($this->booking->stage !== BookingStage::NoShow
            || count($this->booking->activity ?? []) !== $this->noShowActivityCount)) {
            return false;
        }
        if ($this->deposit) {
            return BookingDeposit::canSendLink($this->booking) && $this->booking->checkout_id === $this->pendingCheckoutId
                && $this->recipient === $this->booking->details['email'];
        }
        if (isset($this->pendingCheckoutId) && ($this->booking->final_checkout_id !== $this->pendingCheckoutId
            || ! BookingBalance::amount($this->booking))) {
            return false;
        }
        if ($this->balance !== null && BookingBalance::amount($this->booking) !== $this->balance) {
            return false;
        }

        return $this->forOwner || ($this->recipient === ($this->booking->details['email'] ?? null)
            && (! $this->deadline || ($this->booking->response_due_at?->isFuture()
                && $this->booking->response_due_at->toIso8601String() === $this->deadline)));
    }

    public function toMail(object $notifiable): MailMessage
    {
        $booking = $this->booking;
        $mail = (new MailMessage)->subject($this->heading.' | '.$booking->customerReference())
            ->greeting($this->heading)->line($booking->customerReference())->line($this->message);

        if ($this->forOwner) {
            return $mail->action(__('View booking'), route('administration.bookings.show', $booking));
        }

        if (in_array($this->refundStatus ?? null, ['failed', 'review'], true)) {
            return $mail->action(__('Contact us'), route('contact'));
        }

        if ($this->noShowActivityCount !== null) {
            return $mail->line(__('If you think we’ve made a mistake, please get in touch and include your booking reference.'))
                ->action(__('Contact us'), route('contact'));
        }

        if ($this->deadline) {
            $mail->line(__('Please respond by :date Melbourne time.', [
                'date' => $booking->response_due_at->timezone('Australia/Melbourne')->format('j F Y, g:i a'),
            ]));
        }
        if ($booking->stage === BookingStage::Cancelled) {
            return $mail->action(__('Book another visit'), route('booking'));
        }

        $label = $this->balance !== null ? __('View and pay balance') : ($this->deposit ? __('Pay deposit') : __('Review your booking'));

        $accountUrl = route('dashboard', $this->deposit || $this->balance !== null ? ['bill' => $booking->reference] : []);

        $expires = $booking->customerRescheduling() && $booking->response_due_at?->gt(now()->addDay())
            ? $booking->response_due_at : null;

        return $mail->action($label, $booking->user_id ? $accountUrl : $booking->accessUrl($expires));
    }
}
