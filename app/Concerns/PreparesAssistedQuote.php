<?php

namespace App\Concerns;

use App\Actions\BookingTravelDistance;
use App\Actions\IssueAssistedQuote;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Throwable;

trait PreparesAssistedQuote
{
    use PreparesQuoteEstimate {
        updatedCustomLabour as private resetLabour;
    }

    private const PRICE_FIELDS = ['minutes', 'customLabour', 'labour', 'travel', 'message'];

    private const QUOTE_FIELDS = [...self::JOB_FIELDS, ...self::PRICE_FIELDS, 'metres', 'pricedAddress', 'estimate'];

    /** @var array{minutes:int,labour:int,travel:int}|null */
    #[Locked]
    public ?array $estimate = null;

    public string $delivery = '';

    public function updatedCustomLabour(): void
    {
        $this->resetLabour();
        $this->saveDraft();
    }

    public function preparePricing(BookingTravelDistance $distance): void
    {
        abort_unless(! $this->booking && $this->canEditJob(), 403);
        $this->checkJob($distance);
        $this->showAssistedStep('pricing');
    }

    public function previewEstimate(): void
    {
        abort_unless(! $this->booking && $this->step === 'pricing', 403);
        $this->validate(['message' => ['nullable', 'string', 'max:5000']]);
        $this->estimate = $this->estimatePrice();
        $this->showAssistedStep('review');
    }

    public function editEstimate(): void
    {
        abort_unless(! $this->booking && $this->step === 'review', 403);
        $this->showAssistedStep('pricing');
    }

    public function issueQuote(IssueAssistedQuote $issue): void
    {
        abort_unless(! $this->booking && $this->step === 'review' && $this->draftId && ! $this->draftConflict, 403);
        $this->validate(['delivery' => ['required', Rule::in(array_keys(IssueAssistedQuote::METHODS))]], [
            'delivery.required' => __('Choose how to give the customer their quote.'),
        ]);

        try {
            $quote = $issue($this->draftId, $this->draftRevision, $this->accountId, $this->delivery);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
            throw ValidationException::withMessages(['submission' => __('We couldn’t create the quote. Check My drafts before trying again.')]);
        }

        session()->flash('administration.quote.status', match ($this->delivery) {
            'email' => __('Quote saved. Email queued for :email.', ['email' => $quote->details['email']]),
            'print' => __('Quote saved. Select Print quote to give the customer a copy.'),
            'verbal' => __('Verbal quote recorded. You can now record the customer’s approval.'),
            default => throw new \LogicException('Unknown quote delivery method.'),
        });
        $this->redirectRoute('administration.quotes.show', $quote);
    }
}
