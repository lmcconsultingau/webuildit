<?php

namespace App\Concerns;

use App\Actions\BookingTravelDistance;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;

trait HandlesJobDetails
{
    use HandlesAttachments;

    /** @var list<string> */
    public array $services = [];

    public string $description = '';

    public string $address = '';

    public bool $manualAddress = false;

    public string $suburb = '';

    public string $postcode = '';

    /** @var list<string> */
    protected array $suggestions = [];

    public function updatedManualAddress(): void
    {
        $this->resetValidation(['address', 'suburb', 'postcode']);
        $this->suggestions = [];

        if (! $this->manualAddress) {
            $this->address = $this->formattedManualAddress();

            return;
        }

        $locality = $this->manualLocality();
        if ($locality !== '' && ($this->address === $locality || str_ends_with($this->address, ', '.$locality))) {
            $this->address = $this->address === $locality ? '' : Str::beforeLast($this->address, ', '.$locality);

            return;
        }

        $this->reset('suburb', 'postcode');
        $address = preg_replace('/[,\s]+Australia$/i', '', trim($this->address));
        $pattern = '/^(?<street>.+?),\s*
            (?<suburb>[\p{L}][\p{L} .’\'-]*?)
            (?:[,\s]+(?:VIC|Victoria))?
            (?:[,\s]+(?<postcode>\d{4}))?$/iux';

        if (preg_match($pattern, $address, $parts)) {
            $this->address = trim($parts['street']);
            $this->suburb = trim($parts['suburb']);
            $this->postcode = $parts['postcode'] ?? '';
        }
    }

    private function formattedManualAddress(): string
    {
        return implode(', ', array_filter([trim($this->address), $this->manualLocality()], 'filled'));
    }

    private function manualLocality(): string
    {
        $suburb = trim($this->suburb);
        $postcode = trim($this->postcode);

        if ($suburb === '' && $postcode === '') {
            return '';
        }

        return trim("{$suburb} VIC {$postcode}").', Australia';
    }

    public function updatedAddress(): void
    {
        $key = config('services.google.places_key');
        $input = trim($this->address);

        if ($this->manualAddress || ! $this->offersSuggestions() || mb_strlen($input) < 4 || mb_strlen($input) > 255) {
            return;
        }

        $limit = 'booking-address:'.request()->ip();

        if (RateLimiter::tooManyAttempts($limit, 60)) {
            return;
        }

        RateLimiter::hit($limit);

        try {
            $response = Http::connectTimeout(2)->timeout(4)->withHeaders([
                'X-Goog-Api-Key' => $key,
                'X-Goog-FieldMask' => 'suggestions.placePrediction.text.text',
            ])->post('https://places.googleapis.com/v1/places:autocomplete', [
                'input' => $input,
                'includedRegionCodes' => ['au'],
                'includedPrimaryTypes' => ['street_address', 'premise', 'subpremise'],
                'languageCode' => 'en-AU',
            ]);
        } catch (ConnectionException) {
            return;
        }

        if ($response->successful()) {
            foreach ($response->collect('suggestions')->pluck('placePrediction.text.text') as $address) {
                if (is_string($address) && filled($address)) {
                    $this->suggestions[] = $address;
                }
            }
        }
    }

    #[Computed]
    public function visitAddress(): string
    {
        return $this->manualAddress ? $this->formattedManualAddress() : $this->address;
    }

    private function jobDistance(BookingTravelDistance $distance): ?int
    {
        $metres = $distance($this->visitAddress());

        if ($metres === null && ! $this->manualAddress) {
            $this->manualAddress = true;
            $this->updatedManualAddress();
            $this->validate($this->addressRules());
        }

        return $metres;
    }

    /** @return array<string, list<string>> */
    protected function jobRules(): array
    {
        return [
            'services' => ['required', 'array', 'in:flatpack,setup'],
            'description' => ['required', 'string'],
        ] + $this->attachmentRules() + $this->addressRules();
    }

    /** @return array<string, list<string>> */
    private function addressRules(): array
    {
        return [
            'address' => ['required', 'string', 'max:255', 'regex:/\d[\p{L}\d\/-]*\s+\p{L}/u'],
            'suburb' => ['exclude_unless:manualAddress,true', 'required', 'string', 'regex:/\p{L}/u'],
            'postcode' => ['exclude_unless:manualAddress,true', 'required', 'digits:4'],
            'manualAddress' => ['boolean'],
        ];
    }

    /** @return array<string, string> */
    protected function jobMessages(): array
    {
        return [
            'services.required' => __('Choose one or both services.'),
            'description.required' => __('Tell us what you need assembled or set up.'),
            'address.regex' => __('Include the street number and street name.'),
            'suburb.required' => __('Enter your suburb.'),
            'suburb.regex' => __('Enter the name of your suburb.'),
            'postcode.required' => __('Enter your postcode.'),
            'postcode.digits' => __('Enter a four digit postcode.'),
        ] + $this->attachmentMessages();
    }
}
