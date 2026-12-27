<?php

namespace App\Models;

use Database\Factories\QuoteRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * @phpstan-type Estimate array{date: string, job: array<string, mixed>, minutes: int, labour?: int, travel: int, total: int, note: string}
 * @phpstan-type Assistance array{administrator:int,name:string,date:string,version:int,action:string,method:string,notes:string}
 *
 * @property list<Estimate>|null $versions
 * @property list<Assistance>|null $assistance
 */
#[Fillable(['reference', 'user_id', 'details', 'job'])]
#[Hidden(['assistance'])]
class QuoteRequest extends Model
{
    /** @use HasFactory<QuoteRequestFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::updating(function (self $quote): void {
            if ($quote->isDirty('stage')) {
                $quote->stage_changed_at = now();
                if ($quote->stage !== QuoteStage::Accepted) {
                    $quote->unanswered_since = null;
                }
            }
        });
    }

    /** @param Builder<self> $query */
    #[Scope]
    protected function expired(Builder $query): void
    {
        $query->whereIn('stage', [QuoteStage::Response, QuoteStage::Provided, QuoteStage::Accepted])
            ->whereNotNull('expires_at')->where('expires_at', '<=', now())
            ->whereDoesntHave('booking', fn (Builder $booking) => $booking->where('status', 'paid')
                ->orWhereIn('stage', [BookingStage::AwaitingReview, BookingStage::AwaitingCustomerResponse])
                ->orWhere(fn (Builder $pending) => $pending->where('status', 'pending')->where('payment_due_at', '>', now())));
    }

    /** @param Builder<self> $query */
    #[Scope]
    protected function closed(Builder $query): void
    {
        $query->whereIn('stage', QuoteStage::HISTORY)
            ->orWhereRelation('booking', 'status', 'paid')
            ->orWhere->expired();
    }

    /** @param Builder<self> $query */
    #[Scope]
    protected function needsAttention(Builder $query): void
    {
        $query->where('stage', QuoteStage::Review)
            ->orWhere(fn (Builder $questions) => $questions->whereIn('stage', QuoteStage::REPLY_STAGES)
                ->whereNotNull('unanswered_since')->whereNot(fn (Builder $expired) => $expired->expired()));
    }

    public function hasUnansweredQuestion(): bool
    {
        return $this->unanswered_since !== null && in_array($this->currentStage(), QuoteStage::REPLY_STAGES, true);
    }

    public function customerName(): string
    {
        $details = $this->details;

        return Str::squish($details['firstName'].' '.$details['lastName']);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<BookingRequest, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(BookingRequest::class, 'booking_request_id');
    }

    public function associateBooking(BookingRequest $booking): void
    {
        if ($this->booking_request_id && $this->booking_request_id !== $booking->id) {
            $previous = $this->booking()->where('status', 'requested')->lockForUpdate()->first();
            if ($previous && in_array($previous->stage, [BookingStage::Expired, BookingStage::AwaitingReview], true)) {
                $previous->stage = BookingStage::Expired;
                $previous->recordActivity(__('Offer replaced'), 'system', $booking->customerReference());
                $previous->saveOrFail();
            }
        }

        $this->booking()->associate($booking);
    }

    public function customerReference(): string
    {
        return sprintf('WBI-Q-%05d', $this->id);
    }

    public function serviceNames(): string
    {
        return self::serviceNamesFor($this->job['services']);
    }

    /** @param  list<string>  $services */
    public static function serviceNamesFor(array $services): string
    {
        return collect(['flatpack' => __('Flatpack assembly'), 'setup' => __('Product setup')])
            ->only($services)->join(' '.__('and').' ');
    }

    public function accessUrl(): string
    {
        $expires = $this->stage === QuoteStage::Verification ? $this->expires_at : now()->addHours(24);

        return URL::temporarySignedRoute('quotes.access', $expires, ['reference' => $this->reference]);
    }

    public function currentStage(): QuoteStage
    {
        if ($this->stage === QuoteStage::Accepted && $this->booking_request_id) {
            if ($this->booking?->stage === BookingStage::AwaitingReview && ! empty($this->booking->job['reviewReasons'])) {
                return QuoteStage::VisitReview;
            }
            if ($this->booking?->stage === BookingStage::AwaitingCustomerResponse) {
                return QuoteStage::AwaitingVisitApproval;
            }
            if ($this->booking?->status === 'paid') {
                return QuoteStage::Booked;
            }
            if ($this->booking?->status === 'pending' && $this->booking->payment_due_at?->isFuture()) {
                return $this->booking->stage === BookingStage::PaymentProcessing ? QuoteStage::Processing : QuoteStage::AwaitingDeposit;
            }
        }

        if (in_array($this->stage, [QuoteStage::Response, QuoteStage::Provided, QuoteStage::Accepted], true)
            && $this->expires_at?->lte(now())) {
            return QuoteStage::Expired;
        }

        return $this->stage;
    }

    public function labourPrice(): ?int
    {
        return $this->minutes === null ? null : ($this->labour ?? BookingRequest::labourFor($this->minutes));
    }

    public function total(): ?int
    {
        return $this->minutes === null || $this->travel_fee === null ? null : $this->labourPrice() + $this->travel_fee;
    }

    public function managementVersion(): string
    {
        return hash('sha256', serialize($this->getRawOriginal()));
    }

    public function version(): int
    {
        return count($this->versions ?? []);
    }

    public function recordAssistance(User $administrator, string $action, string $method, string $notes = ''): void
    {
        $this->assistance = [...($this->assistance ?? []), [
            'administrator' => $administrator->id,
            'name' => $administrator->name,
            'date' => now()->toIso8601String(),
            'version' => $this->version(),
            'action' => $action,
            'method' => $method,
            'notes' => trim($notes),
        ]];
    }

    /** @return list<Estimate> */
    public function previousEstimates(): array
    {
        $estimates = $this->versions ?? [];

        return $this->total() === null ? $estimates : array_slice($estimates, 0, -1);
    }

    /**
     * @return array{details: 'encrypted:array', job: 'encrypted:array', stage: QuoteStage::class,
     *     verified_at: 'immutable_datetime', expires_at: 'immutable_datetime', remind_at: 'immutable_datetime',
     *     stage_changed_at: 'immutable_datetime', unanswered_since: 'immutable_datetime',
     *     conversation: 'encrypted:array', versions: 'encrypted:array', feedback: 'encrypted:array', assistance: 'encrypted:array'}
     */
    protected function casts(): array
    {
        return [
            'details' => 'encrypted:array',
            'job' => 'encrypted:array',
            'stage' => QuoteStage::class,
            'stage_changed_at' => 'immutable_datetime',
            'unanswered_since' => 'immutable_datetime',
            'verified_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'remind_at' => 'immutable_datetime',
            'conversation' => 'encrypted:array',
            'versions' => 'encrypted:array',
            'feedback' => 'encrypted:array',
            'assistance' => 'encrypted:array',
        ];
    }
}
