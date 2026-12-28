<?php

namespace App\Livewire;

use App\Actions\BookingTravelDistance;
use App\Actions\QuoteAccess;
use App\Actions\QuoteLifecycle;
use App\Concerns\HandlesJobDetails;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use App\Notifications\QuoteUpdate;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Title('Your quote | We Build It')]
class ManageQuote extends Component
{
    use HandlesJobDetails, WithFileUploads;

    #[Locked]
    public string $reference;

    #[Locked]
    public int $version = 0;

    #[Locked]
    public ?string $action = null;

    #[Locked]
    public bool $sent = false;

    public string $message = '';

    public string $reason = '';

    private bool $submitted = false;

    public function mount(string $reference): void
    {
        $this->reference = $reference;
        $this->version = $this->accessibleQuote()?->version() ?? 0;
    }

    public function hydrate(): void
    {
        abort_if($this->action && ! $this->accessibleQuote(), 403);
    }

    private function accessibleQuote(): ?QuoteRequest
    {
        $quote = QuoteRequest::where('reference', $this->reference)->first();

        return $quote && QuoteAccess::allowed($quote) ? $quote : null;
    }

    public function resend(): void
    {
        QuoteAccess::throttle('link', $this->reference);
        $quote = QuoteRequest::where('reference', $this->reference)->first();
        if ($quote && filled($quote->details['email']) && $quote->stage !== QuoteStage::Spam
            && ($quote->stage !== QuoteStage::Verification || $quote->expires_at?->isFuture())) {
            QuoteAccess::throttle('recipient', $quote->details['email']);
            QuoteUpdate::link($quote);
        }
        $this->sent = true;
    }

    public function verifyEmail(): void
    {
        QuoteAccess::verify($this->reference);
        $this->redirectRoute('quotes.show', $this->reference);
    }

    protected function canEditJob(): bool
    {
        return in_array($this->action, ['respond', 'revise'], true);
    }

    protected function offersSuggestions(): bool
    {
        return $this->action === 'revise' && filled(config('services.google.places_key'));
    }

    /** @return array<string, list<string>> */
    protected function rules(): array
    {
        return $this->jobRules();
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return [
            'message.required' => $this->action === 'ask' ? __('Enter your question.') : __('Enter your reply.'),
        ] + $this->jobMessages();
    }

    public function start(string $action): void
    {
        $quote = $this->accessibleQuote();
        abort_unless($quote && isset(QuoteLifecycle::options($quote)[$action]), 403);
        $this->cancel();
        $this->action = $action;
        if ($action === 'revise') {
            $this->fill(Arr::only($quote->job, ['description', 'address', 'services']));
            $this->productLinks = $quote->job['productLinks'] ?: [''];
        }
        $this->js("document.getElementById('quote-action')?.focus()");
    }

    public function cancel(): void
    {
        $this->resetValidation();
        $this->reset('action', 'message', 'reason', 'manualAddress', 'suburb', 'postcode', 'photos', 'productLinks');
    }

    public function submit(QuoteLifecycle $lifecycle, BookingTravelDistance $distance): void
    {
        $quote = $this->accessibleQuote();
        abort_unless($quote && $this->action, 403);
        if (! isset(QuoteLifecycle::options($quote)[$this->action]) || $this->version !== $quote->version()) {
            throw ValidationException::withMessages(['submission' => __('This quote has changed. Please refresh the page.')]);
        }

        $rules = match ($this->action) {
            'revise' => $this->jobRules(),
            'respond' => Arr::only($this->jobRules(), ['productLinks.*', 'photos', 'photos.*']),
            'decline' => ['reason' => ['nullable', Rule::in(QuoteLifecycle::REASONS)]],
            default => [],
        };
        $rules['message'] = [in_array($this->action, ['respond', 'ask'], true) ? 'required' : 'nullable', 'string', 'max:5000'];
        $validated = $this->validate($rules);
        if ($this->action === 'ask') {
            QuoteAccess::throttle('question', $quote->details['email']);
        }
        $data = Arr::only($validated, ['message', 'reason']);
        if ($this->canEditJob()) {
            $data['productLinks'] = $this->productLinks;
            if ($this->action === 'revise') {
                $metres = $this->jobDistance($distance);
                $data['job'] = [
                    'services' => $this->services, 'description' => $this->description,
                    'address' => $this->visitAddress(), 'metres' => $metres,
                ];
            }
            $this->withJobPhotos('quotes/'.$this->reference, function (array $paths) use ($lifecycle, $data): void {
                $lifecycle->customer($this->reference, $this->version, $this->action, $data + ['photos' => $paths]);
                $this->submitted = true;
            });
        } else {
            $lifecycle->customer($this->reference, $this->version, $this->action, $data);
        }

        if ($this->action === 'accept') {
            $this->redirectRoute('booking', ['quote' => $this->reference]);

            return;
        }

        session()->flash('quote.updated', __('Thanks. We’ve received your response.'));
        $this->redirectRoute('quotes.show', $this->reference);
    }

    public function render(): View
    {
        $quote = $this->accessibleQuote();

        return view('livewire.manage-quote', [
            'quote' => $quote,
            'stage' => $quote?->currentStage(),
            'options' => $quote ? QuoteLifecycle::options($quote) : [],
        ]);
    }
}
