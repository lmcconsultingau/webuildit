<?php

namespace App\Actions;

use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use App\Notifications\QuoteUpdate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class MaintainQuotes
{
    public function __invoke(): void
    {
        QuoteRequest::whereIn('stage', [QuoteStage::Verification, QuoteStage::Response, QuoteStage::Provided, QuoteStage::Accepted])
            ->where(fn (Builder $query) => $query->where('expires_at', '<=', now())->orWhere('remind_at', '<=', now()))
            ->whereDoesntHave('booking', fn (Builder $query) => $query->where('status', 'paid')
                ->orWhere(fn (Builder $pending) => $pending->where('status', 'pending')->where('payment_due_at', '>', now())))
            ->select('id')->eachById(function (QuoteRequest $candidate): void {
                DB::transaction(function () use ($candidate): void {
                    $quote = QuoteRequest::whereKey($candidate->id)->lockForUpdate()->first();
                    if (! $quote || ! $quote->expires_at) {
                        return;
                    }

                    if ($quote->stage === QuoteStage::Verification && $quote->expires_at->lte(now())) {
                        foreach ($quote->job['photos'] as $path) {
                            if (dirname($path) !== 'quotes/'.$quote->reference || ! Storage::disk()->delete($path)) {
                                return;
                            }
                        }
                        $quote->delete();

                        return;
                    }

                    $stage = $quote->currentStage();
                    if ($stage === QuoteStage::Expired) {
                        $quote->stage = QuoteStage::Expired;
                        $quote->remind_at = null;
                        $quote->saveOrFail();

                        return;
                    }

                    if ($quote->remind_at?->lte(now()) && in_array($stage, [QuoteStage::Response, QuoteStage::Provided, QuoteStage::Accepted], true)) {
                        $date = $quote->expires_at->setTimezone('Australia/Melbourne')->format('j F Y, g:i a');
                        $message = match ($stage) {
                            QuoteStage::Response => __('Please send the extra information by :date so we can prepare your estimate.', ['date' => $date]),
                            QuoteStage::Accepted => __('You have until :date to book your visit using this quote.', ['date' => $date]),
                            default => __('Your quote is valid until :date. You can review it or ask us a question.', ['date' => $date]),
                        };
                        QuoteUpdate::customer($quote, $message);
                        $quote->remind_at = null;
                        $quote->saveOrFail();
                    }
                });
            }, 100);
    }
}
