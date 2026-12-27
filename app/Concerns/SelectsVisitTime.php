<?php

namespace App\Concerns;

use App\Actions\BookingHolds;
use App\Actions\BookingSchedule;
use App\Models\BookingRequest;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;

trait SelectsVisitTime
{
    private function changeDuration(int $change): void
    {
        $this->minutes = max(60, min(240, $this->minutes + $change));
        $this->clearUnavailableSelection();
        $this->resetValidation();
    }

    private function clearUnavailableSelection(): void
    {
        if (! isset($this->visitDays[$this->visitDate])) {
            $this->visitDate = null;
        }

        if (! isset($this->startTimes[$this->startTime])) {
            $this->startTime = null;
        }

    }

    /** @return array<string, array<string, CarbonImmutable>> */
    #[Computed]
    public function dailySlots(): array
    {
        $now = CarbonImmutable::now(BookingSchedule::ZONE);
        $earliest = $this->quoteReference && $this->choosingVisitTime() ? $now->addHours(4) : $now->addSecond();
        $schedule = BookingSchedule::load($now, $now->addDays(29));
        $days = [];

        for ($offset = 0; $offset < 30; $offset++) {
            $day = $now->startOfDay()->addDays($offset);

            $days[$day->toDateString()] = $schedule->slots($day, $this->minutes, $earliest);
        }

        return $days;
    }

    /** @return array<string, CarbonImmutable> */
    #[Computed]
    public function visitDays(): array
    {
        return array_map(fn (array $slots) => reset($slots)->startOfDay(), array_filter($this->dailySlots));
    }

    protected function requiresOfferForShortNotice(): bool
    {
        return false;
    }

    /** @return array<string, CarbonImmutable> */
    #[Computed]
    public function startTimes(): array
    {
        $times = $this->dailySlots[$this->visitDate] ?? [];

        if (! $times) {
            return [];
        }

        return ! $this->choosingVisitTime() ? $times : app(BookingHolds::class)->available(
            $times, $this->minutes, $this->visitAddress(), $this->simulatedTravel(),
            customerRequest: $this->requiresOfferForShortNotice(),
        );
    }

    #[Computed]
    public function labourPrice(): int
    {
        return $this->quotedLabour ?? BookingRequest::labourFor($this->minutes);
    }

    private function validateVisitTime(): CarbonImmutable
    {
        $this->validate([
            'visitDate' => ['required', Rule::in(array_keys($this->visitDays))],
            'startTime' => ['required', Rule::in(array_keys($this->startTimes))],
        ], [
            'visitDate.required' => __('Choose a date.'),
            'visitDate.in' => __('Choose a date within the next 30 days.'),
            'startTime.required' => __('Choose a start time.'),
            'startTime.in' => __('Please choose another start time.'),
        ]);

        return $this->startTimes[$this->startTime];
    }

    /** @return list<string> */
    private function reviewReasons(?CarbonImmutable $start): array
    {
        $reasons = [];

        if ($this->outsideArea) {
            $reasons[] = __('The address is outside our standard service area.');
        } elseif ($this->travelFee === null) {
            $reasons[] = __('We couldn’t verify the travel distance.');
        }

        if ($this->needsHelp) {
            $reasons[] = __('The customer is unsure how long the job will take or needs more than 4 hours.');
        } elseif ($start?->isBefore(now()->addHours(4))) {
            $reasons[] = __('The customer requested a visit with less than 4 hours notice.');
        }

        return $reasons;
    }
}
