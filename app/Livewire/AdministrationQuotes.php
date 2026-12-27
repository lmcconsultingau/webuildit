<?php

namespace App\Livewire;

use App\Models\AssistedDraft;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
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
#[Title('Quotes | We Build It')]
class AdministrationQuotes extends Component
{
    use WithoutUrlPagination, WithPagination;

    private const TABS = [
        'attention' => 'Needs attention', 'waiting' => 'Waiting on customer',
        'accepted' => 'Accepted', 'history' => 'History',
    ];

    private const PER_PAGE = 10;

    public string $tab = 'attention';

    public string $filter = '';

    public string $search = '';

    #[Locked]
    public string $term = '';

    /** @var list<int> */
    #[Locked]
    public array $matches = [];

    public string $sort = 'default';

    public function boot(): void
    {
        $user = auth()->user();
        abort_unless($user?->hasVerifiedEmail() && $user->can('access administration'), 403);
    }

    public function mount(): void
    {
        foreach (array_keys(self::TABS) as $tab) {
            if ($this->quotesForTab($tab)->exists()) {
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

    public function searchQuotes(): void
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

        if (preg_match('/^WBI[- ]?Q[- ]?(\d+)$/i', $term, $reference)) {
            $this->matches = [(int) $reference[1]];

            return;
        }

        $phone = preg_match('/^[+\d ()-]+$/', $term) ? preg_replace('/\D/', '', $term) : '';
        foreach (QuoteRequest::select(['id', 'details', 'job'])->lazyById(100) as $quote) {
            $details = $quote->details;
            $number = Str::of($details['mobile'] ?? '')->replaceMatches('/\D/', '');
            if (Str::contains($quote->customerReference(), $term, true)
                || Str::contains($quote->customerName(), $term, true)
                || Str::contains($details['email'] ?? '', $term, true)
                || ($phone && ($number->contains($phone) || $number->replaceStart('614', '04')->contains($phone)))
                || Str::contains($quote->job['address'], $term, true)) {
                $this->matches[] = $quote->id;
            }
        }
    }

    public function clearSearch(): void
    {
        $this->reset('search', 'term', 'matches', 'sort');
        $this->resetValidation('search');
        $this->resetPage();
    }

    /** @return Builder<QuoteRequest> */
    private function quotesForTab(string $tab): Builder
    {
        $query = QuoteRequest::query();

        return match ($tab) {
            'attention' => $query->needsAttention(),
            'waiting', 'accepted' => $query->whereIn('stage', $tab === 'waiting'
                ? [QuoteStage::Provided, QuoteStage::Response]
                : [QuoteStage::Accepted, QuoteStage::AwaitingDeposit, QuoteStage::Processing])
                ->whereNull('unanswered_since')->whereNot(fn (Builder $closed) => $closed->closed()),
            'history' => $query->closed()->whereNot(fn (Builder $attention) => $attention->needsAttention()),
            default => abort(422),
        };
    }

    /** @return Builder<QuoteRequest> */
    private function quotes(): Builder
    {
        $query = match ($this->filter) {
            'verification' => QuoteRequest::where('stage', QuoteStage::Verification),
            'spam' => QuoteRequest::where('stage', QuoteStage::Spam),
            '' => $this->term === '' ? $this->quotesForTab($this->tab)
                : QuoteRequest::whereNotIn('stage', [QuoteStage::Verification, QuoteStage::Spam]),
            default => abort(422),
        };

        return $this->term === '' ? $query : $query->whereKey($this->matches);
    }

    /** @return LengthAwarePaginator<int, QuoteRequest> */
    private function results(string $sort): LengthAwarePaginator
    {
        $query = $this->quotes()->select(['id', 'stage', 'details', 'job', 'minutes', 'labour', 'travel_fee', 'created_at',
            'updated_at', 'expires_at', 'booking_request_id', 'unanswered_since', 'versions', 'assistance'])->with('booking:id,status,stage,payment_due_at,job');

        if ($sort === 'name') {
            $names = (clone $query)->without('booking')->select('id', 'details')->lazyById(100)
                ->mapWithKeys(fn (QuoteRequest $quote): array => [$quote->id => $quote->customerName()])
                ->collect()->sort(SORT_NATURAL | SORT_FLAG_CASE);
            $page = $this->getPage();
            $ids = $names->forPage($page, self::PER_PAGE)->keys()->all();
            $position = array_flip($ids);
            $rows = $query->whereKey($ids)->get()->sortBy(fn (QuoteRequest $quote): int => $position[$quote->id])->values();

            return new LengthAwarePaginator($rows, $names->count(), self::PER_PAGE, $page);
        }

        match ($sort) {
            'attention' => $query->orderByRaw('coalesce(unanswered_since, stage_changed_at, verified_at, created_at)'),
            'waiting', 'accepted' => $query->orderByRaw('coalesce(stage_changed_at, updated_at, created_at)'),
            'history' => $query->orderByRaw('case when stage in (?, ?, ?, ?) and expires_at <= ?
                and not exists (select 1 from booking_requests where id = quote_requests.booking_request_id and status = ?)
                then expires_at else coalesce(stage_changed_at, updated_at, created_at) end desc',
                [QuoteStage::Expired->value, QuoteStage::Response->value, QuoteStage::Provided->value, QuoteStage::Accepted->value, now(), 'paid']),
            'activity' => $query->latest('updated_at'),
            'newest' => $query->latest(),
            'oldest' => $query->oldest(),
            default => abort(422),
        };

        return $query->orderBy('id', in_array($sort, ['history', 'activity', 'newest'], true) ? 'desc' : 'asc')
            ->paginate(self::PER_PAGE);
    }

    public function render(): View
    {
        $default = $this->term !== '' || $this->filter !== '' ? 'newest' : $this->tab;

        return view('livewire.administration-quotes', [
            'drafts' => AssistedDraft::activeFor(auth()->user()->id, false)->latest('updated_at')->orderByDesc('id')->paginate(5, pageName: 'draftPage'),
            'tabs' => self::TABS,
            'defaultSort' => $default,
            'quotes' => $this->results($this->sort === 'default' ? $default : $this->sort),
        ]);
    }
}
