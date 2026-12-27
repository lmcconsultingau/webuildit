<?php

namespace App\Actions;

use App\Concerns\HandlesPrivateLinks;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use App\Models\User;
use App\Notifications\QuoteReceived;
use App\Notifications\QuoteUpdate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class QuoteAccess
{
    use HandlesPrivateLinks;

    private const ROUTES = 'quotes';

    public static function allowed(QuoteRequest $quote): bool
    {
        if ($quote->stage === QuoteStage::Spam || ($quote->stage === QuoteStage::Verification && $quote->expires_at?->lte(now()))) {
            return false;
        }

        $user = auth()->user();

        return ($user?->hasVerifiedEmail() && $quote->user_id === $user->id && $quote->stage !== QuoteStage::Verification)
            || session('quotes.access.'.$quote->reference, 0) > now()->timestamp;
    }

    public static function register(QuoteRequest $quote): void
    {
        $user = auth()->user();
        $quote->email_lookup = User::emailLookup($quote->details['email']);
        if ($user?->hasVerifiedEmail() && $quote->email_lookup === User::emailLookup($user->email)) {
            $quote->user()->associate($user);
            $quote->verified_at = now();
            $quote->stage = QuoteStage::Review;
        } else {
            $quote->stage = QuoteStage::Verification;
            $quote->expires_at = now()->addHours(24);
        }

        if (! $quote->save()) {
            throw new \RuntimeException('Quote request could not be saved.');
        }

        if ($quote->verified_at) {
            QuoteReceived::sendFor($quote);
        } else {
            QuoteUpdate::link($quote);
        }
    }

    public static function verify(string $reference): void
    {
        DB::transaction(function () use ($reference): void {
            $quote = QuoteRequest::where('reference', $reference)->lockForUpdate()->firstOrFail();
            abort_unless(self::allowed($quote), 403);
            if ($quote->stage !== QuoteStage::Verification) {
                return;
            }

            $quote->verified_at = now();
            $quote->expires_at = null;
            $quote->stage = QuoteStage::Review;
            $account = User::whereNotNull('email_verified_at')
                ->where('email', Str::lower(trim($quote->details['email'])))->first(['id', 'email']);
            if ($account && User::emailLookup($account->email) === $quote->email_lookup) {
                $quote->user()->associate($account);
            }
            $quote->saveOrFail();
            QuoteReceived::sendFor($quote);
        });
    }

    public static function linkAccount(User $user): void
    {
        if ($user->hasVerifiedEmail()) {
            QuoteRequest::whereNull('user_id')->whereNotNull('verified_at')
                ->where('email_lookup', User::emailLookup($user->email))
                ->where('stage', '!=', QuoteStage::Spam)->update(['user_id' => $user->id]);
        }
    }
}
