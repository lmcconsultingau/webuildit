<?php

namespace App\Actions;

use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\QuoteRequest;
use App\Notifications\BookingDecision;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BookingManagement
{
    /** @return array<string, string> */
    public static function options(BookingRequest $booking): array
    {
        if (self::isSupersededOffer($booking)) {
            return [];
        }

        if ($booking->response_due_at) {
            return $booking->replacement_at ? ['cancel' => __('Cancel visit')] : [];
        }

        return BookingWork::options($booking) + match ($booking->stage) {
            BookingStage::AwaitingDeposit => match (true) {
                BookingDeposit::canSendLink($booking) && app(BookingDeposit::class)->stripeConfigured() => ['switchDeposit' => __('Change deposit method')],
                $booking->awaitingManualDeposit() && $booking->payment_due_at?->isFuture() => $booking->payment_method === 'cash'
                    ? ['confirmCash' => __('Confirm cash received')] : ['confirmPayId' => __('Confirm PayID received')],
                default => [],
            },
            BookingStage::AwaitingReview => [
                'approve' => __('Approve and offer a time'), 'ask' => __('Request information'),
                'decline' => __('Decline request'), 'edit' => __('Edit details'),
            ],
            BookingStage::Expired => $booking->status === 'requested' ? ['reopen' => __('Reopen request')] : [],
            BookingStage::NoShow => $booking->status === 'paid' && $booking->starts_at && $booking->minutes > 0
                && ! $booking->refund_status && ! $booking->final_paid_at && ! $booking->work_finished_at
                ? ['correctNoShow' => __('Correct no show')] : [],
            BookingStage::Confirmed => ($booking->canRequest('reschedule') ? ['requestMove' => __('Record customer reschedule request')] : []) + self::reschedulingOptions($booking) + [
                'cancel' => __('Cancel visit'), 'edit' => __('Edit details'),
            ],
            BookingStage::OnTheWay => ['cancel' => __('Cancel visit')],
            BookingStage::CancellationRequested => [
                'cancel' => __('Review cancellation'), 'keep' => __('Decline cancellation'),
            ],
            BookingStage::RescheduleRequested => self::reschedulingOptions($booking) + [
                'cancel' => __('Cancel visit'),
            ],
            BookingStage::Cancelled => $booking->refund_status === 'pending' ? match ($booking->payment_method) {
                'payid' => ['refund' => __('Confirm PayID refund')],
                'cash' => ['refund' => __('Confirm cash refund')],
                default => [],
            } : [],
            default => [],
        };
    }

    /** @return array<string, string> */
    private static function reschedulingOptions(BookingRequest $booking): array
    {
        if ($booking->customerRescheduling() && $booking->customer_offers >= BookingRequest::MAX_CUSTOMER_OFFERS) {
            return [];
        }
        if (filled($booking->details['email'] ?? null)) {
            return ['move' => __('Offer another time')];
        }

        return $booking->isAssisted() && $booking->status === 'paid' && ($booking->starts_at || $booking->customerRescheduling()) && $booking->minutes
            ? ['confirmMove' => __('Reschedule visit')] : [];
    }

    private static function isSupersededOffer(BookingRequest $booking): bool
    {
        return $booking->status === 'requested'
            && in_array($booking->stage, [BookingStage::Expired, BookingStage::AwaitingReview], true)
            && isset($booking->job['quote'])
            && QuoteRequest::query()->whereBelongsTo($booking, 'booking')->doesntExist();
    }

    public static function update(int $id, string $version, Closure $change): void
    {
        DB::transaction(function () use ($id, $version, $change): void {
            $booking = BookingRequest::lockForUpdate()->findOrFail($id);
            if ($booking->managementVersion() !== $version || self::isSupersededOffer($booking)) {
                throw ValidationException::withMessages(['management' => __('The booking changed. Refresh to review the latest details.')]);
            }
            $change($booking);
            if ($booking->isDirty()) {
                $booking->saveOrFail();
            }
        });
    }

    public static function deadline(CarbonImmutable $start): CarbonImmutable
    {
        return CarbonImmutable::now()->addHours(24)->min($start->subHours(2));
    }

    /**
     * @param  positive-int  $minutes
     * @param  non-negative-int  $labour
     * @param  non-negative-int  $travel
     */
    public static function offer(BookingRequest $booking, CarbonImmutable $start, CarbonImmutable $deadline, int $minutes,
        int $labour, int $travel, string $message): void
    {
        $date = $start->timezone('Australia/Melbourne')->format('l j F Y, g:i a');
        $booking->response_due_at = $deadline->utc();
        if ($booking->stage === BookingStage::AwaitingReview) {
            $booking->approved_at = now();
            $booking->starts_at = $start->utc();
            $booking->minutes = $minutes;
            $booking->labour = $labour;
            $booking->travel_fee = $travel;
            $booking->stage = BookingStage::AwaitingCustomerResponse;
            $booking->response_type = 'offer';
            $booking->customer_message = null;
            BookingDecision::send($booking, __('Your visit is ready to review'),
                __('We’ve reserved :date for :duration. The estimated total is $:amount including travel. Accept the offer to start your 30 minute deposit window.', [
                    'date' => $date, 'duration' => BookingRequest::durationFor($minutes), 'amount' => $labour + $travel,
                ]));

            return;
        }

        $customer = $booking->customerRescheduling();
        if ($customer) {
            if ($booking->customer_offers >= BookingRequest::MAX_CUSTOMER_OFFERS || ! $deadline->isFuture()) {
                throw ValidationException::withMessages(['management' => __('Check the replacement offers and reply deadline before continuing.')]);
            }
            $booking->customer_offers++;
        }
        $booking->response_type = $customer ? 'customer' : 'business';
        $booking->stage = BookingStage::RescheduleRequested;
        $booking->replacement_at = $start->utc();
        $booking->customer_message = $message;
        BookingDecision::send($booking, __('A new time for your visit'),
            __('We can offer :date. Your deposit will carry over.', ['date' => $date]).' '.$message.' '.
            ($customer ? __('We’ve released your original appointment.').' '.$booking->replacementTerms()
                : __('You can also ask for another time or choose a full refund.')));
    }

    public static function cancel(BookingRequest $booking, string $message, ?int $refund = null, string $reason = ''): void
    {
        $booking->confirmCancellation($refund === null ? 'business' : 'customer', $reason ?: $message, $refund, notifyEnquiry: false);
        if ($booking->refund_amount > 0) {
            $booking->refund_requested_at = now();
        }
        $booking->customer_message = $message;
        BookingDecision::send($booking, __('Your visit has been cancelled'), trim($message.' '.$booking->refundMessage()));
    }

    public static function restorationMinutes(BookingRequest $booking): ?int
    {
        $now = CarbonImmutable::now();
        $start = $booking->starts_at;
        if (! $start || $start->gt($now) || $start->addMinutes($booking->minutes)->lte($now)) {
            return null;
        }

        // Protect the full visit from now without adding the delay to billable time.
        return $booking->minutes + (int) ceil($start->diffInMinutes($now));
    }

    public static function correctNoShow(BookingRequest $booking, string $admin, string $reason, string $outcome, ?CarbonImmutable $start = null): void
    {
        if (! isset(self::options($booking)['correctNoShow']) || blank($reason)) {
            throw ValidationException::withMessages(['management' => __('Check the missed visit and enter a reason for the correction.')]);
        }

        $event = match (true) {
            $outcome === 'restore' && self::restorationMinutes($booking) !== null => __('No show corrected. Original visit restored'),
            $outcome === 'move' && $start?->isFuture() => __('No show corrected. Visit rescheduled'),
            $outcome === 'cancel' => __('No show corrected. Visit cancelled and full refund requested'),
            default => throw ValidationException::withMessages(['correction' => __('Choose an available correction.')]),
        };
        $booking->recordActivity($event, $admin, trim($reason));
        $message = __('We’re sorry we incorrectly marked your visit as missed. We’ve corrected your booking.');
        $booking->stage = BookingStage::Confirmed;
        if ($outcome === 'cancel') {
            self::cancel($booking, $message.' '.__('We’ve cancelled the visit.'));
        } elseif ($outcome === 'move' && $start) {
            self::confirmReplacement($booking, $start, $message);
        } else {
            $booking->job = [...$booking->job, 'restoredAt' => now()->getTimestamp()];
            self::confirmTime($booking, $message.' '.__('Your original appointment is confirmed and your $:amount deposit still applies.', ['amount' => BookingRequest::DEPOSIT]));
        }
    }

    public static function confirmReplacement(BookingRequest $booking, CarbonImmutable $start, string $message = ''): void
    {
        $booking->starts_at = $start->utc();
        $booking->rescheduled_at = now();
        self::confirmTime($booking, ($message === '' ? '' : $message.' ').__('We’ve moved your visit to :date. Your deposit has been transferred.', [
            'date' => $start->timezone('Australia/Melbourne')->format('j F Y, g:i a'),
        ]));
    }

    public static function confirmTime(BookingRequest $booking, string $message): void
    {
        if (! $booking->starts_at) {
            throw ValidationException::withMessages(['management' => __('Choose an available replacement time first.')]);
        }
        $booking->clearResponse();
        $booking->stage = $booking->stage === BookingStage::CancellationRequested
            ? $booking->stageBeforeCancellation() : BookingStage::Confirmed;
        $booking->change_requested_at = null;
        EnquiryLifecycle::finishChange($booking, $message, notify: false);
        $heading = $booking->isDirty('starts_at') ? __('Your new appointment is confirmed') : __('Your original visit is confirmed');
        BookingDecision::send($booking, $heading, $message);
    }

    private static function ensureCanRespond(BookingRequest $booking): void
    {
        abort_unless(BookingAccess::allowed($booking), 403);
        if (! $booking->response_due_at?->isFuture()) {
            throw ValidationException::withMessages(['management' => __('The response deadline has passed. Please contact us.')]);
        }
    }

    public static function acceptReplacement(BookingRequest $booking, string $version, BookingHolds $holds): bool
    {
        self::ensureCanRespond($booking);
        if ($booking->managementVersion() !== $version) {
            throw ValidationException::withMessages(['management' => __('The booking changed. Refresh to review the latest details.')]);
        }
        abort_unless($booking->stage === BookingStage::RescheduleRequested && $booking->status === 'paid'
            && $booking->replacement_at?->isFuture() && $booking->minutes > 0, 403);

        $decide = function (array $conflicts) use ($booking, $version): void {
            self::update($booking->id, $version, function (BookingRequest $current) use ($conflicts): void {
                self::ensureCanRespond($current);
                if ($conflicts) {
                    self::replacementUnavailable($current, implode(' ', $conflicts));

                    return;
                }
                self::confirmReplacement($current, $current->replacement_at);
                $event = __('Replacement time accepted');
                $current->recordActivity($event, 'customer');
                BookingDecision::send($current, $event, __('Open the booking to review the details.'), owner: true);
            });
        };
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $accepted = $holds->checkSchedule($booking, $booking->replacement_at, $booking->minutes, $booking->job['address'], $decide);
            if ($accepted !== null) {
                return $accepted;
            }
        }

        throw ValidationException::withMessages([
            'management' => __('The schedule changed while we were checking. Please try accepting the new time again.'),
        ]);
    }

    private static function replacementUnavailable(BookingRequest $booking, string $reason): void
    {
        $business = $booking->response_type === 'business';
        $time = $booking->replacement_at->timezone(BookingSchedule::ZONE)->format('j M Y, g:i a');
        $booking->clearResponse();
        $booking->response_type = $business ? 'follow_up' : null;
        if (! $business) {
            // A time we could not honour does not count as a customer decline.
            $booking->customer_offers = max(0, $booking->customer_offers - 1);
        }
        $booking->customer_message = __('We’re sorry, the proposed time is no longer available. We’ve kept your $20 deposit on your booking. We’ll contact you to arrange another time.');

        $event = __('Replacement time unavailable');
        $detail = __('The customer tried to accept :time. :reason', ['time' => $time, 'reason' => $reason]);
        $booking->recordActivity($event, 'system', $detail);
        BookingDecision::send($booking, __('An update about your visit'), $booking->customer_message);
        BookingDecision::send($booking, $event, $detail.' '.__('Contact the customer to arrange another time.'), owner: true);
    }

    /** @param list<string> $links
     * @param  list<string>  $photos
     */
    public static function respond(int $id, string $version, string $decision, string $message = '', array $links = [], array $photos = []): void
    {
        self::update($id, $version, function (BookingRequest $booking) use ($decision, $message, $links, $photos): void {
            $waiting = $booking->stage === BookingStage::RescheduleRequested && ! $booking->replacement_at
                && ! $booking->response_due_at && $booking->status === 'paid';
            if ($waiting && $decision === 'cancel') {
                abort_unless(BookingAccess::allowed($booking), 403);
            } else {
                self::ensureCanRespond($booking);
            }
            $business = $booking->response_type === 'business';
            if ($decision === 'reply' && $booking->response_type === 'information') {
                $job = $booking->job;
                $job['productLinks'] = array_values(array_unique([...($job['productLinks'] ?? []), ...$links]));
                $job['photos'] = [...($job['photos'] ?? []), ...$photos];
                if ($photos) {
                    unset($job['photosExpired']);
                }
                $booking->job = $job;
                $booking->clearResponse();
                $booking->stage = BookingStage::AwaitingReview;
                $event = __('Customer provided more information');
            } elseif ($booking->stage === BookingStage::RescheduleRequested && $booking->status === 'paid'
                && ($waiting || $booking->replacement_at?->isFuture())) {
                $lastOffer = ! $business && $booking->customer_offers >= BookingRequest::MAX_CUSTOMER_OFFERS;
                if ($decision === 'cancel' || ($decision === 'decline' && $lastOffer)) {
                    $event = $decision === 'cancel' ? __('Customer chose a full refund') : __('Both replacement times declined');
                    self::cancel($booking, __('We’ve cancelled your visit. You can make a fresh booking whenever you’re ready.'),
                        $booking->customerRescheduling() ? BookingRequest::DEPOSIT : null);
                } elseif (! $lastOffer && ($decision === 'another' || ($decision === 'decline' && ! $business))) {
                    $booking->clearResponse();
                    $booking->response_type = $business ? 'follow_up' : null;
                    $event = __('Customer requested another time');
                } else {
                    abort(403);
                }
            } else {
                abort(403);
            }

            $booking->recordActivity($event, 'customer', $message);
            BookingDecision::send($booking, $event, __('Open the booking to review the details.'), owner: true);
        });
    }
}
