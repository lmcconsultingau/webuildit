<?php

namespace App\Actions;

use App\Models\Enquiry;
use App\Models\EnquiryStage;
use App\Notifications\EnquiryReceived;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class MaintainEnquiries
{
    public function __invoke(): void
    {
        Enquiry::where(fn (Builder $query) => $query->where('deadline_at', '<=', now())->orWhere('remind_at', '<=', now())
            ->orWhere('prune_photos_at', '<=', now()))->select('id')->eachById(function (Enquiry $candidate): void {
                DB::transaction(function () use ($candidate): void {
                    $enquiry = Enquiry::whereKey($candidate->id)->lockForUpdate()->first();
                    if (! $enquiry) {
                        return;
                    }
                    $expired = $enquiry->deadline_at?->lte(now());
                    if ($enquiry->stage === EnquiryStage::Verification && $expired) {
                        $this->prune($enquiry, true);
                        if (! $enquiry->prune_photos_at) {
                            $enquiry->delete();
                        }

                        return;
                    }

                    if ($enquiry->prune_photos_at?->lte(now())) {
                        $this->prune($enquiry);
                        Enquiry::withoutTimestamps(fn () => $enquiry->saveOrFail());
                    }

                    if ($enquiry->stage !== EnquiryStage::AwaitingCustomer) {
                        return;
                    }
                    if ($expired) {
                        EnquiryLifecycle::close($enquiry, __('We closed this enquiry after seven days without a reply.'));
                        $enquiry->saveOrFail();
                        EnquiryReceived::customer($enquiry, __('Your enquiry has been resolved. You can reopen it within 30 days.'));
                    } elseif ($enquiry->remind_at?->lte(now())) {
                        $enquiry->remind_at = null;
                        Enquiry::withoutTimestamps(fn () => $enquiry->saveOrFail());
                        EnquiryReceived::customer($enquiry, __('We’re waiting for your reply. Please respond by :date to keep this enquiry open.', [
                            'date' => $enquiry->deadline_at->timezone('Australia/Melbourne')->format('j F Y, g:i a'),
                        ]), reminder: true);
                    }
                });
            }, 100);
    }

    private function prune(Enquiry $enquiry, bool $all = false): void
    {
        $entries = $enquiry->conversation ?? [];
        $next = null;
        foreach ($entries as $index => $entry) {
            if (! $entry['photos']) {
                continue;
            }
            $due = CarbonImmutable::parse($entry['date'])->addDays(90);
            if ($all || $due->lte(now())) {
                $remaining = [];
                foreach ($entry['photos'] as $path) {
                    if (dirname($path) !== 'enquiries/'.$enquiry->reference || ! rescue(fn () => Storage::disk()->delete($path), false)) {
                        $remaining[] = $path;
                        Log::warning('Unable to remove enquiry photo.', ['id' => $enquiry->id]);
                    }
                }
                $entries[$index]['photos'] = $remaining;
                if (! $remaining) {
                    continue;
                }
            }
            $next = $next === null || $due->lt($next) ? $due : $next;
        }
        $enquiry->prune_photos_at = $next;
        $enquiry->conversation = $entries;
    }
}
