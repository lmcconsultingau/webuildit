<?php

namespace App\Actions;

use App\Models\BookingRequest;
use App\Models\Enquiry;
use App\Models\EnquiryStage;
use App\Notifications\EnquiryReceived;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EnquiryLifecycle
{
    private static function update(string $reference, Closure $action): void
    {
        DB::transaction(function () use ($reference, $action): void {
            $enquiry = Enquiry::where('reference', $reference)->lockForUpdate()->firstOrFail();
            $action($enquiry);
        });
    }

    /** @param list<string> $links
     * @param  list<string>  $photos
     */
    public static function customer(string $reference, int $version, ?string $message, array $links = [], array $photos = []): void
    {
        self::update($reference, function (Enquiry $enquiry) use ($version, $message, $links, $photos): void {
            abort_unless(EnquiryAccess::allowed($enquiry), 403);
            if (! $enquiry->canReply() || count($enquiry->conversation ?? []) !== $version
                || ($message === null && $enquiry->stage === EnquiryStage::Resolved)) {
                throw ValidationException::withMessages(['submission' => __('This enquiry has changed. Refresh to see the latest messages.')]);
            }

            if ($message === null) {
                self::close($enquiry, __('You marked this enquiry as resolved.'));
                $enquiry->saveOrFail();
                EnquiryReceived::owner($enquiry, __('The customer resolved this enquiry.'));

                return;
            }

            EnquiryAccess::throttle('reply', $enquiry->details['email']);
            $enquiry->appendMessage('customer', trim($message), $links, $photos);
            $enquiry->stage = EnquiryStage::AwaitingUs;
            $enquiry->unread = false;
            $enquiry->deadline_at = $enquiry->remind_at = $enquiry->resolved_at = null;
            $enquiry->saveOrFail();
            EnquiryReceived::owner($enquiry, __('New customer reply'));
        });
    }

    private static function checkConversation(Enquiry $current, ?string $expectedVersion, bool $allowed): void
    {
        if (! $allowed || ($expectedVersion !== null && $current->managementVersion() !== $expectedVersion)) {
            throw ValidationException::withMessages(['submission' => __('This enquiry has changed. Refresh to see the latest messages.')]);
        }
    }

    public static function reply(Enquiry $enquiry, string $message, bool $resolve = false, ?string $expectedVersion = null): void
    {
        if (blank($message)) {
            throw ValidationException::withMessages(['message' => __('Enter a reply.')]);
        }
        self::update($enquiry->reference, function (Enquiry $current) use ($message, $resolve, $expectedVersion): void {
            self::checkConversation($current, $expectedVersion, $current->canReplyAsBusiness());
            $current->appendMessage('business', trim($message));
            $current->unread = true;
            if ($resolve) {
                self::close($current, __('We marked this enquiry as resolved.'));
            } else {
                $current->stage = EnquiryStage::AwaitingCustomer;
                $current->remind_at = now()->addDays(3);
                $current->deadline_at = now()->addDays(7);
            }
            $current->saveOrFail();
            EnquiryReceived::customer($current, __('We’ve replied to your enquiry.'));
        });
        $enquiry->refresh();
    }

    public static function resolve(Enquiry $enquiry, ?string $expectedVersion = null): void
    {
        self::update($enquiry->reference, function (Enquiry $current) use ($expectedVersion): void {
            self::checkConversation($current, $expectedVersion, $current->canReplyAsBusiness());
            self::close($current, __('We marked this enquiry as resolved.'));
            $current->saveOrFail();
            EnquiryReceived::customer($current, __('We’ve marked your enquiry as resolved. You can reopen it within 30 days.'));
        });
        $enquiry->refresh();
    }

    public static function close(Enquiry $enquiry, string $notice): void
    {
        $enquiry->appendMessage('system', $notice);
        $enquiry->stage = EnquiryStage::Resolved;
        $enquiry->resolved_at = now();
        $enquiry->remind_at = $enquiry->deadline_at = null;
    }

    public static function finishChange(BookingRequest $booking, string $notice, bool $notify = true): void
    {
        $enquiry = Enquiry::where('pending_change_id', $booking->id)->lockForUpdate()->first();
        if (! $enquiry) {
            return;
        }
        $enquiry->pending_change_id = null;
        if ($enquiry->stage === EnquiryStage::Spam) {
            $enquiry->saveOrFail();

            return;
        }
        self::close($enquiry, $notice);
        $enquiry->unread = true;
        $enquiry->saveOrFail();
        if ($notify) {
            EnquiryReceived::customer($enquiry, __('There’s an update about your booking request.'));
        }
    }

    public static function spam(Enquiry $enquiry, ?string $expectedVersion = null): void
    {
        self::update($enquiry->reference, function (Enquiry $current) use ($expectedVersion): void {
            self::checkConversation($current, $expectedVersion, $current->canMarkAsSpam());
            $current->stage = EnquiryStage::Spam;
            $current->remind_at = $current->deadline_at = null;
            $current->unread = false;
            $current->saveOrFail();
        });
        $enquiry->refresh();
    }

    public static function restoreFromSpam(Enquiry $enquiry, string $expectedVersion): void
    {
        self::update($enquiry->reference, function (Enquiry $current) use ($expectedVersion): void {
            self::checkConversation($current, $expectedVersion, $current->canRestoreFromSpam());
            $current->stage = $current->resolved_at ? EnquiryStage::Resolved : EnquiryStage::AwaitingUs;
            $current->saveOrFail();
        });
        $enquiry->refresh();
    }
}
