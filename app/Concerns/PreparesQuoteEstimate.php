<?php

namespace App\Concerns;

use App\Models\BookingRequest;
use Illuminate\Validation\ValidationException;

trait PreparesQuoteEstimate
{
    public int $minutes = 60;

    public bool $customLabour = false;

    public string $labour = '';

    public string $travel = '';

    public string $message = '';

    public function updatedCustomLabour(): void
    {
        $this->reset('labour');
        $this->resetValidation('labour');
    }

    /** @return array{minutes: int, labour: int, travel: int} */
    private function estimatePrice(): array
    {
        $this->validate([
            'minutes' => ['required', 'integer', 'between:60,600', 'multiple_of:30'],
            'labour' => ['exclude_unless:customLabour,true', 'required', 'integer', 'between:0,65535'],
            'travel' => ['required', 'integer', 'between:0,65535'],
        ], [
            'travel.required' => __('Enter a travel charge. Enter 0 for free travel.'),
            'labour.required' => __('Enter a custom labour price.'),
            'labour.integer' => __('Enter the labour price in whole dollars.'),
            'travel.integer' => __('Enter the travel charge in whole dollars.'),
        ]);

        $labour = $this->customLabour ? (int) $this->labour : BookingRequest::labourFor($this->minutes);
        if ($labour + (int) $this->travel < BookingRequest::DEPOSIT) {
            throw ValidationException::withMessages(['labour' => __('The total must cover the $20 deposit.')]);
        }

        return ['minutes' => $this->minutes, 'labour' => $labour, 'travel' => (int) $this->travel];
    }
}
