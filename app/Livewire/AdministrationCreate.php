<?php

namespace App\Livewire;

use App\Actions\CustomerSearch;
use App\Concerns\PreparesAssistedBooking;
use App\Concerns\PreparesAssistedJob;
use App\Concerns\PreparesAssistedQuote;
use App\Livewire\Forms\AssistedDetails;
use App\Models\AssistedDraft;
use App\Models\QuoteRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * @phpstan-import-type MatchResult from CustomerSearch
 *
 * @property-read array<string, CarbonImmutable> $visitDays
 * @property-read array<string, array<string, CarbonImmutable>> $dailySlots
 * @property-read array<string, CarbonImmutable> $startTimes
 * @property-read QuoteRequest|null $sourceQuote
 * @property-read bool $quoteUnavailable
 * @property-read CarbonImmutable|null $proposedStart
 * @property-read list<string> $visitWarnings
 * @property-read list<string> $visitConflicts
 */
#[Layout('components.administration-layout')]
class AdministrationCreate extends Component
{
    use PreparesAssistedBooking, PreparesAssistedJob, PreparesAssistedQuote;

    private const PAGE_SIZE = 10;

    #[Locked]
    public bool $booking;

    #[Locked, Url(as: 'draft')]
    public ?string $draftId = null;

    /** @var non-negative-int */
    #[Locked]
    public int $draftRevision = 0;

    #[Locked]
    public bool $draftConflict = false;

    public string $search = '';

    #[Locked]
    public string $term = '';

    /** @var list<MatchResult> */
    #[Locked]
    public array $matches = [];

    #[Locked]
    public int $page = 1;

    #[Locked]
    public int $total = 0;

    #[Locked]
    public string $step = 'search';

    public AssistedDetails $details;

    /** @var list<string> */
    #[Locked]
    public array $addresses = [];

    #[Locked]
    public ?int $accountId = null;

    public function boot(): void
    {
        $user = auth()->user();
        abort_unless($user?->hasVerifiedEmail() && $user->can('access administration'), 403);
    }

    public function mount(CustomerSearch $customers, bool $booking = false): void
    {
        $this->booking = $booking;
        if ($this->draftId === null) {
            if ($booking && request()->has('quote')) {
                $this->startFromQuote(request()->string('quote')->toString());
            }

            return;
        }

        abort_unless(Str::isUuid($this->draftId), 404);
        $draft = AssistedDraft::activeFor(auth()->user()->id, $this->booking)->findOrFail($this->draftId);
        $payload = $draft->payload;
        $this->draftRevision = $draft->revision;
        $this->details->fill($payload['details']);
        $this->addresses = $payload['addresses'];
        $this->address = $payload['address'];
        $this->step = $payload['step'];
        $key = $booking ? 'visit' : 'quote';
        if (isset($payload[$key])) {
            $this->jobStarted = true;
            $this->fill(Arr::only($payload[$key], $booking ? self::VISIT_FIELDS : self::QUOTE_FIELDS));
            $this->draftPhotos = $payload['photos'] ?? [];
        }
        if ($this->quoteReference) {
            $this->accountId = $this->sourceQuote?->user_id;
        } elseif (! in_array($this->step, ['search', 'details'], true)) {
            $this->accountId = $customers->verifiedAccount($payload['details'])?->id;
        }
        if ($this->step === 'schedule' && ! $this->quoteUnavailable) {
            $this->clearUnavailableSelection();
        }
    }

    public function updating(string $property): void
    {
        $field = Str::before($property, '.');
        if (in_array($field, ['visitDate', 'startTime'], true)) {
            abort_unless($this->booking && in_array($this->step, ['schedule', 'adjust'], true), 403);
        } elseif ($field === 'needsHelp') {
            abort_unless($this->booking && $this->step === 'schedule' && ! $this->quoteReference, 403);
        } elseif (in_array($field, ['bookingAction', 'approvalMethod', 'approvalNotes', 'approvalConfirmed', 'depositReceived', 'replyBy'], true)) {
            abort_unless($this->booking && $this->step === 'visit', 403);
        } elseif (in_array($field, ['overrideReason', 'overrideConfirmed'], true)) {
            abort_unless($this->booking && $this->step === 'visit' && ! $this->exceptionApproval, 403);
        } elseif ($field === 'accessNotes') {
            abort_unless($this->booking && $this->step === 'job', 403);
        } elseif (in_array($field, [...self::JOB_FIELDS, 'photos'], true)) {
            abort_unless($this->canEditJob(), 403);
        } elseif (in_array($field, self::PRICE_FIELDS, true)) {
            abort_unless((! $this->booking && $this->step === 'pricing')
                || ($this->booking && $this->step === 'adjust' && ! $this->quoteReference && $field !== 'message'), 403);
        } elseif ($field === 'address') {
            abort_unless($this->canEditJob() || ($this->step === 'details' && ! $this->jobStarted), 403);
        } elseif ($field === 'details') {
            abort_unless($this->step === 'details', 403);
        }
    }

    public function updated(string $property): void
    {
        if ($this->step === 'schedule') {
            if (in_array($property, ['visitDate', 'needsHelp'], true)) {
                $this->startTime = null;
            }
            $this->resetValidation();
            $this->saveDraft();
        } elseif ($this->step === 'details' && (str_starts_with($property, 'details.') || $property === 'address')) {
            $this->saveDraft();
        } elseif (in_array($this->step, ['job', 'pricing', 'adjust'], true)
            && ! in_array(Str::before($property, '.'), ['photos', 'manualAddress', 'customLabour'], true)) {
            $this->saveDraft();
        }
    }

    private function saveDraft(): void
    {
        if ($this->draftConflict || $this->quoteUnavailable || (! $this->jobStarted && $this->address !== '' && ! in_array($this->address, $this->addresses, true))) {
            return;
        }

        $details = $this->details->all();
        if (! $this->draftId && ! array_filter($details, filled(...))) {
            return;
        }

        DB::transaction(function () use ($details): void {
            if ($this->draftId) {
                $draft = AssistedDraft::activeFor(auth()->user()->id, $this->booking)->lockForUpdate()->find($this->draftId);
                if (! $draft || $draft->revision !== $this->draftRevision) {
                    $this->draftConflict = true;

                    return;
                }
            } else {
                $draft = new AssistedDraft;
                $draft->administrator()->associate(auth()->user());
                $draft->booking = $this->booking;
            }

            $saved = $draft->payload ?? [];
            $payload = [
                ...$saved,
                'step' => $this->step, 'details' => $details,
                'addresses' => $this->addresses, 'address' => $this->address,
            ];
            if ($this->jobStarted) {
                $payload[$this->booking ? 'visit' : 'quote'] = $this->only($this->booking ? self::VISIT_FIELDS : self::QUOTE_FIELDS);
                $payload['photos'] = $this->draftPhotos;
                if (! $this->booking && $this->draftPhotos) {
                    $payload['quote']['photoUploadedAt'] = $draft->quotePhotoUploadTimes($this->draftPhotos);
                }
            }
            if ($saved === $payload) {
                return;
            }

            $draft->payload = $payload;
            $draft->revision = $this->draftRevision + 1;
            $draft->save();
            $this->draftId = $draft->id;
            $this->draftRevision = $draft->revision;
        });
    }

    public function finishLater(): void
    {
        if (! $this->draftConflict) {
            $this->redirectRoute($this->booking ? 'administration.bookings' : 'administration.quotes');
        }
    }

    public function searchCustomers(CustomerSearch $customers): void
    {
        $this->search = Str::squish($this->search);
        $this->validate(['search' => ['required', 'string', 'max:255']], [
            'search.required' => __('Enter a name, email address or mobile number.'),
        ]);
        $this->term = $this->search;
        $this->page = 1;
        $this->loadMatches($customers);
    }

    public function changePage(int $direction, CustomerSearch $customers): void
    {
        abort_unless(in_array($direction, [-1, 1], true), 422);
        $this->page += $direction;
        $this->loadMatches($customers);
    }

    private function loadMatches(CustomerSearch $customers): void
    {
        $results = $customers->search($this->term);
        $this->total = count($results);
        $this->page = max(1, min($this->page, (int) ceil($this->total / self::PAGE_SIZE)));
        $this->matches = array_slice($results, ($this->page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
    }

    public function selectCustomer(int $index, CustomerSearch $customers): void
    {
        abort_unless(isset($this->matches[$index]), 422);
        $customer = $this->matches[$index];
        $this->enterManually();
        $this->details->fill($customer['details']);
        $this->addresses = $customers->addresses($customer);
        $this->address = $this->addresses[0] ?? '';
        $this->saveDraft();
    }

    public function enterManually(): void
    {
        abort_if($this->jobStarted, 403);
        $this->resetValidation();
        $this->details->reset();
        $this->reset('addresses', 'address', 'accountId');
        $this->step = 'details';
    }

    public function changeCustomer(): void
    {
        $this->enterManually();
        $this->step = 'search';
    }

    public function useCustomer(CustomerSearch $customers): void
    {
        abort_unless($this->step === 'details', 403);
        $this->details->firstName = Str::squish($this->details->firstName);
        $this->details->lastName = Str::squish($this->details->lastName);
        $this->details->email = trim($this->details->email);
        $contact = $this->details->validate();
        if (! $this->jobStarted) {
            $this->validate(['address' => ['nullable', Rule::in($this->addresses)]]);
        }
        $this->accountId = $customers->verifiedAccount($contact)?->id;
        $this->step = $this->jobStarted ? 'job' : 'selected';
        $this->saveDraft();
    }

    public function editCustomer(): void
    {
        abort_unless(! $this->quoteReference && in_array($this->step, ['selected', 'job', 'review'], true), 403);
        $this->resetValidation();
        $this->reset('estimate', 'delivery');
        $this->accountId = null;
        $this->step = 'details';
    }

    public function render(): View
    {
        $heading = $this->booking ? __('Create a booking') : __('Create a quote');
        if ($this->step === 'visit' && ! $this->draftConflict && ! $this->quoteUnavailable) {
            $this->shownWarnings = $this->visitWarnings;
            if (! $this->proposedStart || $this->visitConflicts || $this->shownWarnings !== ($this->exceptionApproval['warnings'] ?? [])) {
                $this->exceptionApproval = null;
            }
        }

        return view('livewire.administration-create', [
            'heading' => $heading,
            'lastPage' => (int) ceil($this->total / self::PAGE_SIZE),
        ])->title($heading.' | We Build It');
    }
}
