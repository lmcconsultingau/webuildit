<?php

namespace App\Actions;

use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Notifications\BookingDecision;
use App\Notifications\VisitReminder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class MaintainBookings
{
    public function __invoke(): void
    {
        BookingRequest::where('response_due_at', '<=', now())->orWhere('remind_at', '<=', now())
            ->select('id')->eachById(function (BookingRequest $candidate): void {
                DB::transaction(function () use ($candidate): void {
                    $booking = BookingRequest::lockForUpdate()->find($candidate->id);
                    if ($booking?->response_due_at?->lte(now())) {
                        $this->expire($booking);
                        $booking->saveOrFail();
                    } elseif ($booking?->remind_at?->lte(now())) {
                        $booking->remind_at = null;
                        if ($booking->response_type === 'information') {
                            $booking->recordActivity(__('Information reminder sent'), 'system');
                            BookingDecision::send($booking, __('We still need a few details'), $booking->customer_message);
                        } elseif (VisitReminder::sendFor($booking)) {
                            $booking->recordActivity(__('Visit reminder queued'), 'system');
                        }
                        $booking->saveOrFail();
                    }
                });
            });

        BookingRequest::whereNotNull('refund_requested_at')
            ->where(function (Builder $query): void {
                $query->whereIn('refund_status', ['pending', 'processing']);
                if (now()->minute % 15 === 0) {
                    $query->orWhere(fn (Builder $partial) => $partial->where('refund_status', 'review')->whereNotNull('refund_parts'));
                }
            })
            ->whereIn('payment_method', ['stripe', 'card'])->eachById(new BookingRefund);

        $balances = app(BookingBalance::class);
        BookingRequest::where('stage', BookingStage::AwaitingFinalPayment)->whereNotNull('final_checkout_id')
            ->where('final_checkout_expires_at', '<=', now()->addMinutes(15))
            ->where(fn (Builder $query) => $query->whereNull('final_alerted_at')->orWhere('final_checkout_expires_at', '<=', now()))
            ->eachById(fn (BookingRequest $booking) => $balances->reconcile($booking));
    }

    private function expire(BookingRequest $booking): void
    {
        $type = $booking->response_type;
        $booking->clearResponse();
        $booking->recordActivity(__('Response deadline passed'), 'system');

        if ($type === 'business') {
            $booking->response_type = 'follow_up';
            BookingDecision::send($booking, __('Replacement time expired'), __('Contact the customer to arrange another time or cancel with a full refund.'), owner: true);
        } elseif ($type === 'customer') {
            BookingManagement::cancel($booking, __('The offer expired, so we’ve released the time and cancelled your visit. You can make a fresh booking whenever you’re ready.'), BookingRequest::DEPOSIT);
            BookingDecision::send($booking, __('Replacement time expired'), __('The visit was cancelled with a full $20 refund. Check the refund status in Administration.'), owner: true);
        } else {
            $booking->stage = BookingStage::Expired;
            $booking->approved_at = null;
            BookingDecision::send($booking, __('Your booking request has expired'), __('The response deadline has passed. No visit has been booked. Please get in touch if you still need help.'));
        }
    }
}
