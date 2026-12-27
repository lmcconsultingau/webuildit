<?php

namespace App\Actions;

use App\Models\BookingStage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;

/**
 * @phpstan-import-type Reservation from BookingHolds
 *
 * @phpstan-type Event array{start:int,end:int,title:string,label:string,colour:string,booking?:int,block?:int,replacement?:bool,address?:string,lane?:int,lanes?:int}
 * @phpstan-type Day array{date:CarbonImmutable,opens:int,closes:int,events:list<Event>}
 */
class CalendarEvents
{
    public function __construct(private BookingTravelDistance $travel) {}

    /**
     * @param  list<Reservation>  $visits
     * @return array<string, Day>
     */
    public function days(CarbonImmutable $from, CarbonImmutable $until, BookingSchedule $schedule, array $visits, bool $showTravel): array
    {
        $days = [];
        for ($date = $from; $date <= $until; $date = $date->addDay()) {
            [$opens, $closes] = $schedule->bounds($date);
            $events = [];
            foreach ($schedule->blocksOn($date) as $id => $block) {
                $events[] = [
                    'start' => $block['start_minute'], 'end' => $block['end_minute'], 'block' => $id,
                    'title' => $block['reason'] ? Crypt::decryptString($block['reason']) : __('Unavailable'),
                    'label' => $block['weekly'] ? __('Weekly block') : __('Blocked'), 'colour' => 'grey',
                ];
            }
            $days[$date->toDateString()] = compact('date', 'opens', 'closes', 'events');
        }

        $previous = $drives = $journeys = [];
        foreach ($visits as $visit) {
            $start = CarbonImmutable::createFromTimestamp($visit['start'], BookingSchedule::ZONE);
            $key = $start->toDateString();
            if (! isset($days[$key])) {
                continue;
            }
            $event = $this->appointment($visit, $start);
            $days[$key]['events'][] = $event;
            if (! $showTravel || ! $visit['booking'] || $visit['replacement'] || $event['colour'] === 'amber') {
                continue;
            }

            if (isset($previous[$key])) {
                $last = $previous[$key];
                $simulated = app()->isLocal() && ($last['simulated'] || $visit['simulated']);
                $origin = $last['address'];
                $destination = $visit['address'];
                if (mb_strtolower(trim($origin)) !== mb_strtolower(trim($destination)) || blank($origin)) {
                    if (! $simulated) {
                        $journeys[] = [$origin, $destination];
                    }
                    $departure = $schedule->driveStart($last['end'], $visit['start'], $visit['prepareAfter'] ?? null);
                    $drives[] = [$key, $departure, $origin, $destination, $simulated];
                }
            }
            $previous[$key] = $visit;
        }

        $seconds = $journeys ? $this->travel->drivingTimes($journeys) : [];
        foreach ($drives as [$key, $departure, $origin, $destination, $simulated]) {
            $duration = $simulated ? BookingHolds::SIMULATED_DRIVE_SECONDS : ($seconds[$origin][$destination] ?? null);
            $required = $duration ?? BookingHolds::FALLBACK_DRIVE_SECONDS;
            $minutes = (int) ceil($required / 60);
            if ($minutes > 0 && isset($days[$key])) {
                $start = BookingSchedule::minute(CarbonImmutable::createFromTimestamp($departure, BookingSchedule::ZONE)->format('H:i'));
                $days[$key]['events'][] = [
                    'start' => $start, 'end' => $start + $minutes, 'colour' => 'travel',
                    'title' => __('Travel · :minutes min', ['minutes' => $minutes]),
                    'label' => $duration === null ? __('Route unavailable') : __('Estimated drive'),
                ];
            }
        }

        foreach ($days as $key => $day) {
            $days[$key]['events'] = $this->layout($day['events']);
        }

        return $days;
    }

    /**
     * @param  Reservation  $visit
     * @return Event
     */
    private function appointment(array $visit, CarbonImmutable $start): array
    {
        $minute = BookingSchedule::minute($start->format('H:i'));
        $time = ['start' => $minute, 'end' => $minute + intdiv($visit['end'] - $visit['start'], 60)];
        $booking = $visit['booking'];
        if (! $booking) {
            return $time + ['title' => __('Temporary hold'), 'label' => __('Booking in progress'), 'colour' => 'amber'];
        }
        $details = $booking->details;

        return $time + [
            'booking' => $booking->id, 'replacement' => $visit['replacement'],
            'title' => trim($details['firstName'].' '.$details['lastName']),
            'address' => $visit['address'],
            'label' => $visit['replacement'] ? __('Proposed time') : $booking->stage->label(),
            'colour' => $visit['replacement'] ? 'amber' : match ($booking->stage) {
                BookingStage::Completed => 'grey',
                BookingStage::OnTheWay, BookingStage::WorkInProgress, BookingStage::OnHold, BookingStage::AwaitingFinalPayment => 'blue',
                BookingStage::Confirmed, BookingStage::CancellationRequested, BookingStage::RescheduleRequested => 'green',
                default => 'amber',
            },
        ];
    }

    /**
     * Place overlapping appointments and blocks beside each other.
     *
     * @param  list<Event>  $events
     * @return list<Event>
     */
    private function layout(array $events): array
    {
        usort($events, fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $ends = [];
        $group = 0;
        foreach ($events as $i => $event) {
            if ($ends && max($ends) <= $event['start']) {
                $ends = [];
                $group = $i;
            }
            $lane = 0;
            while (($ends[$lane] ?? 0) > $event['start']) {
                $lane++;
            }
            $ends[$lane] = max($event['end'], $event['start'] + 15);
            $events[$i]['lane'] = $lane;
            for ($index = $group; $index <= $i; $index++) {
                $events[$index]['lanes'] = count($ends);
            }
        }

        return $events;
    }
}
