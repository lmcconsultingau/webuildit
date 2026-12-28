<?php

namespace App\Livewire;

use App\Actions\QuoteLifecycle;
use App\Concerns\HasDeclineReasons;
use App\Concerns\PreparesQuoteEstimate;
use App\Models\BookingRequest;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Throwable;

#[Layout('components.administration-layout')]
#[Title('Quote details | We Build It')]
class AdministrationQuoteDetails extends Component
{
    use HasDeclineReasons, PreparesQuoteEstimate;

    public QuoteRequest $quote;

    #[Locked]
    public ?string $reviewVersion = null;

    #[Locked]
    public string $action = '';

    public string $approvalMethod = '';

    public string $approvalNotes = '';

    public bool $approvalConfirmed = false;

    /** @var array{message: string, expiry: string|null, price: array{minutes: int, labour: int, travel: int}|null}|null */
    #[Locked]
    public ?array $preview = null;

    public function boot(): void
    {
        $user = auth()->user();
        abort_unless($user?->hasVerifiedEmail() && $user->can('access administration'), 403);
    }

    public function prepareEstimate(): void
    {
        $this->beginReview('estimate');
        $this->travel = (string) BookingRequest::travelFeeFor($this->quote->job['metres'] ?? null);
    }

    public function requestInformation(): void
    {
        $this->beginReview('information');
    }

    public function unableToAssist(): void
    {
        $this->beginReview('decline');
    }

    public function replyToCustomer(): void
    {
        $this->beginReview('reply');
    }

    public function startApproval(): void
    {
        $this->beginReview('approval');
    }

    public function recordApproval(QuoteLifecycle $lifecycle): void
    {
        abort_unless($this->action === 'approval' && $this->reviewVersion !== null, 403);
        $this->checkReview();
        $this->validate([
            'approvalMethod' => ['required', Rule::in(array_keys(QuoteLifecycle::APPROVAL_METHODS))],
            'approvalNotes' => ['required_if:approvalMethod,other', 'string', 'max:1000'],
            'approvalConfirmed' => ['accepted'],
        ], [
            'approvalMethod.required' => __('Choose how the customer approved the quote.'),
            'approvalNotes.required_if' => __('Describe how the customer approved the quote.'),
            'approvalConfirmed.accepted' => __('Confirm that the customer agreed to this estimate.'),
        ]);
        $lifecycle->recordApproval($this->quote, $this->approvalMethod, $this->approvalNotes, $this->reviewVersion);
        $this->finishReview(__('Customer approval recorded. No visit has been booked yet.'));
    }

    public function markAsSpam(): void
    {
        $this->beginReview('spam');
    }

    public function restoreFromSpam(): void
    {
        $this->beginReview('restore');
    }

    public function confirmSpamChange(QuoteLifecycle $lifecycle): void
    {
        abort_unless(in_array($this->action, ['spam', 'restore'], true) && $this->reviewVersion !== null, 403);
        $this->checkReview();

        if ($this->action === 'spam') {
            $lifecycle->spam($this->quote, $this->reviewVersion);
            $this->finishReview(__('Request moved to Spam.'));
        } else {
            $lifecycle->restoreFromSpam($this->quote, $this->reviewVersion);
            $this->finishReview(__('Request restored to Needs attention.'));
        }
    }

    private function canReview(string $action): bool
    {
        return match ($action) {
            'approval' => $this->quote->assistance && $this->quote->currentStage() === QuoteStage::Provided,
            'reply' => $this->quote->hasUnansweredQuestion(),
            'restore' => $this->quote->currentStage() === QuoteStage::Spam,
            'estimate', 'information', 'decline', 'spam' => $this->quote->currentStage() === QuoteStage::Review,
            default => false,
        };
    }

    private function beginReview(string $action): void
    {
        abort_unless($this->canReview($action), 403);

        $this->cancelReview();
        $this->action = $action;
        $this->reviewVersion = $this->quote->managementVersion();
        $this->focusReview();
    }

    public function cancelReview(): void
    {
        $this->resetValidation();
        $this->reset('approvalMethod', 'approvalNotes', 'approvalConfirmed');
        $this->reset('minutes', 'customLabour', 'labour', 'travel', 'reason', 'message', 'preview', 'reviewVersion', 'action');
    }

    public function editReview(): void
    {
        $this->resetValidation();
        $this->preview = null;
        $this->focusReview();
    }

    public function updated(string $property): void
    {
        $this->preview = null;
    }

    public function previewReview(): void
    {
        abort_if(in_array($this->action, ['spam', 'restore', 'approval'], true), 403);
        $this->checkReview();
        $this->validate([
            'reason' => ['exclude_unless:action,decline', 'required', Rule::in(array_keys(self::REASONS))],
            'message' => [$this->action === 'estimate' ? 'nullable' : 'required', 'string', 'max:5000'],
        ], [
            'reason.required' => __('Choose a reason.'),
            'message.required' => match ($this->action) {
                'reply' => __('Enter a reply to the customer.'),
                'decline' => __('Explain why we can’t take on this job.'),
                default => __('Tell the customer what information you need.'),
            },
        ]);

        $this->preview = [
            'price' => $this->action === 'estimate' ? $this->estimatePrice() : null,
            'message' => trim($this->message),
            'expiry' => $this->expiryDate(),
        ];
        $this->focusReview();
    }

    public function sendReview(QuoteLifecycle $lifecycle): void
    {
        $this->checkReview();
        $preview = $this->preview;
        if (! $preview || $preview['expiry'] !== $this->expiryDate()) {
            $this->preview = null;
            throw ValidationException::withMessages(['review' => __('Please preview again before sending.')]);
        }

        try {
            $price = $preview['price'];
            if ($this->action === 'reply') {
                $lifecycle->reply($this->quote, $preview['message'], $this->reviewVersion);
            } elseif ($this->action === 'decline') {
                $lifecycle->unableToAssist($this->quote, $preview['message'], $this->reviewVersion);
            } elseif ($price === null) {
                $lifecycle->requestInformation($this->quote, $preview['message'], $this->reviewVersion);
            } else {
                $lifecycle->provide($this->quote, $price['minutes'], $price['travel'], $preview['message'],
                    $price['labour'], $this->reviewVersion);
            }
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            report($error);
            throw ValidationException::withMessages(['review' => __('We couldn’t send this email. Please try again.')]);
        }

        $recipient = ['email' => $this->quote->details['email']];
        $this->finishReview(match ($this->action) {
            'reply' => __('Reply saved. Email queued for :email.', $recipient),
            'decline' => __('Quote request closed. Email queued for :email.', $recipient),
            'information' => __('Information request saved. Email queued for :email.', $recipient),
            default => __('Estimate saved. Email queued for :email.', $recipient),
        });
    }

    private function finishReview(string $status): void
    {
        session()->flash('administration.quote.status', $status);
        $this->cancelReview();
        $this->redirectRoute('administration.quotes.show', $this->quote);
    }

    private function checkReview(): void
    {
        if (! $this->canReview($this->action) || $this->reviewVersion !== $this->quote->managementVersion()) {
            throw ValidationException::withMessages(['submission' => __('This quote has changed. Please refresh and review the latest details.')]);
        }
    }

    private function expiryDate(): ?string
    {
        if (in_array($this->action, ['decline', 'reply'], true)) {
            return null;
        }

        $days = $this->action === 'information' ? QuoteLifecycle::RESPONSE_DAYS : QuoteLifecycle::VALID_DAYS;

        return now()->addDays($days)->timezone('Australia/Melbourne')->format('j F Y');
    }

    private function focusReview(): void
    {
        $heading = match ($this->action) {
            'reply' => 'reply-heading',
            'approval' => 'approval-heading',
            default => 'review-heading',
        };
        $this->js("document.getElementById('{$heading}')?.focus()");
    }

    public function render(): View
    {
        $quote = $this->quote->load('booking:id,status,stage,payment_due_at,starts_at,job');

        return view('livewire.administration-quote-details', [
            'stage' => $quote->currentStage(),
            'canReply' => $this->canReview('reply'),
            'reasons' => self::REASONS,
            'job' => $quote->job,
            'details' => $quote->details,
        ]);
    }
}
