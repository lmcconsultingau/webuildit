<?php

namespace App\Models;

use App\Actions\BookingBill;
use App\Actions\BookingSchedule;
use App\Actions\BookingWork;
use App\Actions\EnquiryLifecycle;
use Carbon\CarbonImmutable;
use Database\Factories\BookingRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * @phpstan-type RefundParts array{intent: string, returned: array<string, int>, pending: array<string, int>}
 *
 * @property RefundParts|null $refund_parts
 */
#[Fillable([
    'reference', 'user_id', 'details', 'job', 'starts_at', 'minutes', 'labour', 'travel_fee',
    'status', 'payment_method', 'checkout_id', 'payment_due_at', 'stage', 'approved_at',
    'change_requested_at', 'cancelled_by', 'cancellation_reason', 'refund_amount', 'refund_status', 'final_paid_at',
])]
#[Hidden(['cancelled_by', 'cancellation_reason', 'activity', 'refund_reference', 'refund_parts'])]
class BookingRequest extends Model
{
    /** @use HasFactory<BookingRequestFactory> */
    use HasFactory;

    public const DEPOSIT = 20;

    public const REFUND_REVIEW_HOURS = 24;

    public const MAX_CUSTOMER_OFFERS = 2;

    public const ATTENTION = [
        'approvals' => 'Bookings awaiting approval',
        'changes' => 'Cancellation and rescheduling requests',
        'payments' => 'Payments requiring attention',
    ];

    /** @param Builder<self> $query */
    #[Scope]
    protected function needsAttention(Builder $query, string $category = ''): void
    {
        match ($category) {
            'approvals' => $query->where('stage', BookingStage::AwaitingReview),
            'changes' => $query->whereIn('stage', [BookingStage::CancellationRequested, BookingStage::RescheduleRequested])
                ->whereNull('replacement_at'),
            'payments' => $query->where('stage', BookingStage::AwaitingFinalPayment)
                ->orWhere('deposit_check_pending', true)
                ->orWhereIn('refund_status', ['pending', 'review', 'failed'])
                ->orWhere(fn (Builder $refund) => $refund->where('refund_status', 'processing')
                    ->whereRaw('coalesce(refund_processing_at, refund_requested_at) <= ?', [now()->subHours(self::REFUND_REVIEW_HOURS)]))
                ->orWhere(fn (Builder $pending) => $pending->where('status', 'pending')
                    ->where('payment_due_at', '<=', now()->addMinutes(15))),
            default => $query->needsAttention('approvals')->orWhere->needsAttention('changes')->orWhere->needsAttention('payments'),
        };
    }

    protected static function booted(): void
    {
        static::saving(function (self $booking): void {
            if (! $booking->isDirty('stage') && (! $booking->exists || $booking->isDirty('status'))) {
                $booking->stage = match ($booking->status) {
                    'paid' => BookingStage::Confirmed,
                    'pending' => BookingStage::AwaitingDeposit,
                    'expired', 'failed' => BookingStage::Expired,
                    default => BookingStage::AwaitingReview,
                };
            }

            if ($booking->stage === BookingStage::Confirmed && $booking->isDirty(['stage', 'starts_at'])) {
                $booking->remind_at = self::visitReminderAt($booking->starts_at);
            }

            if ($booking->stage === BookingStage::Completed && ! $booking->final_paid_at) {
                throw new LogicException('Record the final payment before completing the booking.');
            }
            if ($booking->exists && $booking->isDirty('stage') && $booking->stage === BookingStage::Completed
                && $booking->getOriginal('stage') !== BookingStage::AwaitingFinalPayment) {
                throw new LogicException('Finish the work before completing the booking.');
            }
        });
    }

    public static function visitReminderAt(?CarbonImmutable $start): ?CarbonImmutable
    {
        $reminder = $start?->utc()->subHours(24);

        return $reminder?->isFuture() ? $reminder : null;
    }

    public static function durationFor(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $label = $hours === 1 ? __('1 hour') : __(':hours hours', ['hours' => $hours]);

        return $minutes % 60 === 0 ? $label : $label.' '.__('30 minutes');
    }

    public function visitTimeLabel(bool $proposed = false): ?string
    {
        $start = ($proposed ? $this->replacement_at : $this->starts_at)?->timezone(BookingSchedule::ZONE);
        if (! $start || ! $this->minutes) {
            return $start?->format('g:i a');
        }

        $finish = $proposed ? $start->addMinutes($this->minutes) : BookingWork::reservedUntil($this);
        if ($finish->startOfMinute()->lte($start)) {
            return __('Finished at :time', ['time' => $finish->format('g:i a')]);
        }

        $range = $start->format('g:i a').' '.__('to').' '.$finish->format('g:i a');

        return ! $proposed && in_array($this->stage, [BookingStage::WorkInProgress, BookingStage::OnHold], true)
            ? __(':range (estimated finish)', ['range' => $range])
            : $range;
    }

    public function visitDurationLabel(bool $proposed = false): ?string
    {
        if (! $this->minutes) {
            return null;
        }

        $duration = self::durationFor($this->minutes);
        if ($proposed || ! $this->extra_minutes) {
            return $duration;
        }

        return __(':duration booked', ['duration' => $duration]).' · '.trans_choice('1 extra minute approved|:count extra minutes approved', $this->extra_minutes);
    }

    public static function labourFor(int $minutes): int
    {
        return 60 + 25 * intdiv($minutes - 60, 30);
    }

    public static function travelFeeFor(?int $metres): ?int
    {
        return match (true) {
            $metres === null, $metres > 20000 => null,
            $metres <= 10000 => 0,
            default => 15,
        };
    }

    public function customerReference(): string
    {
        return sprintf('WBI-%05d', $this->id);
    }

    public function paymentLabel(): string
    {
        return match (true) {
            $this->deposit_check_pending => __('Checking expired deposit'),
            $this->refund_status === 'review' => __('Refund under review'),
            $this->refund_status === 'failed' => __('Refund failed'),
            $this->refund_status === 'pending' => __('Refund pending'),
            $this->refund_status === 'processing' => __('Refund processing'),
            $this->refund_status === 'refunded' => __('$:amount refunded', ['amount' => $this->refund_amount]),
            $this->final_paid_at !== null => __('Paid in full'),
            $this->stage === BookingStage::AwaitingFinalPayment => __('Outstanding balance'),
            $this->stage === BookingStage::NoShow => __('No balance due'),
            $this->status === 'paid' => __('Deposit paid'),
            $this->stage === BookingStage::PaymentProcessing => __('Deposit processing'),
            $this->status === 'pending' => __('Deposit pending'),
            $this->status === 'failed' => __('Payment failed'),
            $this->status === 'expired' => __('Deposit expired'),
            default => __('No payment due'),
        };
    }

    public function accessUrl(?CarbonImmutable $expires = null): string
    {
        return URL::temporarySignedRoute('bookings.access', $expires ?? now()->addDay(), [
            'reference' => $this->reference, 'revision' => $this->job['linkRevision'] ?? null,
        ]);
    }

    public function recordActivity(string $event, string $actor, ?string $message = null, ?string $date = null, ?BookingStage $cancellationFrom = null): void
    {
        $this->activity = [...($this->activity ?? []), [
            'event' => $event, 'actor' => $actor, 'message' => $message,
            'date' => $date ?? now()->toIso8601String(),
            ...($cancellationFrom ? ['cancellationFrom' => $cancellationFrom->value] : []),
        ]];
    }

    public function clearResponse(): void
    {
        $this->response_type = $this->response_due_at = $this->remind_at = $this->replacement_at = $this->customer_message = null;
    }

    public function isAssisted(): bool
    {
        return $this->job['assisted'] ?? (($this->activity[0]['event'] ?? null) === 'Booking created for customer');
    }

    public function managementVersion(): string
    {
        return hash('sha256', serialize($this->getRawOriginal()));
    }

    public function canBookAgain(): bool
    {
        return ! $this->deposit_check_pending && in_array($this->stage, [BookingStage::Completed, BookingStage::Expired], true);
    }

    public function canConfirm(): bool
    {
        return $this->stage === BookingStage::AwaitingCustomerResponse && $this->approved_at
            && ($this->response_type === null || ($this->response_type === 'offer' && $this->response_due_at?->isFuture()))
            && $this->status === 'requested' && $this->starts_at?->isFuture() && $this->minutes > 0
            && $this->labour !== null && $this->travel_fee !== null;
    }

    public function offerVersion(): string
    {
        return hash('sha256', json_encode([
            $this->approved_at, $this->starts_at, $this->minutes, $this->labour, $this->travel_fee, $this->job, $this->response_due_at,
        ], JSON_THROW_ON_ERROR));
    }

    public function canEditAddress(): bool
    {
        return $this->stage === BookingStage::AwaitingReview && $this->status !== 'paid';
    }

    public function canRequest(string $change): bool
    {
        if ($this->status !== 'paid' || ! $this->starts_at) {
            return false;
        }

        return match ($change) {
            'cancel' => in_array($this->stage, [BookingStage::Confirmed, BookingStage::OnTheWay], true) && $this->starts_at->isFuture(),
            'reschedule' => $this->stage === BookingStage::Confirmed && ! $this->released_start_at && $this->starts_at->gt(now()->addHours(24)),
            default => false,
        };
    }

    public function customerRescheduling(): bool
    {
        return $this->stage === BookingStage::RescheduleRequested && $this->released_start_at && ! $this->starts_at;
    }

    public function requestChange(string $change, string $actor = 'customer', ?string $note = null): void
    {
        if (! $this->canRequest($change)) {
            throw ValidationException::withMessages(['submission' => __('This request is no longer available. Check your booking or contact us for help.')]);
        }

        $cancellationFrom = $change === 'cancel' ? $this->stage : null;
        $this->stage = $change === 'cancel' ? BookingStage::CancellationRequested : BookingStage::RescheduleRequested;
        if ($change === 'reschedule') {
            $this->released_start_at = $this->starts_at;
            $this->starts_at = null;
            $this->clearResponse();
        }
        $this->change_requested_at = now();
        $this->recordActivity($this->stage->label(), $actor, $note, cancellationFrom: $cancellationFrom);
        $this->saveOrFail();
    }

    /** @return 0|10|20 */
    public function suggestedRefund(string $by, ?CarbonImmutable $requestedAt = null): int
    {
        $requestedAt ??= $this->change_requested_at;

        return match (true) {
            $by === 'business', $this->customerRescheduling(), $this->starts_at->gt($requestedAt->addHours(24)) => self::DEPOSIT,
            $this->starts_at->gte($requestedAt->addHours(4)) => 10,
            default => 0,
        };
    }

    public function confirmCancellation(string $by, string $reason, ?int $amount = null, bool $notifyEnquiry = true): void
    {
        $requested = $this->change_requested_at && ($this->stage === BookingStage::CancellationRequested || $this->customerRescheduling());
        if (! in_array($by, ['business', 'customer'], true) || in_array($this->stage, BookingStage::HISTORY, true)
            || in_array($this->stage, [BookingStage::WorkInProgress, BookingStage::OnHold, BookingStage::AwaitingFinalPayment], true)
            || $this->status === 'pending' || ($by === 'customer' && ! $requested)) {
            throw new LogicException('Check the booking and cancellation request before cancelling.');
        }

        $minimum = $this->customerRescheduling() ? self::DEPOSIT : 0;
        if ($amount !== null && ($amount < $minimum || $amount > self::DEPOSIT || $by !== 'customer')) {
            throw new LogicException('Invalid deposit refund.');
        }
        $this->clearResponse();
        $this->refund_amount = $this->status === 'paid' ? ($amount ?? $this->suggestedRefund($by)) : null;
        $this->refund_status = $this->refund_amount ? 'pending' : null;
        $this->cancelled_by = $by;
        $this->cancellation_reason = $reason;
        DB::transaction(function () use ($notifyEnquiry): void {
            $this->stage = BookingStage::Cancelled;
            $this->saveOrFail();
            EnquiryLifecycle::finishChange($this, __('We’ve cancelled your visit. Check your booking for details.'), notify: $notifyEnquiry);
        });
    }

    public function stageBeforeCancellation(): BookingStage
    {
        $request = Arr::last($this->activity ?? [], fn (array $entry): bool => isset($entry['cancellationFrom']));

        return ($request['cancellationFrom'] ?? null) === BookingStage::OnTheWay->value
            ? BookingStage::OnTheWay : BookingStage::Confirmed;
    }

    public function declineChange(): void
    {
        DB::transaction(function (): void {
            if ($this->stage !== BookingStage::CancellationRequested
                || ! self::whereKey($this->id)->where('stage', $this->stage)->where('change_requested_at', $this->change_requested_at)
                    ->where('status', 'paid')->update(['stage' => $this->stageBeforeCancellation(), 'change_requested_at' => null])) {
                throw new LogicException('Check the pending change before declining.');
            }
            EnquiryLifecycle::finishChange($this, __('We couldn’t make the requested change. Your original visit is still booked.'));
        });
        $this->refresh();
    }

    public function awaitingManualDeposit(): bool
    {
        return $this->stage === BookingStage::AwaitingDeposit && $this->status === 'pending'
            && in_array($this->payment_method, ['cash', 'payid'], true) && $this->checkout_id === null;
    }

    public function replacementTerms(): string
    {
        $choice = $this->customer_offers < self::MAX_CUSTOMER_OFFERS
            ? __('If this time doesn’t suit, you can ask for one more offer or choose a full refund.')
            : __('This is our second offer. If you decline, we’ll refund your full $20 deposit.');

        return $choice.' '.__('If we don’t hear from you by the deadline, we’ll cancel the visit and refund your $20. You can then book again.');
    }

    public function customerUpdate(): string
    {
        if ($this->deposit_check_pending) {
            return __('Your payment window has closed and we’ve released your time. We’re checking your payment. Please don’t pay again.');
        }
        if ($this->awaitingManualDeposit() && $this->payment_due_at?->isFuture()) {
            return __('We’re holding your visit until :time while we confirm your $:amount deposit. No online payment is needed.', [
                'time' => $this->payment_due_at->timezone('Australia/Melbourne')->format('g:i a \o\n j F'),
                'amount' => self::DEPOSIT,
            ]);
        }
        if ($this->response_type === 'information') {
            return __('We need a few more details before we can offer a time.');
        }
        if ($this->response_type === 'offer' && $this->response_due_at?->isFuture()) {
            return __('We’ve reserved this visit until :time. Once you accept, you have 30 minutes to pay your deposit.', [
                'time' => $this->response_due_at->timezone('Australia/Melbourne')->format('g:i a \o\n j F'),
            ]);
        }
        if ($this->stage === BookingStage::RescheduleRequested && ! $this->replacement_at && $this->customer_message) {
            return $this->customer_message;
        }
        if ($this->customerRescheduling()) {
            if ($this->response_due_at?->isPast()) {
                return __('The offer has expired. We’ll cancel your booking and refund your full $20 deposit.');
            }

            return $this->replacement_at
                ? __('We’ve released your original appointment. Please review the new time.')
                : __('We’ve released your original appointment. We’ll contact you to arrange a new time. Your $20 deposit will carry over.');
        }
        if ($this->response_type === 'business' || $this->response_type === 'follow_up') {
            return $this->replacement_at ? __('We need to move your visit. Please review the new time.') : __('We’ll contact you to arrange a replacement visit.');
        }
        if ($this->stage === BookingStage::Expired && $this->status === 'requested') {
            return __('Your request has expired. No visit has been booked.');
        }

        return match ($this->stage) {
            BookingStage::AwaitingReview => __('We’ll check your request and get in touch. No deposit is due yet.'),
            BookingStage::AwaitingCustomerResponse => $this->canConfirm()
                ? __('Check your visit details. Confirm to hold this time for 30 minutes while you pay the $:amount deposit.', ['amount' => self::DEPOSIT])
                : __('Please contact us so we can confirm the details of your visit.'),
            BookingStage::AwaitingDeposit => $this->payment_due_at?->isFuture()
                ? __('Pay your $:amount deposit by :time to confirm your visit.', ['amount' => self::DEPOSIT, 'time' => $this->payment_due_at->setTimezone('Australia/Melbourne')->format('g:i a \o\n j F')])
                : __('We’re checking your payment. Please don’t pay again.'),
            BookingStage::PaymentProcessing => __('We’re waiting for your payment to clear. Please don’t pay again.'),
            BookingStage::Confirmed => $this->starts_at?->isFuture() ? __('We’ll see you at the time shown above.') : __('Please contact us if you need an update on this visit.'),
            BookingStage::OnTheWay => __('We’re on our way to you.'),
            BookingStage::WorkInProgress => __('We’ve started work on your job.'),
            BookingStage::OnHold => __('We’ve paused work. We’ll be in touch to arrange the next step.'),
            BookingStage::AwaitingFinalPayment => match (BookingBill::for($this)?->balanceCents) {
                null => __('We’ve finished the work and are checking your final bill.'),
                0 => __('Your deposit covers the full bill.'),
                default => __('The work is finished. Please pay the remaining balance.'),
            },
            BookingStage::CancellationRequested => __('We’re reviewing your cancellation request. Your visit stays booked until we confirm.'),
            BookingStage::RescheduleRequested => __('We’ll contact you to arrange a new time.'),
            BookingStage::NoShow => __('We missed you at your appointment. We’ve kept your $:amount deposit and there’s nothing more to pay.', ['amount' => self::DEPOSIT]),
            BookingStage::Completed => __('The work is complete and your bill is paid in full.'),
            BookingStage::Cancelled => __('This visit has been cancelled.'),
            BookingStage::Declined => __('We couldn’t accept this request. No visit was booked.'),
            BookingStage::Expired => $this->status === 'failed'
                ? __('Payment was unsuccessful. Your time is no longer held.')
                : __('Your payment window has closed. If you’ve already paid, contact us before booking again.'),
        };
    }

    public function refundMessage(): ?string
    {
        if ($this->stage !== BookingStage::Cancelled || $this->refund_amount === null) {
            return null;
        }

        if ($this->refund_amount === 0) {
            return __('No deposit refund is due.');
        }

        return __(match ($this->refund_status) {
            'review' => 'We’re checking the status of your $:amount refund.',
            'processing' => 'We’re processing your $:amount refund.',
            'refunded' => 'We’ve refunded $:amount.',
            'failed' => 'Your $:amount refund failed. We’ll contact you to resolve it.',
            default => 'Your $:amount refund is pending.',
        }, ['amount' => $this->refund_amount]);
    }

    /**
     * @return array{details: 'encrypted:array', job: 'encrypted:array', starts_at: 'immutable_datetime',
     *     payment_due_at: 'immutable_datetime', deposit_check_pending: 'boolean', alerted_at: 'immutable_datetime', stage: BookingStage::class,
     *     approved_at: 'immutable_datetime', change_requested_at: 'immutable_datetime', cancellation_reason: 'encrypted',
     *     final_paid_at: 'immutable_datetime', final_checkout_expires_at: 'immutable_datetime', final_alerted_at: 'immutable_datetime',
     *     response_due_at: 'immutable_datetime', remind_at: 'immutable_datetime',
     *     replacement_at: 'immutable_datetime', released_start_at: 'immutable_datetime', rescheduled_at: 'immutable_datetime', customer_message: 'encrypted', activity: 'encrypted:array',
     *     refund_parts: 'array', refund_requested_at: 'immutable_datetime', refund_processing_at: 'immutable_datetime', refund_alerted_at: 'immutable_datetime',
     *     work_running_since: 'immutable_datetime', work_finished_at: 'immutable_datetime'}
     */
    protected function casts(): array
    {
        return [
            'details' => 'encrypted:array',
            'job' => 'encrypted:array',
            'starts_at' => 'immutable_datetime',
            'payment_due_at' => 'immutable_datetime',
            'deposit_check_pending' => 'boolean',
            'alerted_at' => 'immutable_datetime',
            'stage' => BookingStage::class,
            'approved_at' => 'immutable_datetime',
            'change_requested_at' => 'immutable_datetime',
            'cancellation_reason' => 'encrypted',
            'final_paid_at' => 'immutable_datetime',
            'final_checkout_expires_at' => 'immutable_datetime',
            'final_alerted_at' => 'immutable_datetime',
            'response_due_at' => 'immutable_datetime',
            'remind_at' => 'immutable_datetime',
            'replacement_at' => 'immutable_datetime',
            'released_start_at' => 'immutable_datetime',
            'rescheduled_at' => 'immutable_datetime',
            'customer_message' => 'encrypted',
            'activity' => 'encrypted:array',
            'refund_parts' => 'array',
            'refund_requested_at' => 'immutable_datetime',
            'refund_processing_at' => 'immutable_datetime',
            'refund_alerted_at' => 'immutable_datetime',
            'work_running_since' => 'immutable_datetime',
            'work_finished_at' => 'immutable_datetime',
        ];
    }
}
