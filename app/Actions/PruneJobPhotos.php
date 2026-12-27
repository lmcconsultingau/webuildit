<?php

namespace App\Actions;

use App\Models\BookingRequest;
use App\Models\QuoteRequest;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class PruneJobPhotos
{
    public function __invoke(): void
    {
        $cutoff = now('Australia/Melbourne')->subDays(90)->utc();

        QuoteRequest::select(['id', 'reference', 'job', 'conversation'])
            ->eachById(fn (QuoteRequest $quote) => $this->prune($quote, $cutoff->getTimestamp()), 100);

        BookingRequest::select(['id', 'reference', 'job'])
            ->where('created_at', '<=', $cutoff)
            ->where(fn (Builder $query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', $cutoff))
            ->eachById(fn (BookingRequest $booking) => $this->prune($booking, $cutoff->getTimestamp()), 100);
    }

    private function prune(BookingRequest|QuoteRequest $request, int $cutoff): void
    {
        $job = $request->job;
        $photos = $job['photos'] ?? [];
        if (! $photos) {
            return;
        }

        $directory = ($request instanceof BookingRequest ? 'bookings/' : 'quotes/').$request->reference;
        $uploadedAt = $job['photoUploadedAt'] ?? [];
        if ($request instanceof QuoteRequest) {
            foreach ($request->conversation ?? [] as $entry) {
                foreach ($entry['photos'] ?? [] as $path) {
                    $uploadedAt[basename($path)] = CarbonImmutable::parse($entry['date'])->getTimestamp();
                }
            }
        }

        $deleted = [];
        foreach ($photos as $path) {
            if (dirname($path) !== $directory) {
                Log::warning('Skipped a photo outside its job directory.', ['reference' => $request->customerReference()]);

                continue;
            }
            if ($request instanceof QuoteRequest) {
                $uploaded = $uploadedAt[basename($path)] ?? rescue(fn (): int => Storage::disk()->lastModified($path));
                if ($uploaded === null || $uploaded > $cutoff) {
                    continue;
                }
            }
            if (rescue(fn (): bool => Storage::disk()->delete($path), false)) {
                $deleted[] = $path;
            } else {
                Log::warning('A job photo could not be removed.', ['reference' => $request->customerReference()]);
            }
        }

        if (! $deleted) {
            return;
        }

        DB::transaction(function () use ($request, $deleted): void {
            $current = $request::lockForUpdate()->find($request->id);
            if (! $current) {
                return;
            }
            $job = $current->job;
            $job['photos'] = array_values(array_diff($job['photos'], $deleted));
            foreach ($deleted as $path) {
                unset($job['photoUploadedAt'][basename($path)]);
            }
            if ($current instanceof BookingRequest && ! $job['photos']) {
                $job['photosExpired'] = true;
            }
            $current->job = $job;
            $current::withoutTimestamps(fn (): bool => $current->save());
        });
    }
}
