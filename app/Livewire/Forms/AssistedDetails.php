<?php

namespace App\Livewire\Forms;

class AssistedDetails extends BookingDetails
{
    public const bool EMAIL_REQUIRED = false;

    /** @return array<string, string> */
    protected function messages(): array
    {
        return [
            'firstName.required' => __('Enter the customer’s first name.'),
            'lastName.required' => __('Enter the customer’s last name.'),
            'mobile.required' => __('Enter the customer’s mobile number.'),
        ] + parent::messages();
    }
}
