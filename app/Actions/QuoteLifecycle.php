<?php

namespace App\Actions;

use App\Models\BookingRequest;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use App\Notifications\QuoteReceived;
use App\Notifications\QuoteUpdate;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QuoteLifecycle
{
    public const VALID_DAYS = 14;

    public const RESPONSE_DAYS = 7;

    public const APPROVAL_METHODS = [
        'person' => 'In person', 'phone' => 'Phone', 'email' => 'Email',
        'sms' => 'SMS', 'messenger' => 'Facebook Messenger', 'other' => 'Other',
    ];

    public const REASONS = ['Too expensive', 'Found another provider', 'No longer required', 'Decided to do it myself', 'Other'];

    /** @return array<string, string> */
    public static function options(QuoteRequest $quote): array
    {
        return match ($quote->currentStage()) {
            QuoteStage::Review => ['withdraw' => __('Withdraw request')],
            QuoteStage::Response => ['respond' => __('Send information'), 'withdraw' => __('Withdraw request')],
            QuoteStage::Provided => [
                'accept' => __('Accept quote'), 'ask' => __('Ask a question'),
                'revise' => __('Request changes'), 'decline' => __('Decline quote'),
            ],
            QuoteStage::Accepted => ['ask' => __('Ask a question'), 'revise' => __('Request changes')],
            QuoteStage::Expired => ['revise' => __('Request an updated quote')],
            default => [],
        };
    }

    public function provide(QuoteRequest $quote, int $minutes, int $travelFee, string $note = '', ?int $labour = null, ?string $expectedVersion = null, bool $email = true): void
    {
        if ($minutes < 60 || $minutes > 600 || $minutes % 30 !== 0 || $travelFee < 0 || $travelFee > 65535) {
            throw ValidationException::withMessages(['estimate' => __('Check the duration and travel fee.')]);
        }

        $labour ??= BookingRequest::labourFor($minutes);
        if ($labour < 0 || $labour > 65535 || $labour + $travelFee < BookingRequest::DEPOSIT) {
            throw ValidationException::withMessages(['estimate' => __('Check the labour price and make sure the total covers the $20 deposit.')]);
        }

        $this->review($quote, function (QuoteRequest $current) use ($minutes, $labour, $travelFee, $note, $email): void {
            $current->minutes = $minutes;
            $current->labour = $labour;
            $current->travel_fee = $travelFee;
            $current->stage = QuoteStage::Provided;
            $current->expires_at = now()->addDays(self::VALID_DAYS);
            $current->remind_at = $email ? now()->addDays(7) : null;
            $current->versions = [...($current->versions ?? []), [
                'date' => now()->toIso8601String(), 'job' => $current->job, 'minutes' => $minutes,
                'labour' => $labour, 'travel' => $travelFee, 'total' => $current->total(), 'note' => trim($note),
            ]];
            $this->append($current, 'business', trim($note));
        }, message: $email ? QuoteStage::Provided->guidance() : null, expectedVersion: $expectedVersion);
    }

    public function recordApproval(QuoteRequest $quote, string $method, string $notes, string $expectedVersion): void
    {
        $administrator = auth()->user();
        abort_unless($administrator?->hasVerifiedEmail() && $administrator->can('access administration'), 403);
        $this->review($quote, function (QuoteRequest $current) use ($administrator, $method, $notes): void {
            if (! $current->assistance || ! isset(self::APPROVAL_METHODS[$method])) {
                $this->stale();
            }
            $current->recordAssistance($administrator, 'approved', $method, $notes);
            $current->stage = QuoteStage::Accepted;
        }, [QuoteStage::Provided], expectedVersion: $expectedVersion);
    }

    public function requestInformation(QuoteRequest $quote, string $question, ?string $expectedVersion = null): void
    {
        $deadline = now()->addDays(self::RESPONSE_DAYS);
        $this->review($quote, function (QuoteRequest $current) use ($question, $deadline): void {
            $this->businessMessage($current, $question);
            $current->stage = QuoteStage::Response;
            $current->remind_at = now()->addDays(3);
            $current->expires_at = $deadline;
        }, message: __('Please open your quote and reply to our question by :date (Melbourne time) so we can prepare your estimate.', [
            'date' => $deadline->copy()->timezone('Australia/Melbourne')->format('j F Y, g:i a'),
        ]), expectedVersion: $expectedVersion);
    }

    public function unableToAssist(QuoteRequest $quote, string $reason, ?string $expectedVersion = null): void
    {
        $this->review($quote, function (QuoteRequest $current) use ($reason): void {
            $this->businessMessage($current, $reason);
            $current->stage = QuoteStage::Unable;
        }, message: $reason, expectedVersion: $expectedVersion);
    }

    public function spam(QuoteRequest $quote, ?string $expectedVersion = null): void
    {
        $this->review($quote, function (QuoteRequest $current): void {
            $current->stage = QuoteStage::Spam;
        }, expectedVersion: $expectedVersion);
    }

    public function restoreFromSpam(QuoteRequest $quote, string $expectedVersion): void
    {
        $this->review($quote, function (QuoteRequest $current): void {
            $current->stage = QuoteStage::Review;
        }, [QuoteStage::Spam], expectedVersion: $expectedVersion);
    }

    public function reply(QuoteRequest $quote, string $reply, ?string $expectedVersion = null): void
    {
        $this->review($quote, function (QuoteRequest $current) use ($reply): void {
            if ($current->unanswered_since === null) {
                $this->stale();
            }
            $this->businessMessage($current, $reply);
        }, QuoteStage::REPLY_STAGES,
            __('We’ve replied to your question. View your quote to read our message.'), $expectedVersion, reply: true);
    }

    /** @param list<QuoteStage> $allowed */
    private function review(QuoteRequest $quote, Closure $update, array $allowed = [QuoteStage::Review],
        ?string $message = null, ?string $expectedVersion = null, bool $reply = false): void
    {
        DB::transaction(function () use ($quote, $update, $allowed, $message, $expectedVersion, $reply): void {
            $current = QuoteRequest::whereKey($quote->id)->lockForUpdate()->firstOrFail();
            if (! in_array($current->currentStage(), $allowed, true) || $current->version() !== $quote->version()
                || ($expectedVersion !== null && $current->managementVersion() !== $expectedVersion)) {
                $this->stale();
            }
            $update($current);
            if (! $current->isDirty('stage') || $current->stage !== QuoteStage::Accepted) {
                $current->unanswered_since = null;
            }
            $current->saveOrFail();
            if ($message !== null) {
                QuoteUpdate::customer($current, $message, reply: $reply);
            }
        });
        $quote->refresh();
    }

    private function businessMessage(QuoteRequest $quote, string $text): void
    {
        if (blank($text)) {
            throw ValidationException::withMessages(['message' => __('Enter a message.')]);
        }
        $this->append($quote, 'business', trim($text));
    }

    /** @param list<string> $links
     * @param  list<string>  $photos
     */
    private function append(QuoteRequest $quote, string $from, string $text, array $links = [], array $photos = []): void
    {
        if ($text !== '' || $links || $photos) {
            $quote->conversation = [...($quote->conversation ?? []), [
                'from' => $from, 'text' => $text, 'date' => now()->toIso8601String(), 'links' => $links, 'photos' => $photos,
            ]];
        }
    }

    private function stale(): never
    {
        throw ValidationException::withMessages(['submission' => __('This quote has changed. Please refresh and review the latest details.')]);
    }

    /**
     * @param  array{message?:string,reason?:string,productLinks?:array<int,string>,job?:array<string,mixed>,photos?:list<string>}  $data
     */
    public function customer(string $reference, int $version, string $action, array $data): void
    {
        DB::transaction(function () use ($reference, $version, $action, $data): void {
            $quote = QuoteRequest::where('reference', $reference)->lockForUpdate()->firstOrFail();
            abort_unless(QuoteAccess::allowed($quote), 403);
            if ($quote->version() !== $version || ! isset(self::options($quote)[$action])) {
                $this->stale();
            }
            $message = trim($data['message'] ?? '');
            $summary = match ($action) {
                'accept' => __('The customer accepted the estimate. A visit is yet to be booked.'),
                'decline' => __('The customer declined the quote.'),
                'withdraw' => __('The customer withdrew the request.'),
                'ask' => __('The customer asked a question.'),
                'respond' => __('The customer supplied more information.'),
                'revise' => __('The customer requested a revised estimate.'),
                default => $this->stale(),
            };

            if ($action === 'accept') {
                $quote->stage = QuoteStage::Accepted;
            } elseif ($action === 'decline') {
                $quote->stage = QuoteStage::Declined;
                $quote->feedback = ['reason' => $data['reason'] ?? '', 'comment' => $message];
            } elseif ($action === 'withdraw') {
                $quote->stage = QuoteStage::Withdrawn;
            } elseif ($action === 'ask') {
                $quote->unanswered_since ??= now();
                $this->append($quote, 'customer', $message);
            } else {
                $photos = $data['photos'] ?? [];
                $links = array_values(array_filter($data['productLinks'] ?? [], 'filled'));
                $job = $quote->job;
                if ($action === 'revise') {
                    $this->append($quote, 'customer', __('Requested changes to the job.')."\n".$message, $links, $photos);
                    $job = array_replace($job, $data['job'] ?? $this->stale(), ['productLinks' => $links]);
                } else {
                    $this->append($quote, 'customer', $message, $links, $photos);
                }

                $job['photos'] = [...$job['photos'], ...$photos];
                $quote->job = $job;
                $quote->stage = QuoteStage::Review;
                $quote->labour = $quote->travel_fee = $quote->minutes = null;
                $quote->booking_request_id = null;
            }
            if ($action !== 'ask' && $action !== 'accept') {
                $quote->expires_at = $quote->remind_at = null;
            }
            $quote->saveOrFail();
            $replyIndex = in_array($action, ['ask', 'respond', 'revise'], true) ? array_key_last($quote->conversation) : null;
            QuoteReceived::ownerUpdate($quote, $summary, $replyIndex);
        });
    }
}
