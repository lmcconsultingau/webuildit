<?php

namespace App\Livewire\Settings;

use App\Concerns\PasswordValidationRules;
use App\Livewire\Actions\Logout;
use App\Models\User;
use App\Notifications\BookingAccessLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Throwable;

class DeleteUserForm extends Component
{
    use PasswordValidationRules;

    public string $password = '';

    public function clearPasswordError(): void
    {
        $this->resetValidation('password');
    }

    /**
     * Delete the currently authenticated user.
     */
    public function deleteUser(Logout $logout): void
    {
        try {
            $key = 'delete-account:'.auth()->id();
            if (RateLimiter::tooManyAttempts($key, 5)) {
                throw ValidationException::withMessages(['password' => __('Please wait a minute before trying again.')]);
            }
            RateLimiter::hit($key);
            $this->validate(['password' => $this->currentPasswordRules()]);

            DB::transaction(function (): void {
                $user = User::whereKey(auth()->id())->lockForUpdate()->firstOrFail();
                $visits = $user->unsettledVisits()->lockForUpdate()->get();

                Password::broker()->deleteToken($user);
                throw_unless($user->deleteOrFail(), 'Account deletion failed.');

                foreach ($visits as $visit) {
                    BookingAccessLink::sendFor($visit);
                }
            });
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            report($error);
            $this->addError('password', __('We couldn’t delete your account. Please try again or contact us for help.'));

            return;
        } finally {
            $this->reset('password');
        }

        $logout();
        $this->redirectRoute('home');
    }
}
