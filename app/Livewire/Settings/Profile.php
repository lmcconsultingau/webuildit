<?php

namespace App\Livewire\Settings;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Livewire\Forms\ContactDetails;
use App\Models\User;
use App\Notifications\ProfileEmailChange;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Throwable;

#[Title('Profile settings | We Build It')]
class Profile extends Component
{
    use PasswordValidationRules, ProfileValidationRules;

    public string $first_name = '';

    public string $last_name = '';

    public string $email = '';

    public string $mobile = '';

    public string $current_password = '';

    #[Locked]
    public string $currentEmail;

    public function mount(): void
    {
        $user = auth()->user();
        $this->fill($user->profileNames());
        $this->email = $this->currentEmail = $user->email;
        $this->mobile = $user->mobile ?? '';
    }

    public function updateProfileInformation(): void
    {
        $user = auth()->user();
        $this->email = Str::lower(trim($this->email));
        $this->first_name = trim($this->first_name);
        $this->last_name = trim($this->last_name);
        $changeEmail = $this->email !== $user->email;

        try {
            if ($changeEmail) {
                $this->limitEmailAttempts();
            }
            $validated = $this->validate($this->profileRules($user->id) + [
                'mobile' => ContactDetails::mobileRules(),
                'current_password' => $changeEmail ? $this->currentPasswordRules() : ['nullable'],
            ], ['mobile.regex' => __('Enter an Australian mobile number starting with 04 or +614.')]);

            DB::transaction(function () use ($user, $changeEmail, $validated): void {
                $account = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
                if ($account->email !== $this->currentEmail) {
                    throw ValidationException::withMessages(['email' => __('Your account has changed. Please refresh this page.')]);
                }

                $account->first_name = $this->first_name;
                $account->last_name = $this->last_name;
                $account->name = $this->first_name.' '.$this->last_name;
                $account->mobile = $validated['mobile'] ?: null;

                if ($changeEmail) {
                    $expires = now()->addHour();
                    $token = (string) Str::uuid();
                    $account->pending_email_change = ['email' => $this->email, 'token' => $token, 'expires' => $expires->getTimestamp()];
                }

                $account->saveOrFail();

                if ($changeEmail) {
                    $url = URL::temporarySignedRoute('profile.verify-email', $expires, ['id' => $account->id, 'token' => $token]);
                    Notification::route('mail', $this->email)->notify(new ProfileEmailChange($url));
                }
            });
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            report($error);
            $this->addError('email', __('We couldn’t save these changes. Please try again.'));

            return;
        } finally {
            $this->reset('current_password');
        }

        $user->refresh();
        $this->email = $user->email;
        session()->flash('profile.saved', $changeEmail ? __('Details saved. Check your new inbox to confirm the email change.') : __('Your details have been saved.'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function prepareForValidation(mixed $attributes): array
    {
        $attributes['mobile'] = ContactDetails::normaliseMobile($this->mobile);

        return $attributes;
    }

    public function cancelEmailChange(): void
    {
        $user = auth()->user();
        $user->pending_email_change = null;
        $user->saveOrFail();
        session()->flash('profile.saved', __('Email change cancelled.'));
    }

    public function resendVerificationNotification(): void
    {
        $user = auth()->user();
        if (! $user->hasVerifiedEmail()) {
            $this->limitEmailAttempts();
            $user->sendEmailVerificationNotification();
            session()->flash('profile.saved', __('We’ve sent a new verification link to your email address.'));
        }
    }

    private function limitEmailAttempts(): void
    {
        $key = 'profile-email:'.auth()->id();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['email' => __('Please wait a minute before trying again.')]);
        }
        RateLimiter::hit($key);
    }
}
