<?php

namespace App\Livewire\Forms;

use Livewire\Form;

class ContactDetails extends Form
{
    public const bool MOBILE_REQUIRED = false;

    public const bool EMAIL_REQUIRED = true;

    public string $firstName = '';

    public string $lastName = '';

    public string $email = '';

    public string $mobile = '';

    /** @return array<string, list<string>> */
    protected function rules(): array
    {
        return [
            'firstName' => ['required', 'string', 'max:100'],
            'lastName' => ['required', 'string', 'max:100'],
            'email' => [static::EMAIL_REQUIRED ? 'required' : 'nullable', 'email', 'max:255'],
            'mobile' => static::mobileRules(),
        ];
    }

    /** @return list<string> */
    public static function mobileRules(): array
    {
        return [static::MOBILE_REQUIRED ? 'required' : 'nullable', 'regex:/^\+614[0-9]{8}$/D'];
    }

    public static function normaliseMobile(string $number): string
    {
        $mobile = str_replace([' ', '-', '(', ')'], '', trim($number));

        return str_starts_with($mobile, '04') ? '+61'.substr($mobile, 1) : $mobile;
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return [
            'firstName.required' => __('Enter your first name.'),
            'lastName.required' => __('Enter your last name.'),
            'email.required' => __('Enter your email address.'),
            'email.email' => __('Enter a valid email address.'),
            'mobile.required' => __('Enter your mobile number.'),
            'mobile.regex' => __('Enter an Australian mobile number starting with 04 or +614.'),
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function prepareForValidation(mixed $attributes): array
    {
        $attributes['mobile'] = self::normaliseMobile($this->mobile);

        return $attributes;
    }
}
