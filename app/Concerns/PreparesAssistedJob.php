<?php

namespace App\Concerns;

use App\Actions\BookingTravelDistance;
use App\Models\BookingRequest;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\WithFileUploads;

trait PreparesAssistedJob
{
    use HandlesJobDetails {
        updatedManualAddress as private formatManualAddress;
        updatedPhotos as private validateJobPhotos;
        removeLink as private removeProductLink;
        addLink as private addProductLink;
    }
    use WithFileUploads;

    private const JOB_FIELDS = ['services', 'description', 'productLinks', 'manualAddress', 'suburb', 'postcode'];

    #[Locked]
    public bool $jobStarted = false;

    /** @var list<string> */
    #[Locked]
    public array $draftPhotos = [];

    #[Locked]
    public ?int $metres = null;

    #[Locked]
    public ?string $pricedAddress = null;

    protected function canEditJob(): bool
    {
        return ! $this->quoteReference && $this->step === 'job' && ! $this->draftConflict;
    }

    protected function offersSuggestions(): bool
    {
        return $this->canEditJob() && filled(config('services.google.places_key'));
    }

    public function updatedManualAddress(): void
    {
        $this->formatManualAddress();
        $this->saveDraft();
    }

    public function addLink(): void
    {
        abort_unless($this->canEditJob(), 403);
        $this->addProductLink();
        $this->saveDraft();
    }

    public function removeLink(int $index): void
    {
        abort_unless($this->canEditJob(), 403);
        $this->removeProductLink($index);
        $this->saveDraft();
    }

    /** @return array<string, list<string>> */
    protected function rules(): array
    {
        return $this->jobRules();
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return $this->jobMessages();
    }

    public function updatedPhotos(): void
    {
        abort_unless($this->canEditJob() && $this->draftId, 403);
        $this->validateJobPhotos();
        if (count($this->draftPhotos) + count($this->photos) > 10) {
            throw ValidationException::withMessages(['photos' => __('Choose up to 10 photos.')]);
        }

        $paths = [];
        $previous = $this->draftPhotos;
        $saved = false;
        try {
            foreach ($this->photos as $photo) {
                $paths[] = $this->storeJobPhoto('drafts/'.$this->draftId, $photo);
            }
            $this->draftPhotos = [...$previous, ...$paths];
            $this->saveDraft();
            $saved = ! $this->draftConflict;
        } finally {
            if (! $saved) {
                $this->draftPhotos = $previous;
                rescue(fn () => Storage::disk()->delete($paths));
            }
        }

        $this->reset('photos');
    }

    public function removeDraftPhoto(int $index): void
    {
        abort_unless($this->canEditJob() && isset($this->draftPhotos[$index]), 403);
        $path = $this->draftPhotos[$index];
        abort_unless(dirname($path) === 'drafts/'.$this->draftId, 403);
        array_splice($this->draftPhotos, $index, 1);
        $this->saveDraft();
        if (! $this->draftConflict) {
            Storage::disk()->delete($path);
            $this->resetValidation('photos');
        }
    }

    public function editJob(): void
    {
        $steps = $this->booking ? ['selected', 'schedule', 'visit', 'adjust'] : ['selected', 'pricing', 'review'];
        abort_unless($this->draftId && in_array($this->step, $steps, true), 403);
        $this->jobStarted = true;
        $this->showAssistedStep('job');
    }

    private function checkJob(BookingTravelDistance $distance): void
    {
        $this->validate($this->jobRules(), $this->jobMessages());
        if ($this->photos) {
            $this->updatedPhotos();
        }

        if ($this->pricedAddress !== $this->visitAddress()) {
            $this->metres = $this->jobDistance($distance);
            $this->pricedAddress = $this->visitAddress();
            if ($this->booking) {
                $this->travelFee = BookingRequest::travelFeeFor($this->metres);
                $this->outsideArea = $this->metres !== null && $this->travelFee === null;
                $this->travel = (string) $this->travelFee;
            } else {
                $this->travel = (string) BookingRequest::travelFeeFor($this->metres);
            }
        }
    }

    private function showAssistedStep(string $step): void
    {
        $this->resetValidation();
        $this->reset('delivery');
        if ($this->booking) {
            $this->reset('exceptionApproval', 'overrideReason', 'overrideConfirmed', 'shownWarnings', 'bookingAction');
            $this->updatedBookingAction();
        }
        if ($step !== 'review') {
            $this->estimate = null;
        }
        $this->step = $step;
        $this->saveDraft();
        $this->js("document.getElementById('assisted-step')?.focus()");
    }
}
