<?php

namespace App\Livewire;

use App\Models\Enquiry;
use App\Models\EnquiryStage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

#[Layout('components.administration-layout')]
#[Title('Enquiries | We Build It')]
class AdministrationEnquiries extends Component
{
    use WithoutUrlPagination, WithPagination;

    private const TABS = [
        'attention' => 'Needs attention',
        'waiting' => 'Waiting on customer',
        'resolved' => 'Resolved',
    ];

    private const STAGES = [
        'attention' => EnquiryStage::AwaitingUs,
        'waiting' => EnquiryStage::AwaitingCustomer,
        'resolved' => EnquiryStage::Resolved,
    ];

    private const PER_PAGE = 10;

    public string $tab = 'attention';

    public string $filter = '';

    public string $sort = 'default';

    public string $search = '';

    #[Locked]
    public string $term = '';

    /** @var list<int> */
    #[Locked]
    public array $matches = [];

    public function boot(): void
    {
        $user = auth()->user();
        abort_unless($user?->hasVerifiedEmail() && $user->can('access administration'), 403);
    }

    public function mount(): void
    {
        foreach (self::STAGES as $tab => $stage) {
            if (Enquiry::whereNull('pending_change_id')->where('stage', $stage)->exists()) {
                $this->tab = $tab;

                return;
            }
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['tab', 'filter'], true)) {
            $this->reset('sort');
        }
        if (in_array($property, ['tab', 'filter', 'sort'], true)) {
            $this->resetPage();
        }
    }

    public function searchEnquiries(): void
    {
        $this->validate(['search' => ['nullable', 'string', 'max:255']]);
        $term = Str::squish($this->search);
        if ($term === '') {
            $this->clearSearch();

            return;
        }

        $this->term = $term;
        $this->reset('matches', 'sort');
        $this->resetPage();

        $phone = preg_match('/^[+\\d ()-]+$/', $term) ? preg_replace('/\\D/', '', $term) : '';
        $reference = preg_match('/^WBI[- ]?([QE])?[- ]?(\\d+)$/i', $term, $parts)
            ? 'WBI-'.($parts[1] ? strtoupper($parts[1]).'-' : '').sprintf('%05d', $parts[2]) : null;
        $enquiries = Enquiry::whereNull('pending_change_id')
            ->select(['id', 'details', 'related_reference', 'subject', 'message', 'conversation', 'created_at']);
        foreach ($enquiries->lazyById(100) as $enquiry) {
            $details = $enquiry->details;
            $mobile = Str::of($details['mobile'] ?? '')->replaceMatches('/\\D/', '');
            $related = (string) $enquiry->related_reference;
            if (($reference && in_array($reference, [$enquiry->customerReference(), strtoupper($related)], true))
                || Str::contains($enquiry->customerReference(), $term, true)
                || Str::contains($related, $term, true)
                || Str::contains($enquiry->customerName(), $term, true)
                || Str::contains($details['email'], $term, true)
                || ($phone && ($mobile->contains($phone) || $mobile->replaceStart('614', '04')->contains($phone)))
                || Str::contains($enquiry->subject, $term, true)
                || collect($enquiry->messages())->contains(fn (array $entry): bool => Str::contains(Str::squish($entry['text']), $term, true))) {
                $this->matches[] = $enquiry->id;
            }
        }
    }

    public function clearSearch(): void
    {
        $this->reset('search', 'term', 'matches', 'sort');
        $this->resetValidation('search');
        $this->resetPage();
    }

    /** @return Builder<Enquiry> */
    private function enquiries(): Builder
    {
        $query = Enquiry::whereNull('pending_change_id');
        match ($this->filter) {
            'spam' => $query->where('stage', EnquiryStage::Spam),
            'verification' => $query->where('stage', EnquiryStage::Verification),
            '' => $this->term === '' ? $query->where('stage', self::STAGES[$this->tab] ?? abort(422))
                : $query->whereIn('stage', array_values(self::STAGES)),
            default => abort(422),
        };

        return $this->term === '' ? $query : $query->whereKey($this->matches);
    }

    /** @return LengthAwarePaginator<int, Enquiry> */
    private function results(string $sort): LengthAwarePaginator
    {
        $query = $this->enquiries();
        if ($sort === 'name') {
            $names = (clone $query)->select('id', 'details')->lazyById(100)
                ->mapWithKeys(fn (Enquiry $enquiry): array => [$enquiry->id => $enquiry->customerName()])
                ->collect()->sort(SORT_NATURAL | SORT_FLAG_CASE);
            $page = $this->getPage();
            $ids = $names->forPage($page, self::PER_PAGE)->keys()->all();
            $position = array_flip($ids);
            $rows = $query->whereKey($ids)->get()->sortBy(fn (Enquiry $enquiry): int => $position[$enquiry->id])->values();

            return new LengthAwarePaginator($rows, $names->count(), self::PER_PAGE, $page);
        }

        match ($sort) {
            'attention', 'waiting' => $query->orderByRaw('coalesce(waiting_since, verified_at, created_at)'),
            'resolved' => $query->orderByRaw('coalesce(resolved_at, updated_at) desc'),
            'activity' => $query->latest('updated_at'),
            'newest' => $query->latest(),
            'oldest' => $query->oldest(),
            default => abort(422),
        };

        return $query->orderBy('id', in_array($sort, ['attention', 'waiting', 'oldest'], true) ? 'asc' : 'desc')
            ->paginate(self::PER_PAGE);
    }

    public function render(): View
    {
        $default = $this->term !== '' || $this->filter !== '' ? 'newest' : $this->tab;

        return view('livewire.administration-enquiries', [
            'tabs' => self::TABS,
            'defaultSort' => $default,
            'enquiries' => $this->results($this->sort === 'default' ? $default : $this->sort),
        ]);
    }
}
