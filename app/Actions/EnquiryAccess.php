<?php

namespace App\Actions;

use App\Concerns\HandlesPrivateLinks;
use App\Models\Enquiry;
use App\Models\EnquiryStage;
use App\Models\User;
use App\Notifications\EnquiryReceived;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class EnquiryAccess
{
    use HandlesPrivateLinks;

    private const ROUTES = 'enquiries';

    public static function available(Enquiry $enquiry): bool
    {
        return $enquiry->stage !== EnquiryStage::Spam
            && ($enquiry->stage !== EnquiryStage::Verification || $enquiry->deadline_at?->isFuture());
    }

    public static function allowed(Enquiry $enquiry): bool
    {
        $user = auth()->user();

        return self::available($enquiry) && (($user?->hasVerifiedEmail() && $enquiry->user_id === $user->id
            && $enquiry->stage !== EnquiryStage::Verification)
            || session('enquiries.access.'.$enquiry->reference, 0) > now()->timestamp);
    }

    public static function register(Enquiry $enquiry): void
    {
        $user = auth()->user();
        $enquiry->email_lookup = User::emailLookup($enquiry->details['email']);
        $accountVerified = $user?->hasVerifiedEmail() && User::emailLookup($user->email) === $enquiry->email_lookup;
        $booking = $enquiry->pendingChange;
        $bookingVerified = $booking && $booking->user_id === null && BookingAccess::allowed($booking)
            && User::emailLookup($booking->details['email']) === $enquiry->email_lookup;
        if ($accountVerified || $bookingVerified) {
            if ($accountVerified) {
                $enquiry->user()->associate($user);
            }
            $enquiry->stage = EnquiryStage::AwaitingUs;
            $enquiry->verified_at = now();
        } else {
            $enquiry->stage = EnquiryStage::Verification;
            $enquiry->deadline_at = now()->addHours(24);
        }
        if (! $enquiry->save()) {
            throw new RuntimeException('Enquiry could not be saved.');
        }

        if ($enquiry->verified_at) {
            EnquiryReceived::sendFor($enquiry);
        } else {
            EnquiryReceived::link($enquiry);
        }
    }

    public static function verify(string $reference): void
    {
        DB::transaction(function () use ($reference): void {
            $enquiry = Enquiry::where('reference', $reference)->lockForUpdate()->firstOrFail();
            abort_unless(self::allowed($enquiry), 403);
            if ($enquiry->stage !== EnquiryStage::Verification) {
                return;
            }
            $account = User::whereNotNull('email_verified_at')->where('email', Str::lower(trim($enquiry->details['email'])))->first(['id', 'email']);
            if ($account && User::emailLookup($account->email) === $enquiry->email_lookup) {
                $enquiry->user()->associate($account);
            }
            $enquiry->verified_at = now();
            $enquiry->stage = EnquiryStage::AwaitingUs;
            $enquiry->deadline_at = null;
            $enquiry->saveOrFail();
            EnquiryReceived::sendFor($enquiry);
        });
    }

    public static function linkAccount(User $user): void
    {
        if ($user->hasVerifiedEmail()) {
            Enquiry::whereNull('user_id')->whereNotNull('verified_at')->where('email_lookup', User::emailLookup($user->email))
                ->where('stage', '!=', EnquiryStage::Spam)->toBase()->update(['user_id' => $user->id]);
        }
    }
}
