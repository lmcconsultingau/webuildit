<?php

namespace App\Models;

use Database\Factories\AssistedDraftFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * @phpstan-type ExceptionApproval array{administrator:int,at:string,reason:string,warnings:list<string>}
 * @phpstan-type VisitData array{services:list<string>,description:string,productLinks:array<int,string>,manualAddress:bool,suburb:string,postcode:string,minutes:int,metres:?int,pricedAddress:?string,accessNotes:string,visitDate:?string,startTime:?string,needsHelp:bool,travelFee:?int,outsideArea:bool,quoteReference:?string,quoteVersion:int,quotedLabour:?int,manualVisit?:bool,customLabour?:bool,labour?:string,travel?:string,exceptionApproval?:?ExceptionApproval}
 * @phpstan-type QuoteData array{services:list<string>,description:string,productLinks:array<int,string>,manualAddress:bool,suburb:string,postcode:string,minutes:int,customLabour:bool,labour:string,travel:string,message:string,metres:?int,pricedAddress:?string,estimate:?array{minutes:int,labour:int,travel:int},photoUploadedAt?:array<string,int>}
 *
 * @property array{step:string,details:array{firstName:string,lastName:string,email:string,mobile:string},addresses:list<string>,address:string,photos?:list<string>,quote?:QuoteData,visit?:VisitData} $payload
 */
#[Hidden(['payload'])]
class AssistedDraft extends Model
{
    /** @use HasFactory<AssistedDraftFactory> */
    use HasFactory, HasUuids, Prunable;

    public const LIFETIME_DAYS = 30;

    /**
     * @param  list<string>  $paths
     * @return array<string, int>
     */
    public function quotePhotoUploadTimes(array $paths): array
    {
        $saved = $this->payload ?? [];
        $times = [];
        foreach ($paths as $path) {
            $file = basename($path);
            $times[$file] = $saved['quote']['photoUploadedAt'][$file]
                ?? (in_array($path, $saved['photos'] ?? [], true) ? Storage::disk()->lastModified($path) : now()->getTimestamp());
        }

        return $times;
    }

    /** @return list<string> */
    public function copyPhotosTo(string $directory, ?QuoteRequest $quote = null): array
    {
        $source = $quote ? 'quotes/'.$quote->reference : 'drafts/'.$this->id;
        $photos = $quote ? ($quote->job['photos'] ?? []) : ($this->payload['photos'] ?? []);
        $copies = [];
        foreach ($photos as $path) {
            $copy = $directory.'/'.basename($path);
            if (dirname($path) !== $source || ! Storage::disk()->copy($path, $copy)) {
                throw ValidationException::withMessages(['submission' => __('We couldn’t copy the job photos. Check the photos and try again.')]);
            }
            $copies[] = $copy;
        }

        return $copies;
    }

    /** @return BelongsTo<User, $this> */
    public function administrator(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'booking' => 'boolean', 'revision' => 'integer'];
    }

    /** @param Builder<self> $query */
    #[Scope]
    protected function activeFor(Builder $query, int $administrator, ?bool $booking = null): void
    {
        $query->where('administrator_id', $administrator)->when($booking !== null, fn (Builder $query) => $query->where('booking', $booking))
            ->where('updated_at', '>', now()->subDays(self::LIFETIME_DAYS));
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return static::where('updated_at', '<=', now()->subDays(self::LIFETIME_DAYS));
    }

    protected function pruning(): void
    {
        if (! empty($this->payload['photos']) && ! Storage::disk()->deleteDirectory('drafts/'.$this->id)) {
            throw new RuntimeException('Unable to remove expired draft photos.');
        }
    }
}
