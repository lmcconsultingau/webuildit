<?php

namespace App\Concerns;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

trait HandlesPrivateLinks
{
    public function __invoke(Request $request, string $reference): RedirectResponse
    {
        if ($request->hasValidSignature() && $request->integer('expires') > now()->timestamp) {
            session()->put(self::ROUTES.'.access.'.$reference, $request->integer('expires'));
            session()->put(self::ROUTES.'.revision.'.$reference, $request->query('revision'));
        }

        return redirect()->route(self::ROUTES.'.show', $reference)->withHeaders([
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public static function throttle(string $action, string $email): void
    {
        foreach (['ip:'.request()->ip() => 15, 'email:'.User::emailLookup($email) => 5] as $key => $maximum) {
            $limit = self::ROUTES.':'.$action.':'.$key;
            if (RateLimiter::tooManyAttempts($limit, $maximum)) {
                throw ValidationException::withMessages(['submission' => __('Too many requests. Please wait a few minutes and try again.')]);
            }
            RateLimiter::hit($limit, 900);
        }
    }
}
