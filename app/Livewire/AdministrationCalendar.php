<?php

namespace App\Livewire;

use App\Actions\BookingHolds;
use App\Actions\BookingSchedule;
use App\Actions\CalendarEvents;
use App\Models\BookingRequest;
use Carbon\CarbonImmutable;
use Closure;
use Flux\Flux;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * @phpstan-import-type Hours from BookingSchedule
 * @phpstan-import-type Reservation from BookingHolds
 */
#[Layout('components.administration-layout')]
#[Title('Calendar | We Build It')]
class AdministrationCalendar extends Component
{
    #[Locked]
    public string $mode = 'week';

    #[Locked]
    public string $date;

    /** @var array<int, Hours> */
    public array $hours = [];

    public string $firstDate = '';

    public string $lastDate = '';

    public string $starts = '08:00';

    public string $ends = '09:00';

    public bool $wholeDay = false;

    public bool $weekly = false;

    public string $reason = '';

    #[Locked]
    public ?int $blockId = null;

    /** @var list<string> */
    #[Locked]
    public array $conflicts = [];

    #[Locked]
    public string $revision = '';

    #[Locked]
    public ?int $visitId = null;

    #[Locked]
    public bool $replacement = false;

    public function boot(): void
    {
        $user = auth()->user();
        abort_unless($user?->hasVerifiedEmail() && $user->can('access administration'), 403);
    }

    public function mount(): void
    {
        $this->date = CarbonImmutable::today(BookingSchedule::ZONE)->toDateString();
        $this->hours = BookingSchedule::hours();
    }

    public function switchView(string $mode, ?string $date = null): void
    {
        abort_unless(in_array($mode, ['list', 'day', 'week', 'month'], true), 422);
        if ($date !== null) {
            Validator::make(['date' => $date], ['date' => ['required', 'date_format:Y-m-d']])->validate();
            $this->date = $date;
        }
        $this->mode = $mode;

        if ($mode === 'day' && $date !== null) {
            $this->js("document.getElementById('calendar-period')?.focus()");
        }
    }

    private function period(): string
    {
        return $this->mode === 'list' ? 'week' : $this->mode;
    }

    public function move(int $direction): void
    {
        abort_unless(in_array($direction, [-1, 0, 1], true), 422);
        $day = CarbonImmutable::parse($this->date, BookingSchedule::ZONE);
        $this->date = (match (true) {
            $direction === 0 => CarbonImmutable::today(BookingSchedule::ZONE),
            $this->mode === 'month' => $day->addMonthsNoOverflow($direction),
            $this->period() === 'week' => $day->addWeeks($direction),
            default => $day->addDays($direction),
        })->toDateString();
    }

    private function resetEditor(): void
    {
        $this->resetValidation();
        $this->reset('firstDate', 'lastDate', 'starts', 'ends', 'wholeDay', 'weekly', 'reason', 'blockId', 'conflicts');
    }

    public function editHours(): void
    {
        $this->resetEditor();
        $this->hours = BookingSchedule::hours();
        Flux::modal('working-hours')->show();
    }

    public function saveHours(BookingHolds $holds): void
    {
        $this->validate([
            'hours' => ['array:1,2,3,4,5,6,7', 'size:7'],
            'hours.*' => ['array:open,starts,ends'],
            'hours.*.open' => ['required', 'boolean'],
            'hours.*.starts' => ['required', 'date_format:H:i', 'regex:/:(00|30)$/'],
            'hours.*.ends' => ['required', 'date_format:H:i', 'regex:/:(00|30)$/'],
        ], ['hours.*.*.regex' => __('Choose a time on the hour or half hour.')]);
        $rows = [];
        foreach ($this->hours as $weekday => $hours) {
            if ($hours['open'] && $hours['ends'] <= $hours['starts']) {
                throw ValidationException::withMessages(["hours.$weekday.ends" => __('Finish after the start time.')]);
            }
            $rows[] = ['weekday' => $weekday] + $hours;
        }

        $current = new BookingSchedule(BookingSchedule::hours(), []);
        $proposed = new BookingSchedule($this->hours, []);
        $this->saveChange($holds, 'working-hours',
            fn (CarbonImmutable $start, int $minutes): bool => $current->allows($start, $minutes) && ! $proposed->allows($start, $minutes),
            fn () => DB::table('working_hours')->upsert($rows, ['weekday'], ['open', 'starts', 'ends']));
    }

    public function newBlock(): void
    {
        $this->resetEditor();
        $this->firstDate = max($this->date, CarbonImmutable::today(BookingSchedule::ZONE)->toDateString());
        Flux::modal('block-time')->show();
    }

    public function saveBlock(BookingHolds $holds): void
    {
        $this->validate([
            'firstDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.CarbonImmutable::today(BookingSchedule::ZONE)->toDateString()],
            'lastDate' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:firstDate'],
            'starts' => ['exclude_if:wholeDay,true', 'required', 'date_format:H:i'],
            'ends' => ['exclude_if:wholeDay,true', 'required', 'date_format:H:i', 'after:starts'],
            'reason' => ['string', 'max:250'],
        ], [
            'firstDate.after_or_equal' => __('Choose today or a future date.'),
            'lastDate.after_or_equal' => __('Choose an end date on or after the start date.'),
            'ends.after' => __('Finish after the start time.'),
        ]);

        $block = [
            'first_date' => $this->firstDate, 'last_date' => $this->lastDate ?: ($this->weekly ? null : $this->firstDate),
            'weekly' => $this->weekly, 'start_minute' => $this->wholeDay ? 0 : BookingSchedule::minute($this->starts),
            'end_minute' => $this->wholeDay ? 1440 : BookingSchedule::minute($this->ends),
            'reason' => filled($this->reason) ? trim($this->reason) : null,
        ];
        $schedule = new BookingSchedule([], [$block]);
        $this->saveChange($holds, 'block-time', function (CarbonImmutable $start, int $minutes) use ($schedule): bool {
            $minute = BookingSchedule::minute($start->format('H:i'));

            return BookingSchedule::overlaps($schedule->blocksOn($start), $minute, $minute + $minutes);
        }, function () use ($block): void {
            if ($block['reason'] !== null) {
                $block['reason'] = Crypt::encryptString($block['reason']);
            }
            DB::table('calendar_blocks')->insert($block);
            $this->date = $this->firstDate;
        }, $schedule);
    }

    /** @param  Closure(CarbonImmutable, int):bool  $conflicts */
    private function saveChange(BookingHolds $holds, string $modal, Closure $conflicts, Closure $save, ?BookingSchedule $block = null): void
    {
        $now = CarbonImmutable::now(BookingSchedule::ZONE);
        $from = $block ? CarbonImmutable::parse($this->firstDate, BookingSchedule::ZONE) : $now->startOfDay();
        $last = $block?->blocks[0]['last_date'] ?? null;
        $until = $last ? CarbonImmutable::parse($last, BookingSchedule::ZONE)->endOfDay() : null;
        $readVisits = fn (): array => $holds->reservations($from, $until, asOf: $now);
        $visits = $readVisits();
        $affected = [];
        foreach ($visits as $visit) {
            $start = CarbonImmutable::createFromTimestamp($visit['start'], BookingSchedule::ZONE);
            if ($visit['end'] > $now->timestamp && $conflicts($start, (int) ceil(($visit['end'] - $visit['start']) / 60))) {
                $affected[] = ($visit['booking']?->customerReference() ?? __('Temporary hold')).' · '.$start->format('j M Y, g:i a');
            }
        }

        $through = $visits ? CarbonImmutable::createFromTimestamp(end($visits)['start'], BookingSchedule::ZONE) : $from;
        $current = BookingSchedule::load($from, $through);
        if ($block && ! $affected) {
            foreach ($holds->blockedDrives($visits, $current, $block, $now) as $index) {
                $visit = $visits[$index];
                $affected[] = __('Travel to :visit', ['visit' => $visit['booking']?->customerReference() ?? __('Temporary hold')])
                    .' · '.CarbonImmutable::createFromTimestamp($visit['start'], BookingSchedule::ZONE)->format('j M Y, g:i a');
            }
        }
        if ($affected) {
            $this->conflicts = $affected;

            return;
        }

        // Route lookups can take several seconds. Recheck the calendar under the lock before saving.
        $revision = $this->revision($current, $visits);
        Cache::lock('booking:holds:lock', 5)->block(2, function () use ($readVisits, $from, $through, $revision, $modal, $save): void {
            if ($revision !== $this->revision(BookingSchedule::load($from, $through), $readVisits())) {
                $this->conflicts = [__('The calendar changed. Check the times and try again.')];

                return;
            }

            $save();
            $this->resetEditor();
            Flux::modal($modal)->close();
            session()->flash('calendar.status', $modal === 'working-hours' ? __('Working hours updated.') : __('Time blocked.'));
        });
    }

    public function inspectBlock(int $id): void
    {
        [, $from, $until] = $this->range();
        abort_unless(isset(BookingSchedule::load($from, $until)->blocks[$id]), 404);

        $this->resetEditor();
        $this->blockId = $id;
        Flux::modal('remove-block')->show();
    }

    public function removeBlock(): void
    {
        abort_if($this->blockId === null, 403);
        DB::table('calendar_blocks')->where('id', $this->blockId)->delete();
        $this->resetEditor();
        Flux::modal('remove-block')->close();
        session()->flash('calendar.status', __('Time block removed.'));
    }

    public function showVisit(int $id, bool $replacement = false): void
    {
        $this->visitId = $id;
        $this->replacement = $replacement;
        Flux::modal('calendar-visit')->show();
    }

    /** @return array{CarbonImmutable, CarbonImmutable, CarbonImmutable} */
    private function range(): array
    {
        $day = CarbonImmutable::parse($this->date, BookingSchedule::ZONE);
        $from = match ($this->period()) {
            'day' => $day,
            'week' => $day->startOfWeek(CarbonImmutable::MONDAY),
            default => $day->startOfMonth()->startOfWeek(CarbonImmutable::MONDAY),
        };
        $until = match ($this->period()) {
            'day' => $day->endOfDay(),
            'week' => $from->addDays(6)->endOfDay(),
            default => $day->endOfMonth()->endOfWeek(CarbonImmutable::SUNDAY),
        };

        return [$day, $from, $until];
    }

    /** @param list<Reservation> $visits */
    private function revision(BookingSchedule $schedule, array $visits): string
    {
        return hash('sha256', serialize([$schedule, array_map(fn (array $visit): array => [
            $visit['start'], $visit['end'], $visit['address'], $visit['simulated'], $visit['booking']?->getRawOriginal(), $visit['replacement'],
        ], $visits)]));
    }

    public function checkReservations(BookingHolds $holds): void
    {
        [, $from, $until] = $this->range();
        $visits = $holds->reservations($from, $until, forCalendar: true);
        if ($this->revision === $this->revision(BookingSchedule::load($from, $until), $visits)) {
            $this->skipRender();
        }
    }

    public function render(CalendarEvents $events, BookingHolds $holds): View
    {
        [$day, $from, $until] = $this->range();
        $schedule = BookingSchedule::load($from, $until);
        $visits = $holds->reservations($from, $until, forCalendar: true);
        $this->revision = $this->revision($schedule, $visits);

        return view('livewire.administration-calendar', [
            'day' => $day, 'from' => $from, 'until' => $until, 'period' => $this->period(),
            'days' => $events->days($from, $until, $schedule, $visits, $this->mode !== 'month'),
            'visit' => $this->visitId ? BookingRequest::find($this->visitId) : null,
            'block' => $this->blockId ? ($schedule->blocks[$this->blockId] ?? null) : null,
        ]);
    }
}
