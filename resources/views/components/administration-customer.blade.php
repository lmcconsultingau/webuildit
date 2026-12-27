@props(['details', 'subject'])

@php
    $phone = preg_replace('/[^\d+]/', '', $details['mobile'] ?? '');
    $email = $details['email'] ?? '';
@endphp

<flux:card class="grid grid-cols-1 gap-3">
    <flux:heading level="2">{{ __('Customer') }}</flux:heading>
    <div class="grid gap-1">
        <p class="text-lg font-bold">{{ trim($details['firstName'].' '.$details['lastName']) }}</p>
        @if ($phone)
            <a href="tel:{{ $phone }}" class="flex min-h-10 items-center gap-3 font-semibold text-royal hover:underline">
                <flux:icon.phone class="size-5 shrink-0" />
                {{ preg_replace('/^\+614(\d{2})(\d{3})(\d{3})$/', '04$1 $2 $3', $phone) }}
            </a>
        @endif
        @if ($email)
            <a href="mailto:{{ str_replace('%40', '@', rawurlencode($email)) }}?subject={{ rawurlencode($subject) }}"
                class="flex min-h-10 items-center gap-3 font-semibold text-royal hover:underline">
                <flux:icon.envelope class="size-5 shrink-0" />
                <span>{{ $email }}</span>
            </a>
        @endif
    </div>
</flux:card>
