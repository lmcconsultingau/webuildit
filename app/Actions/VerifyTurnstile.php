<?php

namespace App\Actions;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class VerifyTurnstile
{
    public function __invoke(?string $token, string $action): void
    {
        $siteKey = config('services.turnstile.site_key');
        $secret = config('services.turnstile.secret_key');

        if (blank($siteKey) || blank($secret)) {
            throw ValidationException::withMessages(['verification' => __('Verification is unavailable. Please try again later.')]);
        }

        if (blank($token) || strlen((string) $token) > 2048) {
            throw ValidationException::withMessages(['verification' => __('Please wait for the security check to finish. If it doesn’t appear, check your connection and allow challenges.cloudflare.com.')]);
        }

        try {
            $result = Http::asForm()->connectTimeout(3)->timeout(8)->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                'secret' => $secret,
                'response' => $token,
            ]);
        } catch (ConnectionException) {
            throw ValidationException::withMessages(['verification' => __('We couldn’t reach the security check. Please try again.')]);
        }

        $localTest = app()->isLocal()
            && $siteKey === '1x00000000000000000000AA'
            && $secret === '1x0000000000000000000000000000000AA';

        if (! $result->successful() || $result->json('success') !== true
            || (! $localTest && ($result->json('action') !== $action || $result->json('hostname') !== request()->getHost()))) {
            throw ValidationException::withMessages(['verification' => __('The security check didn’t go through. Please try again.')]);
        }
    }
}
