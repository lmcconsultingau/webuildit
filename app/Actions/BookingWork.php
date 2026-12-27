<?php

namespace App\Actions;

use App\Models\BookingRequest;
use App\Models\BookingStage;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class BookingWork
{
    public const IMMEDIATE = ['depart', 'start', 'pause', 'resume'];

    /** @return array<string, string> */
    public static function options(BookingRequest $booking): array
    {
        if ($booking->status !== 'paid' || ! $booking->starts_at || ! $booking->minutes
            || $booking->work_finished_at || $booking->final_paid_at || $booking->response_due_at
            || $booking->starts_at->gte(CarbonImmutable::tomorrow('Australia/Melbourne'))) {
            return [];
        }

        $noShow = $booking->starts_at->isFuture() || $booking->worked_seconds > 0 ? [] : ['noShow' => __('Record a no show')];

        return match ($booking->stage) {
            BookingStage::Confirmed => ['depart' => __('On the way'), 'start' => __('Start work')] + $noShow,
            BookingStage::OnTheWay => ['start' => __('Start work')] + $noShow,
            BookingStage::WorkInProgress => [
                'pause' => __('Pause work'), 'extend' => __('Add approved time'), 'finish' => __('Finish work'),
            ],
            BookingStage::OnHold => ($booking->worked_seconds < self::limit($booking) ? ['resume' => __('Resume work')] : [])
                + ['extend' => __('Add approved time'), 'finish' => __('Finish work')],
            default => [],
        };
    }

    public static function limit(BookingRequest $booking): int
    {
        return ($booking->minutes + $booking->extra_minutes) * 60;
    }

    public static function reservedUntil(BookingRequest $booking, ?CarbonImmutable $asOf = null): CarbonImmutable
    {
        if ($booking->work_finished_at) {
            return $booking->work_finished_at->timezone(BookingSchedule::ZONE);
        }

        $asOf ??= CarbonImmutable::now(BookingSchedule::ZONE);
        $start = $booking->starts_at->timezone(BookingSchedule::ZONE);
        if (! $start->isSameDay($asOf) || ! in_array($booking->stage, [BookingStage::WorkInProgress, BookingStage::OnHold], true)) {
            if (isset($booking->job['restoredAt'])) {
                $start = $start->max(CarbonImmutable::createFromTimestamp($booking->job['restoredAt'], BookingSchedule::ZONE));
            }

            return $start->addSeconds(self::limit($booking));
        }

        return self::projectedFinish($booking, $asOf);
    }

    public static function projectedFinish(BookingRequest $booking, ?CarbonImmutable $asOf = null): CarbonImmutable
    {
        $asOf ??= CarbonImmutable::now(BookingSchedule::ZONE);
        $remaining = self::limit($booking) - self::elapsed($booking, $asOf);
        $scheduled = $booking->starts_at->timezone(BookingSchedule::ZONE)->addSeconds(self::limit($booking));

        return $scheduled->max($asOf->addSeconds($remaining));
    }

    /** @return non-negative-int */
    public static function elapsed(BookingRequest $booking, CarbonImmutable $now): int
    {
        $since = $booking->work_running_since;
        $running = $since ? max(0, $now->getTimestamp() - $since->getTimestamp()) : 0;

        return max(0, min(self::limit($booking), $booking->worked_seconds + $running));
    }

    public static function record(BookingRequest $booking, string $action, string $admin, ?int $extraMinutes = null, string $reason = ''): void
    {
        $options = self::options($booking);
        if (! isset($options[$action])) {
            throw ValidationException::withMessages(['management' => __('Refresh to check the latest booking status.')]);
        }

        $now = CarbonImmutable::now();
        $elapsed = self::elapsed($booking, $now);
        $note = null;
        switch ($action) {
            case 'depart':
                $booking->stage = BookingStage::OnTheWay;
                break;
            case 'noShow':
                $booking->stage = BookingStage::NoShow;
                $note = $reason;
                break;
            case 'start':
            case 'resume':
                if ($elapsed >= self::limit($booking)) {
                    throw ValidationException::withMessages(['management' => __('Record the customer’s approval for more time before continuing.')]);
                }
                $booking->work_running_since = $now;
                $booking->stage = BookingStage::WorkInProgress;
                break;
            case 'extend':
                if (! $extraMinutes || $extraMinutes < 1) {
                    throw ValidationException::withMessages(['extraMinutes' => __('Enter the extra minutes the customer approved.')]);
                }
                // Never bill the gap between reaching the previous limit and receiving approval.
                if ($booking->work_running_since) {
                    $booking->worked_seconds = $elapsed;
                    $booking->work_running_since = $now;
                }
                $booking->extra_minutes += $extraMinutes;
                $note = trans_choice('Customer approved one extra minute.|Customer approved :count extra minutes.', $extraMinutes);
                break;
            case 'pause':
            case 'finish':
                $booking->worked_seconds = $elapsed;
                $booking->work_running_since = null;
                if ($action === 'finish') {
                    $booking->work_finished_at = $now;
                    $booking->stage = BookingStage::AwaitingFinalPayment;
                } else {
                    $booking->stage = BookingStage::OnHold;
                }
                break;
        }
        $booking->recordActivity($options[$action], $admin, $note);
    }
}
