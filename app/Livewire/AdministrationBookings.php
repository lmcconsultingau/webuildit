<?php

namespace App\Livewire;

use App\Models\AssistedDraft;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

#[Layout('components.administration-layout')]
#[Title('Bookings | We Build It')]
class AdministrationBookings extends Component
{
    use WithoutUrlPagination, WithPagination;

    private const TABS = [
        'attention' => 'Needs attention', 'today' => 'Today', 'upcoming' => 'Upcoming',
        'active' => 'Active', 'history' => 'History',
    ];

    public string $tab = 'today';

    #[Url]
    public string $attention = '';

    public string $search = '';

    #[Locked]
    public string $term = '';

    /** @var list<int> */
    #[Locked]
    public array $matches = [];

    public string $sort = 'default';

    public string $searchSort = 'default';

    public ?string $from = null;

    public ?string $until = null;

    public string $stage = '';

    public string $payment = '';

    public function boot(): void
    {
        $user = auth()->user();
        abort_unless($user?->hasVerifiedEmail() && $user->can('access administration'), 403);
    }

    public function mount(): void
    {
        if (! isset(BookingRequest::ATTENTION[$this->attention])) {
            $this->attention = '';
        }

        if ($this->attention !== '' || BookingRequest::needsAttention()->exists()) {
            $this->tab = 'attention';
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'tab') {
            $this->reset('attention', 'sort');
        }

        if (in_array($property, ['tab', 'attention', 'sort', 'searchSort', 'stage', 'payment', 'from', 'until'], true)) {
            $this->resetPage();
        }
    }

    public function searchBookings(): void
    {
        $this->validate(['search' => ['nullable', 'string', 'max:255']]);
        $term = Str::squish($this->search);
        if ($term === '') {
            $this->clearSearch();

            return;
        }

        $this->term = $term;
        $this->reset('matches');
        $this->resetPage();

        if (preg_match('/^WBI[- ]?(\d+)$/i', $this->term, $reference)) {
            $this->matches = [(int) $reference[1]];

            return;
        }

        $phone = preg_match('/^[+\d ()-]+$/', $this->term) ? Str::of($this->term)->replaceMatches('/\D/', '')->toString() : '';
        foreach (BookingRequest::select(['id', 'details', 'job'])->lazyById(100) as $booking) {
            $details = $booking->details;
            $number = Str::of($details['mobile'] ?? '')->replaceMatches('/\D/', '');
            if (Str::contains($booking->customerReference(), $this->term, true)
                || Str::contains(Str::squish($details['firstName'].' '.$details['lastName']), $this->term, true)
                || ($phone !== '' && ($number->contains($phone) || $number->replaceStart('614', '04')->contains($phone)))
                || Str::contains($booking->job['address'], $this->term, true)) {
                $this->matches[] = $booking->id;
            }
        }
    }

    public function clearSearch(): void
    {
        $this->reset('search', 'term', 'matches', 'searchSort');
        $this->resetValidation('search');
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('from', 'until', 'stage', 'payment', 'attention');
        $this->resetPage();
    }

    /** @return Builder<BookingRequest> */
    private function bookings(): Builder
    {
        $query = BookingRequest::query();
        $today = CarbonImmutable::today('Australia/Melbourne');
        $tomorrow = $today->addDay()->utc();
        if ($this->term !== '') {
            $query->whereKey($this->matches);
        } else {
            match ($this->tab) {
                'attention' => $query->needsAttention($this->attention),
                'today' => $query->whereIn('stage', BookingStage::VISITS)
                    ->where('starts_at', '>=', $today->utc())->where('starts_at', '<', $tomorrow),
                'upcoming' => $query->whereIn('stage', BookingStage::VISITS)
                    ->whereNot('stage', BookingStage::Completed)->where('starts_at', '>=', $tomorrow),
                'active' => $query->whereNotIn('stage', BookingStage::HISTORY),
                'history' => $query->whereIn('stage', BookingStage::HISTORY),
                default => abort(422),
            };
        }

        if ($this->stage !== '') {
            $query->where('stage', $this->stage);
        }
        if ($this->from && CarbonImmutable::hasFormat($this->from, 'Y-m-d')) {
            $query->where('starts_at', '>=', CarbonImmutable::parse($this->from, 'Australia/Melbourne')->utc());
        }
        if ($this->until && CarbonImmutable::hasFormat($this->until, 'Y-m-d')) {
            $query->where('starts_at', '<', CarbonImmutable::parse($this->until, 'Australia/Melbourne')->addDay()->utc());
        }

        match ($this->payment) {
            'pending' => $query->where('status', 'pending'),
            'deposit' => $query->where('status', 'paid')->whereNull('final_paid_at')->whereNull('refund_status')
                ->whereNot('stage', BookingStage::AwaitingFinalPayment),
            'balance' => $query->where('stage', BookingStage::AwaitingFinalPayment),
            'paid' => $query->whereNotNull('final_paid_at'),
            'refunded' => $query->where('refund_status', 'refunded'),
            default => null,
        };

        return $query;
    }

    public function render(): View
    {
        $query = $this->bookings();
        $default = $this->term !== '' ? 'newest' : match ($this->tab) {
            'attention' => 'waiting',
            'history' => 'finished',
            default => 'earliest',
        };
        $selection = $this->term !== '' ? $this->searchSort : $this->sort;
        $sort = $selection === 'default' ? $default : $selection;
        match ($sort) {
            'waiting' => $query->orderByRaw('case
                when refund_status is not null or stage = ? then updated_at
                when status = ? then coalesce(alerted_at, updated_at)
                else coalesce(change_requested_at, created_at) end', [BookingStage::AwaitingFinalPayment->value, 'pending']),
            'finished' => $query->orderByRaw('coalesce(final_paid_at, updated_at) desc'),
            'newest' => $query->latest(),
            'oldest' => $query->oldest(),
            default => $query->orderByRaw('starts_at is null')->orderBy('starts_at', $sort === 'latest' ? 'desc' : 'asc'),
        };

        return view('livewire.administration-bookings', [
            'drafts' => AssistedDraft::activeFor(auth()->user()->id, true)->latest('updated_at')->orderByDesc('id')->paginate(5, pageName: 'draftPage'),
            'tabs' => self::TABS,
            'defaultSort' => $default,
            'bookings' => $query->orderBy('id', in_array($sort, ['finished', 'newest', 'latest'], true) ? 'desc' : 'asc')
                ->paginate(10, ['id', 'details', 'job', 'stage', 'status', 'starts_at', 'minutes', 'labour',
                    'travel_fee', 'deposit_check_pending', 'refund_status', 'refund_amount', 'final_paid_at', 'final_labour_cents', 'final_paid_cents',
                    'work_finished_at', 'work_running_since', 'worked_seconds', 'extra_minutes']),
        ]);
    }
}
