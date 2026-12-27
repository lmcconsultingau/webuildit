<?php

namespace App\Models;

use App\Actions\BookingAccess;
use App\Actions\QuoteAccess;
use Database\Factories\EnquiryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * @property list<array{from:string,text:string,date:string,links:list<string>,photos:list<string>}>|null $conversation
 */
#[Fillable(['reference', 'user_id', 'details', 'related_reference', 'subject', 'message'])]
class Enquiry extends Model
{
    /** @use HasFactory<EnquiryFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::updating(function (self $enquiry): void {
            if ($enquiry->isDirty('stage')) {
                $enquiry->waiting_since = in_array($enquiry->stage, [EnquiryStage::AwaitingUs, EnquiryStage::AwaitingCustomer], true)
                    ? now() : null;
            }
        });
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
    public function pendingChange(): BelongsTo
    {
        return $this->belongsTo(BookingRequest::class);
    }

    public function customerReference(): string
    {
        return sprintf('WBI-E-%05d', $this->id);
    }

    public function accessUrl(): string
    {
        return URL::temporarySignedRoute('enquiries.access', $this->stage === EnquiryStage::Verification
            ? $this->deadline_at : now()->addHours(24), ['reference' => $this->reference]);
    }

    public function canReply(): bool
    {
        return match ($this->stage) {
            EnquiryStage::AwaitingUs, EnquiryStage::AwaitingCustomer => true,
            EnquiryStage::Resolved => $this->resolved_at?->addDays(30)->isFuture() ?? false,
            default => false,
        };
    }

    public function canReplyAsBusiness(): bool
    {
        return $this->pending_change_id === null && in_array($this->stage, [
            EnquiryStage::AwaitingUs, EnquiryStage::AwaitingCustomer,
        ], true);
    }

    public function canMarkAsSpam(): bool
    {
        return $this->pending_change_id === null && in_array($this->stage, [
            EnquiryStage::AwaitingUs, EnquiryStage::AwaitingCustomer, EnquiryStage::Resolved,
        ], true);
    }

    public function canRestoreFromSpam(): bool
    {
        return $this->pending_change_id === null && $this->stage === EnquiryStage::Spam;
    }

    public function managementVersion(): string
    {
        return hash('sha256', serialize(Arr::only($this->getRawOriginal(), [
            'reference', 'stage', 'details', 'subject', 'message', 'conversation', 'pending_change_id', 'resolved_at',
        ])));
    }

    public function relatedRecord(): BookingRequest|QuoteRequest|null
    {
        $reference = strtoupper((string) $this->related_reference);
        if (! preg_match('/^WBI-(Q-)?([0-9]{5,18})$/D', $reference, $matches)) {
            return null;
        }

        $query = $matches[1] === 'Q-' ? QuoteRequest::query() : BookingRequest::query();
        $record = $query->find((int) $matches[2]);

        return $record?->customerReference() === $reference ? $record : null;
    }

    public function relatedReferenceLabel(): string
    {
        $record = $this->relatedRecord();

        return match (true) {
            $record instanceof QuoteRequest => __('Quote reference'),
            $record instanceof BookingRequest => __('Booking reference'),
            default => __('Unmatched reference'),
        };
    }

    public function relatedUrl(): ?string
    {
        $record = $this->relatedRecord();
        if ($record instanceof QuoteRequest && QuoteAccess::allowed($record)) {
            return route('quotes.show', $record->reference);
        }

        if ($record instanceof BookingRequest && (BookingAccess::allowed($record)
            || session()->hasAny(['booking.checkout.'.$record->reference, 'booking.result.'.$record->reference]))) {
            return route('booking', ['reference' => $record->reference]);
        }

        return null;
    }

    /** @param list<string> $links
     * @param  list<string>  $photos
     */
    public function appendMessage(string $from, string $text, array $links = [], array $photos = []): void
    {
        $this->conversation = [...($this->exists ? $this->messages() : []), [
            'from' => $from, 'text' => $text, 'date' => now()->toIso8601String(),
            'links' => array_values(array_filter($links, 'filled')), 'photos' => $photos,
        ]];
        if ($photos && ! $this->prune_photos_at) {
            $this->prune_photos_at = now()->addDays(90);
        }
    }

    /** @return list<array{from:string,text:string,date:string,links:list<string>,photos:list<string>}> */
    public function messages(): array
    {
        return $this->conversation ?? [[
            'from' => 'customer', 'text' => $this->message, 'date' => $this->created_at->toIso8601String(),
            'links' => [], 'photos' => [],
        ]];
    }

    /**
     * @return array{details:'encrypted:array',related_reference:'encrypted',subject:'encrypted',message:'encrypted',
     *     conversation:'encrypted:array',stage:EnquiryStage::class,unread:'boolean',verified_at:'immutable_datetime',
     *     waiting_since:'immutable_datetime',deadline_at:'immutable_datetime',remind_at:'immutable_datetime',resolved_at:'immutable_datetime',
     *     prune_photos_at:'immutable_datetime'}
     */
    protected function casts(): array
    {
        return [
            'details' => 'encrypted:array',
            'related_reference' => 'encrypted',
            'subject' => 'encrypted',
            'message' => 'encrypted',
            'conversation' => 'encrypted:array',
            'stage' => EnquiryStage::class,
            'unread' => 'boolean',
            'verified_at' => 'immutable_datetime',
            'waiting_since' => 'immutable_datetime',
            'deadline_at' => 'immutable_datetime',
            'remind_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'prune_photos_at' => 'immutable_datetime',
        ];
    }
}
