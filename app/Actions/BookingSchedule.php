<?php

namespace App\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * @phpstan-type Hours array{open:bool, starts:string, ends:string}
 * @phpstan-type Block array{first_date:string,last_date:?string,weekly:bool,start_minute:int,end_minute:int,reason:?string}
 */
class BookingSchedule
{
    public const ZONE = 'Australia/Melbourne';

    public const PREPARATION_SECONDS = 30 * 60;

    /**
     * @param  array<int, Hours>  $hours
     * @param  array<int, Block>  $blocks
     */
    public function __construct(public readonly array $hours, public readonly array $blocks) {}

    /** @return array<int, Hours> */
    public static function hours(): array
    {
        $hours = array_fill(1, 7, ['open' => true, 'starts' => '08:00', 'ends' => '18:00']);
        foreach (DB::table('working_hours')->get() as $row) {
            $hours[$row->weekday] = ['open' => (bool) $row->open, 'starts' => $row->starts, 'ends' => $row->ends];
        }

        return $hours;
    }

    public static function load(CarbonImmutable $from, ?CarbonImmutable $until = null): self
    {
        $blocks = [];
        $rows = DB::table('calendar_blocks')->where('first_date', '<=', ($until ?? $from)->toDateString())
            ->where(fn ($query) => $query->whereNull('last_date')->orWhere('last_date', '>=', $from->toDateString()))
            ->get();
        foreach ($rows as $row) {
            $blocks[$row->id] = [
                'first_date' => $row->first_date, 'last_date' => $row->last_date, 'weekly' => (bool) $row->weekly,
                'start_minute' => (int) $row->start_minute, 'end_minute' => (int) $row->end_minute, 'reason' => $row->reason,
            ];
        }

        return new self(self::hours(), $blocks);
    }

    public static function minute(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }

    public static function time(int $minute): string
    {
        $hour = intdiv($minute, 60) % 24;

        return sprintf('%d:%02d %s', $hour % 12 ?: 12, $minute % 60, $hour < 12 ? 'am' : 'pm');
    }

    /** @return array<int, Block> */
    public function blocksOn(CarbonImmutable $day): array
    {
        $date = $day->toDateString();

        return array_filter($this->blocks, fn (array $block): bool => $block['first_date'] <= $date
            && ($block['last_date'] === null || $block['last_date'] >= $date)
            && (! $block['weekly'] || CarbonImmutable::parse($block['first_date'], self::ZONE)->dayOfWeekIso === $day->dayOfWeekIso));
    }

    /** @return array{int, int} */
    public function bounds(CarbonImmutable $day): array
    {
        $hours = $this->hours[$day->dayOfWeekIso];

        return $hours['open'] ? [self::minute($hours['starts']), self::minute($hours['ends'])] : [0, 0];
    }

    public function replacementDeadline(CarbonImmutable $latest): ?CarbonImmutable
    {
        $now = CarbonImmutable::now(self::ZONE);
        $remaining = 4 * 3600;
        $deadline = null;
        for ($day = $now->startOfDay(); $day->lt($latest); $day = $day->addDay()) {
            [$opens, $closes] = $this->bounds($day);
            $from = $day->setTime(intdiv($opens, 60), $opens % 60)->max($now);
            $until = $day->setTime(intdiv($closes, 60), $closes % 60)->min($latest);
            $available = $until->getTimestamp() - $from->getTimestamp();
            if ($available <= 0) {
                continue;
            }
            if ($available >= $remaining) {
                return $from->addSeconds($remaining);
            }
            $remaining -= $available;
            $deadline = $until;
        }

        return $deadline;
    }

    public function allows(CarbonImmutable $start, int $minutes): bool
    {
        $start = $start->timezone(self::ZONE);
        [$opens, $closes] = $this->bounds($start);
        $from = self::minute($start->format('H:i'));

        return $from >= $opens && $from + $minutes <= $closes
            && ! self::overlaps($this->blocksOn($start), $from, $from + $minutes);
    }

    /** @return list<array{int, int}> Block boundaries in chronological order, in Unix seconds. */
    public function blockedIntervals(CarbonImmutable $day): array
    {
        $blocks = $this->blocksOn($day);
        usort($blocks, fn (array $a, array $b): int => $a['start_minute'] <=> $b['start_minute']);
        $intervals = [];
        foreach ($blocks as $block) {
            $start = $block['start_minute'];
            $end = $block['end_minute'];
            $intervals[] = [
                $day->setTime(intdiv($start, 60), $start % 60)->getTimestamp(),
                $day->setTime(intdiv($end, 60), $end % 60)->getTimestamp(),
            ];
        }

        return $intervals;
    }

    /** Only consecutive visits without a break can skip preparation. */
    public function preparationStart(int $previousEnd, int $visitStart, ?int $prepareAfter): ?int
    {
        $day = CarbonImmutable::createFromTimestamp($visitStart, self::ZONE)->startOfDay();
        $midnight = $day->getTimestamp();
        if ($previousEnd <= $midnight) {
            $prepareAfter = max($midnight, $prepareAfter ?? $previousEnd);
        }
        foreach ($this->blockedIntervals($day) as [$start, $end]) {
            if ($start < $visitStart && $end > $previousEnd) {
                $prepareAfter = max($end, $prepareAfter ?? $previousEnd);
            }
        }

        return $prepareAfter === null ? null : max($previousEnd, $prepareAfter);
    }

    public function driveStart(int $previousEnd, int $visitStart, ?int $prepareAfter): int
    {
        $preparation = $this->preparationStart($previousEnd, $visitStart, $prepareAfter);

        return $preparation === null ? $previousEnd : $preparation + self::PREPARATION_SECONDS;
    }

    /** @param array<int, Block> $blocks */
    public static function overlaps(array $blocks, int $from, int $to): bool
    {
        foreach ($blocks as $block) {
            if ($from < $block['end_minute'] && $to > $block['start_minute']) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, CarbonImmutable> */
    public function slots(CarbonImmutable $day, int $minutes, CarbonImmutable $earliest): array
    {
        [$opens, $closes] = $this->bounds($day);
        $blocks = $this->blocksOn($day);
        $times = [];
        for ($minute = $opens; $minute + $minutes <= $closes; $minute += 30) {
            $time = $day->setTime(intdiv($minute, 60), $minute % 60);
            if ($time->gte($earliest) && ! self::overlaps($blocks, $minute, $minute + $minutes)) {
                $times[$time->format('H:i')] = $time;
            }
        }

        return $times;
    }
}
