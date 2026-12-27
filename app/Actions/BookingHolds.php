<?php

namespace App\Actions;

use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use App\Notifications\BookingUpdate;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * @phpstan-type Visit array{start: int, end: int, address: string, simulated: bool, prepareAfter?:?int}
 * @phpstan-type Reservation array{start:int,end:int,address:string,simulated:bool,booking:?BookingRequest,replacement:bool,prepareAfter?:?int}
 * @phpstan-type NextVisit array{id: ?int, start: int, address: string, simulated: bool, hold: bool, prepareAfter:?int}
 * @phpstan-type WorkWarning array{heading:string, text:string, deadline:int}
 * @phpstan-type PreparationWindow array{previousEnd:int, latestStart:int, drive:?int}
 */
class BookingHolds
{
    public const SIMULATED_DRIVE_SECONDS = 30 * 60;

    public const FALLBACK_DRIVE_SECONDS = 60 * 60;

    public function __construct(private BookingTravelDistance $travel, private BookingDeposit $deposits) {}

    /** @return array<string, array{start: int, end: int, expires: int, address?: string, simulated?: bool}> */
    private function active(): array
    {
        $now = now()->getTimestamp();

        return array_filter(Cache::get('booking:holds', []), fn (array $hold): bool => $hold['expires'] > $now);
    }

    /**
     * @param  array<string, CarbonImmutable>  $times
     * @return array<string, CarbonImmutable>
     */
    public function available(array $times, int $minutes, string $address, bool $simulated, ?string $exceptHold = null, bool $customerRequest = false): array
    {
        if (! $times) {
            return [];
        }

        $visits = $this->visits(reset($times), reconcile: true, exceptHold: $exceptHold);

        return $this->reachable($times, $minutes, $address, $simulated, $visits,
            BookingSchedule::load(reset($times)->timezone(BookingSchedule::ZONE)), customerRequest: $customerRequest);
    }

    /** @return list<Visit> */
    private function visits(CarbonImmutable $date, bool $reconcile = false, ?int $replacing = null, ?CarbonImmutable $asOf = null, ?string $exceptHold = null): array
    {
        $day = $date->timezone(BookingSchedule::ZONE)->startOfDay();

        return array_map(fn (array $visit): array => [
            'start' => $visit['start'], 'end' => $visit['end'],
            'address' => $visit['address'], 'simulated' => $visit['simulated'],
            'prepareAfter' => $visit['prepareAfter'] ?? null,
        ], $this->reservations($day, $day->endOfDay(), $reconcile, $replacing, asOf: $asOf, exceptHold: $exceptHold));
    }

    /** @return Closure(): list<Visit> */
    private function visitReader(CarbonImmutable $start, ?int $replacing = null, ?string $exceptHold = null): Closure
    {
        // Compare both reads at the same instant so a pause growing during a route lookup is not a schedule change.
        $asOf = CarbonImmutable::now(BookingSchedule::ZONE);

        return fn (): array => $this->visits($start, replacing: $replacing, asOf: $asOf, exceptHold: $exceptHold);
    }

    /** @return list<Reservation> */
    public function reservations(
        CarbonImmutable $from,
        ?CarbonImmutable $until = null,
        bool $reconcile = false,
        ?int $replacing = null,
        bool $forCalendar = false,
        ?CarbonImmutable $asOf = null,
        ?string $exceptHold = null,
    ): array {
        $visits = [];

        foreach ($this->active() as $owner => $hold) {
            if ($owner === $exceptHold) {
                continue;
            }
            if ($hold['start'] >= $from->timestamp && (! $until || $hold['start'] <= $until->timestamp)) {
                $visits[] = [
                    'booking' => null, 'replacement' => false,
                    'start' => $hold['start'],
                    'end' => $hold['end'],
                    'address' => isset($hold['address']) ? Crypt::decryptString($hold['address']) : '',
                    'simulated' => $hold['simulated'] ?? false,
                ];
            }
        }

        $bookings = BookingRequest::query()
            ->when($replacing, fn (Builder $query) => $query->whereKeyNot($replacing))
            ->whereNotIn('stage', [BookingStage::Cancelled, BookingStage::Expired, BookingStage::Declined, BookingStage::NoShow])
            ->where('starts_at', '>=', $from->utc())
            ->when($until, fn (Builder $query) => $query->where('starts_at', '<=', $until->utc()))
            ->where(function (Builder $query) use ($forCalendar, $reconcile): void {
                $query->where('status', 'paid')
                    ->when($forCalendar, fn (Builder $query) => $query->orWhere('stage', BookingStage::Completed))
                    ->orWhere(fn (Builder $offer) => $offer->where('response_type', 'offer')->where('response_due_at', '>', now()))
                    ->orWhere(fn (Builder $pending) => $pending->where('status', 'pending')
                        ->where(fn (Builder $due) => $due->where('payment_due_at', '>', now())
                            ->when($reconcile, fn (Builder $stripe) => $stripe->orWhereNotNull('checkout_id'))));
            })
            ->get(['id', 'reference', 'starts_at', 'minutes', 'extra_minutes', 'worked_seconds', 'work_running_since', 'work_finished_at',
                'job', 'stage', 'status', 'checkout_id', 'payment_due_at', 'response_type', 'response_due_at', 'approved_at', 'rescheduled_at',
                ...($forCalendar ? ['details'] : [])]);

        foreach ($bookings as $booking) {
            if ($booking->status === 'pending' && ! $booking->payment_due_at?->isFuture()) {
                if ($reconcile) {
                    $this->deposits->reconcileOverdue($booking);
                }
                if ($booking->stage !== BookingStage::Confirmed) {
                    continue;
                }
            }

            if ($booking->starts_at && $booking->minutes) {
                $job = $booking->job;
                $end = BookingWork::reservedUntil($booking, $asOf)->getTimestamp();
                $visits[] = [
                    'booking' => $booking, 'replacement' => false,
                    'start' => min($booking->starts_at->getTimestamp(), $end),
                    'end' => $end,
                    'prepareAfter' => $this->preparationAfter($booking, $booking->starts_at),
                    'address' => $job['address'] ?? '',
                    'simulated' => $job['simulated_travel'] ?? false,
                ];
            }
        }

        $replacements = BookingRequest::where('replacement_at', '>=', $from->utc())
            ->when($until, fn (Builder $query) => $query->where('replacement_at', '<=', $until->utc()))
            ->where('response_due_at', '>', now())
            ->when($replacing, fn (Builder $query) => $query->whereKeyNot($replacing))
            ->get(['id', 'replacement_at', 'response_due_at', 'minutes', 'job', 'stage', ...($forCalendar ? ['details'] : [])]);
        foreach ($replacements as $replacement) {
            if (! $replacement->minutes) {
                continue;
            }
            $job = $replacement->job;
            $visits[] = [
                'booking' => $replacement, 'replacement' => true,
                'start' => $replacement->replacement_at->getTimestamp(),
                'end' => $replacement->replacement_at->addMinutes($replacement->minutes)->getTimestamp(),
                'prepareAfter' => $this->reschedulePreparation($replacement->replacement_at, $replacement->response_due_at),
                'address' => $job['address'],
                'simulated' => $job['simulated_travel'] ?? false,
            ];
        }

        usort($visits, fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        return $visits;
    }

    /**
     * @param  array<string, CarbonImmutable>  $times
     * @param  list<Visit>  $visits
     * @return array<string, CarbonImmutable>
     */
    private function reachable(array $times, int $minutes, string $address, bool $simulated, array $visits, BookingSchedule $schedule,
        bool $checkHours = true, bool $customerRequest = false): array
    {
        $drives = [];
        $now = CarbonImmutable::now(BookingSchedule::ZONE);
        $automaticFrom = $now->addHours(4);
        // An offer needs a future reply deadline, entered to the minute.
        $earliestPaymentDeadline = $now->startOfMinute()->addMinute()->addMinutes(BookingDeposit::WINDOW_MINUTES);
        foreach ($times as $slot => $time) {
            if ($checkHours && ! $schedule->allows($time, $minutes)) {
                unset($times[$slot]);

                continue;
            }
            $start = $time->getTimestamp();
            $end = $time->addMinutes($minutes)->getTimestamp();
            $previous = $next = null;

            foreach ($visits as $visit) {
                if ($visit['start'] >= $end) {
                    $next = $visit;
                    break;
                }

                if ($visit['end'] > $start) {
                    unset($times[$slot]);

                    continue 2;
                }

                $previous = $visit;
            }

            $candidate = compact('start', 'end', 'address', 'simulated');
            if ($customerRequest && $time->lt($automaticFrom)) {
                $candidate['prepareAfter'] = $earliestPaymentDeadline->getTimestamp();
            }
            $drives[] = [$slot, $previous ?? $this->base($time->timezone(BookingSchedule::ZONE)), $candidate];
            if ($next) {
                $drives[] = [$slot, $candidate, $next];
            }
        }

        foreach ($this->conflictingDrives($drives, $schedule) as $slot) {
            unset($times[$slot]);
        }

        return $times;
    }

    /**
     * @template Key of array-key
     *
     * @param  list<array{Key, Visit, Visit}>  $drives
     * @return list<Key>
     */
    private function conflictingDrives(array $drives, BookingSchedule $schedule): array
    {
        $journeys = [];
        $local = app()->isLocal();
        foreach ($drives as [, $from, $to]) {
            if (! $local || (! $from['simulated'] && ! $to['simulated'])) {
                $journeys[] = [$from['address'], $to['address']];
            }
        }

        $seconds = $journeys ? $this->travel->drivingTimes($journeys) : [];
        $conflicts = [];
        foreach ($drives as [$key, $from, $to]) {
            $origin = $from['address'];
            $destination = $to['address'];
            $duration = $seconds[$origin][$destination] ?? self::FALLBACK_DRIVE_SECONDS;
            if ($local && ($from['simulated'] || $to['simulated'])) {
                $duration = mb_strtolower(trim($origin)) === mb_strtolower(trim($destination)) ? 0 : self::SIMULATED_DRIVE_SECONDS;
            }
            if ($schedule->driveStart($from['end'], $to['start'], $to['prepareAfter'] ?? null) + $duration > $to['start']) {
                $conflicts[] = $key;
            }
        }

        return $conflicts;
    }

    /**
     * @param  list<Reservation>  $visits
     * @return list<int> Indices of visits that could no longer be reached after adding the block.
     */
    public function blockedDrives(array $visits, BookingSchedule $current, BookingSchedule $block, CarbonImmutable $now): array
    {
        $drives = [];
        foreach ($visits as $index => $visit) {
            $previous = $visits[$index - 1] ?? null;
            if ($visit['start'] <= $now->timestamp) {
                continue;
            }
            $start = CarbonImmutable::createFromTimestamp($visit['start'], BookingSchedule::ZONE);
            if (! $previous || $previous['end'] < $start->startOfDay()->timestamp) {
                $previous = $this->base($start);
            }
            if ($previous['end'] >= $visit['start']) {
                continue;
            }
            $finish = CarbonImmutable::createFromTimestamp($previous['end'], BookingSchedule::ZONE);
            if ($start->isSameDay($finish) && BookingSchedule::overlaps($block->blocksOn($start),
                BookingSchedule::minute($finish->format('H:i')), BookingSchedule::minute($start->format('H:i')))) {
                $drives[] = [$index, $previous, $visit];
            }
        }

        $proposed = new BookingSchedule($current->hours, [...$current->blocks, ...$block->blocks]);

        return $this->conflictingDrives($drives, $proposed);
    }

    /** @return list<string> */
    public function scheduleWarnings(CarbonImmutable $start, int $minutes, string $address): array
    {
        $start = $start->timezone(BookingSchedule::ZONE);

        return $this->warningsFor($start, $minutes, $address, BookingSchedule::load($start), $this->visits($start, reconcile: true));
    }

    /** @return NextVisit|null */
    private function nextReservation(BookingRequest $booking, CarbonImmutable $until, bool $reconcile = false): ?array
    {
        $now = CarbonImmutable::now(BookingSchedule::ZONE);
        $from = $booking->starts_at->isAfter($now) ? $now->startOfDay() : $booking->starts_at;
        foreach ($this->reservations($from, $until, $reconcile, replacing: $booking->id) as $visit) {
            $next = $visit['booking'];
            if ($visit['start'] < $booking->starts_at->getTimestamp() && $visit['end'] <= $now->getTimestamp()) {
                continue;
            }
            if (in_array($next?->stage, [BookingStage::AwaitingFinalPayment, BookingStage::Completed], true)) {
                continue;
            }

            return [
                'id' => $next?->id, 'start' => $visit['start'], 'address' => $visit['address'],
                'prepareAfter' => $visit['prepareAfter'] ?? null,
                'simulated' => $visit['simulated'], 'hold' => ! $next || $visit['replacement'] || $next->status !== 'paid',
            ];
        }

        return null;
    }

    /** @param NextVisit $next */
    private function driveToNext(BookingRequest $booking, array $next): ?int
    {
        return $this->driveBetween($booking->job['address'] ?? '', $next['address'], $next['simulated'] || ($booking->job['simulated_travel'] ?? false));
    }

    private function driveBetween(string $from, string $to, bool $simulated): ?int
    {
        if (app()->isLocal() && $simulated) {
            return mb_strtolower(trim($from)) === mb_strtolower(trim($to)) ? 0 : self::SIMULATED_DRIVE_SECONDS;
        }

        return $this->travel->drivingTimes([[$from, $to]])[$from][$to] ?? null;
    }

    private function travelAdvice(?int $drive): string
    {
        return match ($drive) {
            null => __('Travel time unavailable. Allowing 60 minutes.'),
            0 => __('Both visits are at the same address.'),
            default => __('Allow :minutes min for travel.', ['minutes' => (int) ceil($drive / 60)]),
        };
    }

    /**
     * @param  Closure(): void  $save
     * @return WorkWarning|null A partial visit needs acknowledgement before the timer can run.
     */
    public function startWork(BookingRequest $booking, ?int $acknowledgedDeadline, Closure $save): ?array
    {
        $until = CarbonImmutable::now(BookingSchedule::ZONE)->endOfDay();
        $next = $this->nextReservation($booking, $until);
        $drive = $next ? $this->driveToNext($booking, $next) : null;

        return Cache::lock('booking:holds:lock', 5)->block(2, function () use ($booking, $until, $next, $drive, $acknowledgedDeadline, $save): ?array {
            if (BookingRequest::whereKeyNot($booking->id)->whereNotNull('work_running_since')->exists()) {
                throw ValidationException::withMessages(['management' => __('Pause or finish the other job before starting this timer.')]);
            }
            if ($until->isPast() || $next !== $this->nextReservation($booking, $until)) {
                throw ValidationException::withMessages(['management' => __('The schedule changed. Check the time and try again.')]);
            }

            $warning = $this->workLimit($booking, $next, $drive);
            if ($warning) {
                if ($warning['deadline'] <= now()->getTimestamp()) {
                    throw ValidationException::withMessages(['management' => __('There’s no time to work now.').' '.$warning['text']]);
                }
                if ($warning['deadline'] !== $acknowledgedDeadline) {
                    return $warning;
                }
            }

            $save();

            return null;
        });
    }

    /** @return WorkWarning|null */
    public function workWarning(BookingRequest $booking): ?array
    {
        if (! $booking->work_running_since || $booking->stage !== BookingStage::WorkInProgress) {
            return null;
        }

        $next = $this->nextReservation($booking, CarbonImmutable::now(BookingSchedule::ZONE)->endOfDay());

        return $this->workLimit($booking, $next, $next ? $this->driveToNext($booking, $next) : null);
    }

    /**
     * @param  NextVisit|null  $next
     * @return WorkWarning|null
     */
    private function workLimit(BookingRequest $booking, ?array $next, ?int $drive): ?array
    {
        $now = CarbonImmutable::now(BookingSchedule::ZONE);
        $remaining = BookingWork::limit($booking) - BookingWork::elapsed($booking, $now);
        if ($remaining <= 0) {
            return null;
        }

        $schedule = BookingSchedule::load($now);
        [$opens, $closes] = $schedule->bounds($now);
        $minute = BookingSchedule::minute($now->format('H:i'));
        if ($minute < $opens || $minute >= $closes) {
            return ['heading' => __('Stop work now'), 'text' => __('This is outside working hours.'), 'deadline' => $now->getTimestamp()];
        }

        $deadline = $now->setTime(intdiv($closes, 60), $closes % 60)->getTimestamp();
        $reason = __('Your working day ends then.');
        $blocks = $schedule->blockedIntervals($now);
        foreach ($blocks as [$start, $end]) {
            if ($end > $now->timestamp && $start < $deadline) {
                $deadline = $start;
                $reason = $start <= $now->timestamp ? __('This time is blocked on the calendar.') : __('Blocked time starts then.');
            }
        }

        if ($next) {
            $duration = $drive ?? self::FALLBACK_DRIVE_SECONDS;
            $preparation = $schedule->preparationStart($now->getTimestamp(), $next['start'], $next['prepareAfter']);
            $finishBy = $next['start'] - $duration - ($preparation === null ? 0 : BookingSchedule::PREPARATION_SECONDS);
            if ($preparation !== null && $preparation > $finishBy) {
                $finishBy = $now->getTimestamp();
            }
            if ($finishBy < $deadline) {
                $deadline = $finishBy;
                $time = CarbonImmutable::createFromTimestamp($next['start'], BookingSchedule::ZONE)->format('g:i a');
                $reason = $next['hold'] ? __('A time is held for :time.', ['time' => $time]) : __('Your next visit is at :time.', ['time' => $time]);
                $reason .= ' '.$this->travelAdvice($drive);
                if ($preparation !== null) {
                    $reason .= ' '.__('Allow 30 minutes to get ready before leaving.');
                }
            }
        }

        if ($now->getTimestamp() + $remaining <= $deadline) {
            return null;
        }

        $finish = CarbonImmutable::createFromTimestamp($deadline, BookingSchedule::ZONE);

        return [
            'heading' => $finish->isFuture() ? __('Finish by :time', ['time' => $finish->format($finish->second ? 'g:i:s a' : 'g:i a')]) : __('Stop work now'),
            'text' => $reason,
            'deadline' => $deadline,
        ];
    }

    /** @param  (Closure(): void)|null  $save */
    public function checkExtension(BookingRequest $booking, int $minutes, ?Closure $save = null): ?string
    {
        $until = BookingWork::projectedFinish($booking)->addMinutes($minutes)->endOfDay()->addHour();
        $next = $this->nextReservation($booking, $until, reconcile: $save !== null);
        $drive = $next ? $this->driveToNext($booking, $next) : null;

        if (! $save) {
            return $this->extensionConflict($booking, $minutes, $next, $drive);
        }

        return Cache::lock('booking:holds:lock', 5)->block(2, function () use ($booking, $minutes, $until, $next, $drive, $save): ?string {
            if ($next !== $this->nextReservation($booking, $until)) {
                throw ValidationException::withMessages(['schedule' => __('The next visit changed. Check the extra time again.')]);
            }

            $conflict = $this->extensionConflict($booking, $minutes, $next, $drive);
            if ($conflict) {
                return $conflict;
            }
            $save();

            return null;
        });
    }

    /** @param  NextVisit|null  $next */
    private function extensionConflict(BookingRequest $booking, int $minutes, ?array $next, ?int $drive): ?string
    {
        $from = BookingWork::projectedFinish($booking);
        $finish = $from->addMinutes($minutes);
        $schedule = BookingSchedule::load($from);
        $minute = BookingSchedule::minute($from->format('H:i'));
        [, $closes] = $schedule->bounds($from);
        $end = $minute + $minutes + ($from->second ? 1 : 0);
        if ($end > $closes || BookingSchedule::overlaps($schedule->blocksOn($from), $minute, $end)) {
            return __('The extra time would run outside working hours or into blocked time. Choose fewer minutes or arrange another visit.');
        }
        if (! $next) {
            return null;
        }
        $duration = $drive ?? self::FALLBACK_DRIVE_SECONDS;
        $departure = $schedule->driveStart($finish->getTimestamp(), $next['start'], $next['prepareAfter']);
        $late = (int) ceil(($departure + $duration - $next['start']) / 60);
        if ($late <= 0) {
            return null;
        }

        $start = CarbonImmutable::createFromTimestamp($next['start'], BookingSchedule::ZONE)->format('D j M, g:i a');
        $visit = $next['hold'] ? __('The next time held is :time.', ['time' => $start]) : __('Your next visit is :time.', ['time' => $start]);
        $travel = $this->travelAdvice($drive);
        if ($departure > $finish->timestamp) {
            $travel .= ' '.__('Allow 30 minutes to get ready before leaving.');
        }

        $advice = $next['hold']
            ? __('Choose fewer minutes or wait for the hold to be released.')
            : __('Choose fewer minutes or confirm a new time with the next customer before extending this visit.');

        return $visit.' '.$travel.' '.trans_choice('You could arrive 1 minute late.|You could arrive :count minutes late.', $late).' '.$advice;
    }

    /**
     * @param  list<Visit>  $visits
     * @return list<string>
     */
    private function warningsFor(CarbonImmutable $start, int $minutes, string $address, BookingSchedule $schedule, array $visits, bool $simulated = false): array
    {
        $end = $start->addMinutes($minutes);
        $warnings = [];
        [$opens, $closes] = $schedule->bounds($start);
        $from = BookingSchedule::minute($start->format('H:i'));
        if ($from < $opens || $from + $minutes > $closes) {
            $warnings[] = __('This visit falls outside working hours.');
        }
        if (BookingSchedule::overlaps($schedule->blocksOn($start), $from, $from + $minutes)) {
            $warnings[] = __('This visit overlaps blocked time on the calendar.');
        }

        $overlaps = false;
        foreach ($visits as $visit) {
            if ($visit['start'] < $end->timestamp && $visit['end'] > $start->timestamp) {
                $overlaps = true;
                $warnings[] = __('Double booking. Another visit or hold runs from :start to :end.', [
                    'start' => CarbonImmutable::createFromTimestamp($visit['start'], BookingSchedule::ZONE)->format('g:i a'),
                    'end' => CarbonImmutable::createFromTimestamp($visit['end'], BookingSchedule::ZONE)->format('g:i a'),
                ]);
            }
        }
        if (! $overlaps && ! $this->reachable(['visit' => $start], $minutes, $address, $simulated, $visits, $schedule, checkHours: false)) {
            $warnings[] = __('There isn’t enough time to prepare and travel.');
        }

        return $warnings;
    }

    /** @return Visit */
    private function base(CarbonImmutable $start): array
    {
        $midnight = $start->startOfDay()->getTimestamp();

        return ['start' => $midnight, 'end' => $midnight, 'address' => (string) config('services.google.booking_base'), 'simulated' => false];
    }

    private function reschedulePreparation(CarbonImmutable $start, CarbonImmutable $decision): ?int
    {
        return $decision->gt($start->subHours(4)) ? $decision->getTimestamp() : null;
    }

    private function preparationAfter(BookingRequest $booking, CarbonImmutable $start, ?CarbonImmutable $replyBy = null): ?int
    {
        if ($booking->status === 'paid' && ! $booking->starts_at?->equalTo($start)) {
            return $this->reschedulePreparation($start, $replyBy ?? CarbonImmutable::now());
        }
        if (! $replyBy && $booking->starts_at?->equalTo($start)) {
            if ($booking->rescheduled_at) {
                return $this->reschedulePreparation($start, $booking->rescheduled_at);
            }
            if ($booking->response_type === 'offer') {
                $replyBy = $booking->response_due_at;
            } elseif ($booking->approved_at) {
                $payment = $booking->payment_due_at;
                $accepted = $payment?->subMinutes(BookingDeposit::WINDOW_MINUTES) ?? $booking->approved_at;

                return $accepted->gt($start->subHours(4)) ? ($payment ?? $accepted)->getTimestamp() : null;
            }
        }

        return $replyBy?->gt($start->subHours(4)) ? $replyBy->addMinutes(BookingDeposit::WINDOW_MINUTES)->getTimestamp() : null;
    }

    public function replacementDeadline(BookingRequest $booking, CarbonImmutable $start): CarbonImmutable
    {
        $start = $start->timezone(BookingSchedule::ZONE);
        $schedule = BookingSchedule::load($start);
        $visits = $this->visits($start, replacing: $booking->id);
        $window = $this->preparationWindow($start, $booking->job['address'], $booking->job['simulated_travel'] ?? false, $visits, $schedule);
        $latest = CarbonImmutable::createFromTimestamp($window['latestStart'], BookingSchedule::ZONE)->startOfMinute();
        $deadline = $schedule->replacementDeadline($latest);
        if (! $deadline?->isFuture()) {
            throw ValidationException::withMessages(['visit' => __('Choose a later visit so the customer can reply during working hours and we have time to prepare and drive.')]);
        }

        return $deadline;
    }

    public function checkDepositLinkTime(CarbonImmutable $start, string $address): void
    {
        if ($start->lt(now()->addHours(4))) {
            $window = $this->preparationWindow($start, $address, false, $this->visits($start), BookingSchedule::load($start));
            $conflict = $this->preparationConflict($window, now()->addMinutes(BookingDeposit::WINDOW_MINUTES)->getTimestamp());
            if ($conflict) {
                throw ValidationException::withMessages(['schedule' => $conflict]);
            }
        }
    }

    /**
     * @param  list<Visit>  $visits
     * @return PreparationWindow
     */
    private function preparationWindow(CarbonImmutable $start, string $address, bool $simulated, array $visits, BookingSchedule $schedule): array
    {
        $previous = $this->base($start);
        foreach ($visits as $visit) {
            if ($visit['start'] < $start->getTimestamp() && $visit['end'] > $previous['end']) {
                $previous = $visit;
            }
        }

        $drive = $this->driveBetween($previous['address'], $address, $simulated || $previous['simulated']);
        $departure = $start->getTimestamp() - ($drive ?? self::FALLBACK_DRIVE_SECONDS);

        return [
            'previousEnd' => $schedule->preparationStart($previous['end'], $start->getTimestamp(), null) ?? $previous['end'],
            'latestStart' => $departure - BookingSchedule::PREPARATION_SECONDS,
            'drive' => $drive,
        ];
    }

    /** @param PreparationWindow $window */
    private function preparationConflict(array $window, int $after, ?string $deadlineField = null, bool $paid = false): ?string
    {
        if (max($after, $window['previousEnd']) <= $window['latestStart']) {
            return null;
        }

        $advice = __('Allow 30 minutes to get ready before leaving.').' '.$this->travelAdvice($window['drive']);
        $latest = CarbonImmutable::createFromTimestamp($window['latestStart'], BookingSchedule::ZONE)
            ->subMinutes($paid ? 0 : BookingDeposit::WINDOW_MINUTES)->startOfMinute();
        if ($deadlineField && $latest->isFuture() && $window['previousEnd'] <= $window['latestStart']) {
            $time = ['time' => $latest->format('j M, g:i a')];
            $message = $paid ? __('Set the reply deadline to :time or earlier.', $time)
                : __('Set the reply deadline to :time or earlier so the customer has 30 minutes to pay.', $time);

            throw ValidationException::withMessages([$deadlineField => $message.' '.$advice]);
        }

        return ! $paid && ($deadlineField || $after > now()->getTimestamp())
            ? __('Allow 30 minutes for the customer to pay.').' '.$advice
            : $advice;
    }

    public function schedule(BookingRequest $booking, CarbonImmutable $start, int $minutes, string $address, Closure $save, ?CarbonImmutable $replyBy = null): void
    {
        $result = $this->checkSchedule($booking, $start, $minutes, $address, function (array $conflicts) use ($save): void {
            if ($conflicts) {
                throw ValidationException::withMessages(['schedule' => implode(' ', $conflicts).' '.__('Choose another time.')]);
            }
            $save();
        }, $replyBy);
        if ($result === null) {
            throw ValidationException::withMessages(['schedule' => __('Availability has changed. Please check the time again.')]);
        }
    }

    /**
     * @param  Closure(list<string>):void  $decide
     * @return bool|null Whether the visit fits, or null if availability changed during the lookup.
     */
    public function checkSchedule(BookingRequest $booking, CarbonImmutable $start, int $minutes, string $address, Closure $decide, ?CarbonImmutable $replyBy = null): ?bool
    {
        $start = $start->timezone(BookingSchedule::ZONE);
        $readVisits = $this->visitReader($start, $booking->exists ? $booking->id : null);
        $visits = $readVisits();
        $schedule = BookingSchedule::load($start);
        $simulated = $booking->job['simulated_travel'] ?? false;
        $conflicts = $this->warningsFor($start, $minutes, $address, $schedule, $visits, $simulated);
        $window = ! $conflicts && $this->preparationAfter($booking, $start, $replyBy) !== null
            ? $this->preparationWindow($start, $address, $simulated, $visits, $schedule) : null;

        return Cache::lock('booking:holds:lock', 5)->block(2, function () use ($readVisits, $start, $visits, $decide, $schedule, $conflicts, $window, $booking, $replyBy): ?bool {
            if ($visits !== $readVisits() || $schedule != BookingSchedule::load($start)) {
                return null;
            }
            // The route lookup and lock wait count towards the notice left for a move agreed now.
            $after = $this->preparationAfter($booking, $start, $replyBy);
            if (! $conflicts && $after !== null) {
                if (! $window) {
                    return null;
                }
                $conflict = $this->preparationConflict($window, $after, $replyBy ? ($booking->exists ? 'deadline' : 'replyBy') : null,
                    $booking->status === 'paid');
                if ($conflict) {
                    $conflicts[] = $conflict;
                }
            }
            $decide($conflicts);

            return $conflicts === [];
        });
    }

    public function confirmReschedule(BookingRequest $booking, CarbonImmutable $replacement): bool
    {
        if (! in_array($booking->stage, [BookingStage::RescheduleRequested, BookingStage::OnHold], true)
            || $booking->replacement_at || ! $replacement->isFuture() || ! $booking->minutes) {
            return false;
        }

        $changed = false;
        $decide = function (array $conflicts) use ($booking, $replacement, &$changed): void {
            if ($conflicts) {
                return;
            }

            $changed = DB::transaction(function () use ($booking, $replacement): bool {
                $updated = BookingRequest::whereKey($booking->id)->where('stage', $booking->stage)->where('starts_at', $booking->starts_at)
                    ->where('status', 'paid')->whereNull('replacement_at')->where('change_requested_at', $booking->change_requested_at)
                    ->update(['starts_at' => $replacement->utc(), 'stage' => BookingStage::Confirmed,
                        'rescheduled_at' => now(), 'change_requested_at' => null, 'response_type' => null, 'customer_message' => null, 'remind_at' => BookingRequest::visitReminderAt($replacement)]) === 1;
                if ($updated && $booking->stage === BookingStage::RescheduleRequested) {
                    EnquiryLifecycle::finishChange($booking, __('We’ve rescheduled your visit. Check your booking for the new time.'));
                }

                return $updated;
            });
        };
        $this->checkSchedule($booking, $replacement, $booking->minutes, $booking->job['address'], $decide);

        return $changed;
    }

    public function reserve(string $owner, CarbonImmutable $start, int $minutes, string $address, bool $simulated): ?int
    {
        $start = $start->timezone(BookingSchedule::ZONE);
        $readVisits = $this->visitReader($start);
        $visits = $readVisits();
        $schedule = BookingSchedule::load($start);
        if (! $this->reachable(['visit' => $start], $minutes, $address, $simulated, $visits, $schedule)) {
            return null;
        }

        // Keep Google requests outside the lock and reject a schedule that changed during the lookup.
        $expires = Cache::lock('booking:holds:lock', 5)->get(function () use ($owner, $start, $minutes, $address, $simulated, $visits, $readVisits, $schedule): ?int {
            if ($visits !== $readVisits() || $schedule != BookingSchedule::load($start)) {
                return null;
            }

            $holds = $this->active();
            $expires = now()->addMinutes(15)->getTimestamp();
            $holds[$owner] = [
                'start' => $start->getTimestamp(),
                'end' => $start->addMinutes($minutes)->getTimestamp(),
                'expires' => $expires,
                'address' => Crypt::encryptString($address),
                'simulated' => $simulated,
            ];
            Cache::put('booking:holds', $holds, 900);

            return $expires;
        });

        return is_int($expires) ? $expires : null;
    }

    public function release(string $owner): void
    {
        Cache::lock('booking:holds:lock', 5)->block(2, function () use ($owner): void {
            $holds = $this->active();
            unset($holds[$owner]);
            Cache::put('booking:holds', $holds, 900);
        });
    }

    public function submit(BookingRequest $booking, ?string $offerVersion = null, ?QuoteRequest $quote = null): bool
    {
        if (! $booking->starts_at || ! $booking->minutes) {
            return false;
        }

        $start = $booking->starts_at->timezone(BookingSchedule::ZONE);
        $readVisits = $booking->exists ? null : $this->visitReader($start, exceptHold: $booking->reference);
        $visits = $readVisits ? $readVisits() : [];
        $schedule = BookingSchedule::load($start);
        if ($readVisits && ! $this->reachable(['visit' => $start], $booking->minutes, $booking->job['address'], $booking->job['simulated_travel'] ?? false, $visits, $schedule)) {
            return false;
        }

        return Cache::lock('booking:holds:lock', 5)->block(2, function () use ($booking, $offerVersion, $quote, $start, $readVisits, $visits, $schedule): bool {
            $reservedOffer = $booking->exists && $booking->getOriginal('response_type') === 'offer';
            if (! $reservedOffer && (! $this->owns($booking->reference, $start, $booking->minutes)
                || ($readVisits && $visits !== $readVisits())
                || ! $schedule->allows($start, $booking->minutes) || $schedule != BookingSchedule::load($start))) {
                return false;
            }

            if ($quote) {
                DB::transaction(function () use ($booking, $quote): void {
                    $current = QuoteRequest::whereKey($quote->id)->lockForUpdate()->firstOrFail();
                    if (! QuoteAccess::allowed($current) || $current->currentStage() !== QuoteStage::Accepted
                        || $current->version() !== $quote->version() || $booking->minutes !== $current->minutes
                        || $booking->labour !== $current->labourPrice()
                        || $booking->travel_fee !== $current->travel_fee || $booking->job['address'] !== $current->job['address']) {
                        throw ValidationException::withMessages(['submission' => __('This quote has changed. Please return to your quote before booking.')]);
                    }
                    $booking->user_id = $current->user_id;
                    $booking->job = array_replace($booking->job, [
                        'services' => $current->job['services'], 'description' => $current->job['description'],
                        'productLinks' => $current->job['productLinks'], 'quote' => $current->customerReference(),
                    ]);
                    if (! $booking->saveOrFail()) {
                        throw new RuntimeException('Booking could not be saved.');
                    }
                    $current->associateBooking($booking);
                    $current->saveOrFail();
                    if ($booking->status === 'requested') {
                        BookingUpdate::sendFor($booking);
                    }
                });
            } elseif ($booking->exists) {
                $saved = DB::transaction(function () use ($booking, $offerVersion): bool {
                    $current = BookingRequest::whereKey($booking->id)->where('user_id', $booking->user_id)->lockForUpdate()->firstOrFail();
                    if (! $current->canConfirm() || $current->offerVersion() !== $offerVersion || ! $booking->payment_due_at?->isFuture()) {
                        return false;
                    }

                    $booking->clearResponse();
                    $booking->recordActivity(__('Offer accepted'), 'customer');

                    return $booking->saveOrFail();
                });
                if (! $saved) {
                    return false;
                }
            } elseif (! $booking->saveOrFail()) {
                throw new RuntimeException('Booking could not be saved.');
            }

            $holds = $this->active();
            unset($holds[$booking->reference]);
            Cache::put('booking:holds', $holds, 900);

            return true;
        });
    }

    public function owns(string $owner, CarbonImmutable $start, int $minutes): bool
    {
        $hold = $this->active()[$owner] ?? null;

        return $hold && $hold['start'] === $start->getTimestamp() && $hold['end'] === $start->addMinutes($minutes)->getTimestamp();
    }
}
