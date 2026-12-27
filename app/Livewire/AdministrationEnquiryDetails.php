<?php

namespace App\Livewire;

use App\Actions\EnquiryLifecycle;
use App\Models\Enquiry;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Throwable;

#[Layout('components.administration-layout')]
#[Title('Enquiry details | We Build It')]
class AdministrationEnquiryDetails extends Component
{
    public Enquiry $enquiry;

    #[Locked]
    public ?string $action = null;

    #[Locked]
    public ?string $reviewVersion = null;

    public string $message = '';

    #[Locked]
    public ?string $preview = null;

    public function boot(): void
    {
        $user = auth()->user();
        abort_unless($user?->hasVerifiedEmail() && $user->can('access administration'), 403);
    }

    public function replyToCustomer(): void
    {
        $this->beginReview('reply');
    }

    public function markAsResolved(): void
    {
        $this->beginReview('resolve');
    }

    public function markAsSpam(): void
    {
        $this->beginReview('spam');
    }

    public function restoreFromSpam(): void
    {
        $this->beginReview('restore');
    }

    private function beginReview(string $action): void
    {
        abort_unless($this->action === null && match ($action) {
            'reply', 'resolve' => $this->enquiry->canReplyAsBusiness(),
            'spam' => $this->enquiry->canMarkAsSpam(),
            'restore' => $this->enquiry->canRestoreFromSpam(),
            default => false,
        }, 403);

        $this->cancelReview();
        $this->action = $action;
        $this->reviewVersion = $this->enquiry->managementVersion();
        if ($action === 'reply') {
            $this->focusReply();
        } else {
            $this->js("document.getElementById('confirm-heading')?.focus()");
        }
    }

    public function cancelReview(): void
    {
        $this->resetValidation();
        $this->reset('action', 'reviewVersion', 'message', 'preview');
    }

    public function confirmSpamChange(): void
    {
        abort_unless(in_array($this->action, ['spam', 'restore'], true) && $this->reviewVersion !== null, 403);

        if ($this->action === 'spam') {
            EnquiryLifecycle::spam($this->enquiry, $this->reviewVersion);
            $this->finishReview(__('Enquiry moved to Spam.'));
        } else {
            EnquiryLifecycle::restoreFromSpam($this->enquiry, $this->reviewVersion);
            $this->finishReview($this->enquiry->resolved_at
                ? __('Enquiry restored to Resolved.')
                : __('Enquiry restored to Needs attention.'));
        }
    }

    public function confirmResolution(): void
    {
        abort_unless($this->action === 'resolve' && $this->reviewVersion !== null, 403);

        try {
            EnquiryLifecycle::resolve($this->enquiry, $this->reviewVersion);
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            report($error);
            throw ValidationException::withMessages(['submission' => __('We couldn’t resolve this enquiry. Please try again.')]);
        }

        $this->finishReview(__('Enquiry resolved. Email queued for :email.', ['email' => $this->enquiry->details['email']]));
    }

    public function updatedMessage(): void
    {
        $this->preview = null;
    }

    public function editReview(): void
    {
        $this->resetValidation();
        $this->preview = null;
        $this->focusReply();
    }

    public function previewReview(): void
    {
        abort_unless($this->action === 'reply', 403);
        if (! $this->enquiry->canReplyAsBusiness() || $this->reviewVersion !== $this->enquiry->managementVersion()) {
            throw ValidationException::withMessages(['submission' => __('This enquiry has changed. Refresh to see the latest messages.')]);
        }
        $this->validate(['message' => ['required', 'string', 'max:5000']], [
            'message.required' => __('Enter a reply to the customer.'),
        ]);

        $this->preview = trim($this->message);
        $this->focusReply();
    }

    public function sendReview(bool $resolve = false): void
    {
        if ($this->action !== 'reply' || $this->reviewVersion === null || $this->preview === null) {
            throw ValidationException::withMessages(['review' => __('Please preview your reply before sending.')]);
        }

        try {
            EnquiryLifecycle::reply($this->enquiry, $this->preview, $resolve, $this->reviewVersion);
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            report($error);
            throw ValidationException::withMessages(['review' => __('We couldn’t send this email. Please try again.')]);
        }

        $recipient = ['email' => $this->enquiry->details['email']];
        $this->finishReview($resolve
            ? __('Reply saved and enquiry resolved. Email queued for :email.', $recipient)
            : __('Reply saved. Email queued for :email.', $recipient));
    }

    private function finishReview(string $status): void
    {
        session()->flash('administration.enquiry.status', $status);
        $this->cancelReview();
        $this->redirectRoute('administration.enquiries.show', $this->enquiry);
    }

    private function focusReply(): void
    {
        $this->js("document.getElementById('reply-heading')?.focus()");
    }

    public function render(): View
    {
        abort_if($this->enquiry->pending_change_id !== null, 404);

        return view('livewire.administration-enquiry-details', [
            'related' => $this->enquiry->relatedRecord(),
        ]);
    }
}
