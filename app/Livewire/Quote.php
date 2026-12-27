<?php

namespace App\Livewire;

use App\Actions\BookingTravelDistance;
use App\Actions\QuoteAccess;
use App\Actions\VerifyTurnstile;
use App\Concerns\HandlesJobDetails;
use App\Concerns\HandlesRequestSubmission;
use App\Livewire\Forms\BookingDetails;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use Livewire\WithFileUploads;

#[Title('Request a free quote | We Build It')]
class Quote extends Component
{
    use HandlesJobDetails, HandlesRequestSubmission, WithFileUploads;

    public BookingDetails $details;

    #[Locked]
    public string $reference;

    #[Locked]
    public ?QuoteRequest $submitted = null;

    public function mount(): void
    {
        $reference = request()->query('reference');
        if (is_string($reference) && Str::isUuid($reference) && session()->has('quote.result.'.$reference)) {
            $this->reference = $reference;
            $this->submitted = QuoteRequest::where('reference', $reference)->firstOrFail();

            return;
        }

        $this->reference = (string) Str::uuid();
        $this->initialiseRequestForm('quote.resume');
    }

    private function restoreDraft(string $draftId, bool $afterLogin): void
    {
        $saved = session()->cache()->get('quote.draft.'.$draftId);
        if (! $saved) {
            return;
        }

        $draft = decrypt($saved);
        $this->reference = $draftId;
        $this->fill($draft['job']);
        $this->details->fill($afterLogin ? ['mobile' => $draft['details']['mobile'] ?: $this->details->mobile] : $draft['details']);
        $this->photos = array_values(array_filter(
            TemporaryUploadedFile::unserializeFromLivewireRequest($draft['photos']),
            fn (TemporaryUploadedFile $file): bool => $file->exists(),
        ));
    }

    public function dehydrate(): void
    {
        $key = 'quote.draft.'.$this->reference;
        if ($this->submitted || session()->has('quote.result.'.$this->reference)) {
            session()->cache()->forget($key);

            return;
        }

        if (! Livewire::isLivewireRequest() && ! session()->cache()->has($key)) {
            return;
        }

        session()->cache()->put($key, encrypt([
            'job' => $this->only(['services', 'description', 'productLinks', 'address', 'manualAddress', 'suburb', 'postcode']),
            'details' => $this->details->all(),
            'photos' => TemporaryUploadedFile::serializeMultipleForLivewireResponse($this->photos),
        ]), now()->addMinutes(config('session.lifetime')));
    }

    public function loginForQuote(): void
    {
        if (auth()->check() || $this->submitted) {
            return;
        }

        session()->put('quote.resume', $this->reference);
        redirect()->setIntendedUrl(route('quote'));
        $this->redirectRoute('login');
    }

    public function render(): View
    {
        if ($this->submitted && $this->submitted->stage !== QuoteStage::Verification && ! QuoteAccess::allowed($this->submitted)) {
            return view('livewire.quote', ['privateResult' => true]);
        }

        return view('livewire.quote');
    }

    public function updating(): void
    {
        abort_if($this->submitted !== null, 403);
    }

    protected function canEditJob(): bool
    {
        return $this->submitted === null;
    }

    protected function offersSuggestions(): bool
    {
        return filled(config('services.google.places_key'));
    }

    /** @return array<string, list<string>> */
    protected function rules(): array
    {
        return $this->jobRules();
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return $this->jobMessages() + ['address.required' => __('Enter the address for the job.')];
    }

    public function submit(VerifyTurnstile $verify, BookingTravelDistance $distance, ?string $token = null): void
    {
        if ($this->submitted) {
            return;
        }

        $validated = $this->validate();

        $this->submitOnce('quote', $this->reference, $token, function () use ($verify, $distance, $token, $validated): void {
            $this->submitted = QuoteRequest::where('reference', $this->reference)->first();
            if ($this->submitted) {
                return;
            }

            $verify($token, 'quote');
            QuoteAccess::throttle('submit', $validated['email']);
            $metres = $this->jobDistance($distance);

            $this->withJobPhotos('quotes/'.$this->reference, function (array $paths) use ($validated, $metres): void {
                $attributes = [
                    'reference' => $this->reference,
                    'details' => Arr::only($validated, ['firstName', 'lastName', 'email', 'mobile']),
                    'job' => [
                        'services' => $this->services,
                        'description' => $this->description,
                        'productLinks' => array_values(array_filter($this->productLinks, 'filled')),
                        'photos' => $paths,
                        'photoUploadedAt' => array_fill_keys(array_map('basename', $paths), now()->getTimestamp()),
                        'address' => $this->visitAddress(),
                        'metres' => $metres,
                    ],
                ];

                $this->submitted = DB::transaction(function () use ($attributes): QuoteRequest {
                    $quote = new QuoteRequest($attributes);
                    QuoteAccess::register($quote);

                    return $quote;
                });
            });
        });
    }
}
