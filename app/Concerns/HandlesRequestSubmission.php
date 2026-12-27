<?php

namespace App\Concerns;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

trait HandlesRequestSubmission
{
    private function initialiseRequestForm(string $resumeKey, bool $fresh = false): void
    {
        $user = auth()->user();
        if ($user) {
            $names = $user->profileNames();
            $this->details->fill([
                'firstName' => $names['first_name'], 'lastName' => $names['last_name'],
                'email' => $user->email, 'mobile' => $user->mobile ?? '',
            ]);
        }

        if ($fresh) {
            return;
        }

        $resume = $user && ! request()->has('draft') ? session()->pull($resumeKey) : null;
        $draftId = $resume ?? request()->query('draft');
        if (is_string($draftId) && Str::isUuid($draftId)) {
            $this->restoreDraft($draftId, afterLogin: $resume !== null);
        }
    }

    private function submitOnce(string $form, string $reference, ?string $token, Closure $submit): void
    {
        $this->resetValidation('submission');

        try {
            if (Cache::lock($form.':submit:'.$reference, 60)->get($submit) === false) {
                $this->addError('submission', __('Your request is still being sent. Please wait a moment and try again.'));

                return;
            }
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            report($error);

            if (! $this->submitted) {
                $this->addError('submission', match ($form) {
                    'contact' => __('We couldn’t send your enquiry. Your details are still here. Please try again.'),
                    'quote' => __('We couldn’t send your quote request. Your details are still here. Please try again.'),
                    'booking' => __('We couldn’t send your booking request. Your details are still here. Please try again.'),
                });
            }
        } finally {
            if (! $this->submitted && filled($token)) {
                $this->js('window.turnstile?.reset()');
            }
        }

        if ($this->submitted) {
            session()->put($form.'.result.'.$reference, true);
            $url = Js::from(route($form, ['reference' => $reference], false));
            $this->js("window.history.replaceState(window.history.state, '', {$url})");
            $this->focusResult();
        }
    }

    private function focusResult(): void
    {
        $this->js("window.scrollTo(0, 0); document.getElementById('result-heading')?.focus({ preventScroll: true })");
    }
}
