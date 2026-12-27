<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Notifications\ProfileEmailChange;
use Illuminate\Auth\Events\Verified;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

class ConfirmEmailChangeController extends Controller
{
    public function __invoke(Request $request, int $id, string $token): RedirectResponse
    {
        abort_unless($request->user()->id === $id, 403);

        $invalid = __('This link has expired or is no longer valid. Please request a new link.');
        if (! $request->hasValidSignature()) {
            return to_route('profile.edit')->with('profile.error', $invalid);
        }

        try {
            return DB::transaction(function () use ($id, $token, $invalid): RedirectResponse {
                $user = User::whereKey($id)->lockForUpdate()->firstOrFail();
                $email = $user->pendingEmail();
                if (! $email || $user->pending_email_change['token'] !== $token) {
                    return to_route('profile.edit')->with('profile.error', $invalid);
                }

                $oldAddress = $user->email;
                Password::broker()->deleteToken($user);
                $user->email = $email;
                $user->pending_email_change = null;
                throw_unless($user->markEmailAsVerified(), 'Email verification failed.');
                Password::broker()->deleteToken($user);
                event(new Verified($user));
                Notification::route('mail', $oldAddress)->notify(new ProfileEmailChange);

                return to_route('profile.edit')->with('profile.saved', __('Email confirmed. Use your new address next time you log in.'));
            });
        } catch (UniqueConstraintViolationException) {
            return to_route('profile.edit')->with('profile.error', __('That address is no longer available. Your email hasn’t changed.'));
        }
    }
}
