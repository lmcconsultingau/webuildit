<?php

namespace App\Concerns;

use App\Actions\BookingHolds;
use App\Actions\BookingManagement;
use App\Actions\BookingSchedule;
use App\Actions\BookingTravelDistance;
use App\Actions\IssueAssistedBooking;
use App\Actions\QuoteLifecycle;
use App\Models\BookingRequest;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Throwable;

trait PreparesAssistedBooking
{
    use SelectsVisitTime;

    private const VISIT_FIELDS = [
        ...self::JOB_FIELDS, 'metres', 'pricedAddress', 'accessNotes', 'minutes', 'travelFee', 'outsideArea',
        'visitDate', 'startTime', 'needsHelp', 'quoteReference', 'quoteVersion', 'quotedLabour',
        'manualVisit', 'customLabour', 'labour', 'travel', 'exceptionApproval',
    ];

    public string $accessNotes = '';

    public ?string $visitDate = null;

    public ?string $startTime = null;

    public bool $needsHelp = false;

    #[Locked]
    public bool $manualVisit = false;

    /** @var list<string> */
    #[Locked]
    public array $shownWarnings = [];

    /** @var array{administrator:int,at:string,reason:string,warnings:list<string>}|null */
    #[Locked]
    public ?array $exceptionApproval = null;

    public string $overrideReason = '';

    public bool $overrideConfirmed = false;

    public string $bookingAction = '';

    public string $approvalMethod = '';

    public string $approvalNotes = '';

    public bool $approvalConfirmed = false;

    public bool $depositReceived = false;

    public string $replyBy = '';

    #[Locked]
    public ?int $travelFee = null;

    #[Locked]
    public bool $outsideArea = false;

    #[Locked]
    public ?string $quoteReference = null;

    #[Locked]
    public int $quoteVersion = 0;

    #[Locked]
    public ?int $quotedLabour = null;

    private function startFromQuote(string $reference): void
    {
        abort_unless(Str::isUuid($reference), 404);
        $this->quoteReference = $reference;
        $quote = $this->sourceQuote;
        abort_if($quote === null, 404);
        $this->quoteVersion = $quote->version();
        if ($quote->currentStage() !== QuoteStage::Accepted) {
            return;
        }

        $this->accountId = $quote->user_id;
        $this->details->fill($quote->details);
        $this->fill(Arr::only($quote->job, ['services', 'description', 'productLinks', 'address']));
        $this->metres = $quote->job['metres'] ?? null;
        $this->pricedAddress = $this->address;
        $this->travelFee = $quote->travel_fee;
        $this->quotedLabour = $quote->labourPrice();
        $this->minutes = $quote->minutes;
        $this->jobStarted = true;
        $this->step = 'job';
    }

    #[Computed]
    public function sourceQuote(): ?QuoteRequest
    {
        return $this->quoteReference ? QuoteRequest::where('reference', $this->quoteReference)->first() : null;
    }

    #[Computed]
    public function quoteUnavailable(): bool
    {
        return $this->quoteReference !== null && ($this->sourceQuote?->currentStage() !== QuoteStage::Accepted
            || $this->sourceQuote->version() !== $this->quoteVersion);
    }

    protected function choosingVisitTime(): bool
    {
        return $this->booking && in_array($this->step, ['job', 'schedule', 'visit', 'adjust'], true);
    }

    protected function simulatedTravel(): bool
    {
        return false;
    }

    #[Computed]
    public function durationLabel(): string
    {
        return BookingRequest::durationFor($this->minutes);
    }

    public function prepareSchedule(BookingTravelDistance $distance): void
    {
        abort_unless($this->booking && $this->step === 'job' && ! $this->draftConflict, 403);
        if ($this->quoteUnavailable) {
            return;
        }
        $this->validate(['accessNotes' => ['string', 'max:5000']]);
        if (! $this->quoteReference) {
            $this->checkJob($distance);
        }
        if ($this->manualVisit) {
            $this->showAssistedStep('adjust');

            return;
        }
        $this->visitDate ??= array_key_first($this->visitDays);
        $this->clearUnavailableSelection();
        $this->showAssistedStep('schedule');
    }

    public function adjustDuration(int $change): void
    {
        abort_unless($this->booking && $this->step === 'schedule' && ! $this->quoteReference && in_array($change, [-30, 30], true), 403);
        $this->changeDuration($change);
        $this->saveDraft();
    }

    public function reviewVisit(): void
    {
        abort_unless($this->booking && $this->step === 'schedule' && ! $this->draftConflict, 403);
        if ($this->quoteUnavailable) {
            return;
        }
        if (! $this->needsHelp) {
            $this->validateVisitTime();
        }
        $this->showAssistedStep('visit');
    }

    public function editSchedule(): void
    {
        abort_unless($this->booking && in_array($this->step, ['visit', 'adjust'], true), 403);
        if ($this->manualVisit && ! $this->quoteReference) {
            $this->reset('customLabour', 'labour', 'travel', 'quotedLabour');
            $this->travelFee = BookingRequest::travelFeeFor($this->metres);
            if (! in_array($this->minutes, range(60, 240, 30), true)) {
                $this->minutes = 60;
                $this->needsHelp = true;
                $this->startTime = null;
            }
        }
        $this->manualVisit = false;
        $this->clearUnavailableSelection();
        $this->showAssistedStep('schedule');
    }

    public function adjustVisit(): void
    {
        abort_unless($this->booking && in_array($this->step, ['schedule', 'visit'], true) && ! $this->draftConflict, 403);
        $this->needsHelp = false;
        $this->manualVisit = true;
        $this->travel = (string) $this->travelFee;
        $this->showAssistedStep('adjust');
    }

    public function previewAdjustment(): void
    {
        abort_unless($this->booking && $this->step === 'adjust' && ! $this->draftConflict, 403);
        if ($this->quoteUnavailable) {
            return;
        }
        $this->validate([
            'visitDate' => ['required', 'date_format:Y-m-d'],
            'startTime' => ['required', 'date_format:H:i'],
        ], [
            'visitDate.required' => __('Choose a date.'),
            'startTime.required' => __('Choose a start time.'),
        ]);
        if (! $this->quoteReference) {
            $price = $this->estimatePrice();
            $this->quotedLabour = $price['labour'];
            $this->travelFee = $price['travel'];
        }
        if (! $this->proposedStart) {
            throw ValidationException::withMessages(['startTime' => __('Choose a future start time that allows the visit to finish on the same day.')]);
        }
        $this->showAssistedStep('visit');
    }

    #[Computed]
    public function proposedStart(): ?CarbonImmutable
    {
        if (! $this->visitDate || ! $this->startTime || $this->needsHelp) {
            return null;
        }
        if (! $this->manualVisit) {
            return $this->startTimes[$this->startTime] ?? null;
        }

        $local = $this->visitDate.' '.$this->startTime;
        $start = CarbonImmutable::parse($local, BookingSchedule::ZONE);

        return $start->format('Y-m-d H:i') === $local && $start->isFuture()
            && $start->addMinutes($this->minutes)->lte($start->addDay()->startOfDay()) ? $start : null;
    }

    /** @return list<string> */
    #[Computed]
    public function visitWarnings(): array
    {
        $start = $this->proposedStart;
        $warnings = $this->reviewReasons($start);
        if (! $this->manualVisit || ! $start) {
            return $warnings;
        }

        if (! $this->quoteReference) {
            if ($this->minutes > 240) {
                $warnings[] = __('This visit is longer than 4 hours.');
            }
            $standard = BookingRequest::labourFor($this->minutes);
            if ($this->quotedLabour !== $standard) {
                $warnings[] = __('Standard labour is $:standard. You’ve entered $:price.', ['standard' => $standard, 'price' => $this->quotedLabour]);
            }
            $fee = BookingRequest::travelFeeFor($this->metres);
            if ($fee === null && ! $this->outsideArea) {
                $warnings[] = __('We couldn’t verify the travel distance.');
            } elseif ($fee !== null && $fee !== $this->travelFee) {
                $warnings[] = __('Standard travel is $:standard. You’ve entered $:price.', ['standard' => $fee, 'price' => $this->travelFee]);
            }
        }

        return $warnings;
    }

    /** @return list<string> */
    #[Computed]
    public function visitConflicts(): array
    {
        return $this->manualVisit && $this->proposedStart
            ? app(BookingHolds::class)->scheduleWarnings($this->proposedStart, $this->minutes, $this->visitAddress())
            : [];
    }

    public function approveExceptions(): void
    {
        abort_unless($this->booking && $this->step === 'visit' && ! $this->draftConflict && ! $this->quoteUnavailable, 403);
        if (! $this->proposedStart || $this->visitConflicts || $this->travelFee === null || ! $this->visitWarnings || $this->shownWarnings !== $this->visitWarnings) {
            $this->overrideConfirmed = false;
            throw ValidationException::withMessages(['exceptions' => $this->visitConflicts
                ? __('Choose an available time before approving exceptions.')
                : __('The visit has changed. Check the time and warnings again.')]);
        }
        $this->validate([
            'overrideReason' => ['required', 'string', 'max:1000'],
            'overrideConfirmed' => ['accepted'],
        ], [
            'overrideReason.required' => __('Enter a reason for approving these exceptions.'),
            'overrideConfirmed.accepted' => __('Confirm that you approve the exceptions listed above.'),
        ]);

        $this->exceptionApproval = [
            'administrator' => auth()->user()->id, 'at' => now()->toIso8601String(),
            'reason' => trim($this->overrideReason), 'warnings' => $this->visitWarnings,
        ];
        $this->reset('overrideReason', 'overrideConfirmed');
        $this->saveDraft();
    }

    public function updatedBookingAction(): void
    {
        $this->reset('approvalMethod', 'approvalNotes', 'approvalConfirmed', 'depositReceived', 'replyBy');
        $this->resetValidation();
    }

    public function issueBooking(IssueAssistedBooking $issue): void
    {
        abort_unless($this->booking && $this->step === 'visit' && $this->draftId && ! $this->draftConflict, 403);
        if ($this->quoteUnavailable) {
            return;
        }
        $start = $this->proposedStart;
        if (! $start || $this->visitConflicts || $this->travelFee === null || $this->visitWarnings !== $this->shownWarnings
            || ($this->visitWarnings && ($this->exceptionApproval['warnings'] ?? []) !== $this->visitWarnings)) {
            $this->reset('bookingAction');
            $this->updatedBookingAction();
            throw ValidationException::withMessages(['exceptions' => $this->visitConflicts
                ? __('Choose an available time before continuing.')
                : __('Review the visit and approve any outstanding exceptions before continuing.')]);
        }

        $this->validate(['bookingAction' => ['required', Rule::in(array_keys(IssueAssistedBooking::OPTIONS))]], [
            'bookingAction.required' => __('Choose how to proceed with this visit.'),
        ]);
        $deadline = null;
        if ($this->bookingAction === 'offer') {
            $this->validate(['replyBy' => ['nullable', 'date_format:Y-m-d\TH:i']]);
            $deadline = $this->replyBy ? CarbonImmutable::parse($this->replyBy, BookingSchedule::ZONE) : BookingManagement::deadline($start);
        } else {
            $this->validate([
                'approvalMethod' => ['required', Rule::in(array_keys(QuoteLifecycle::APPROVAL_METHODS))],
                'approvalNotes' => ['required_if:approvalMethod,other', 'string', 'max:1000'],
                'approvalConfirmed' => ['accepted'],
                'depositReceived' => ['accepted_if:bookingAction,cash,payid'],
            ], [
                'approvalMethod.required' => __('Choose how the customer approved the visit.'),
                'approvalNotes.required_if' => __('Describe how the customer approved the visit.'),
                'approvalConfirmed.accepted' => __('Confirm that the customer agreed to this visit and price.'),
                'depositReceived.accepted_if' => __('Confirm you have received the $20 deposit.'),
            ]);
        }

        try {
            $booking = $issue($this->draftId, $this->draftRevision, $this->accountId, $this->visitWarnings,
                $this->bookingAction, $this->approvalMethod, trim($this->approvalNotes), $deadline);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
            throw ValidationException::withMessages(['submission' => __('We couldn’t finish creating the booking. Check Bookings and My drafts before trying again.')]);
        }

        session()->flash('booking.managed', match ($this->bookingAction) {
            'offer' => __('Visit reserved. Approval email queued for :email.', ['email' => $this->details->email]),
            'link' => __('Deposit link queued for :email. The visit will be confirmed once payment is received.', ['email' => $this->details->email]),
            default => __('Visit confirmed. The $20 deposit has been recorded.'),
        });
        $this->redirectRoute('administration.bookings.show', $booking);
    }
}
