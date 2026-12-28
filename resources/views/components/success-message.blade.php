@props(['message', 'icon' => null])

@if ($message)
    <flux:callout variant="success" :icon="$icon" role="status" aria-labelledby="success-message" tabindex="-1" autofocus>
        <flux:callout.heading id="success-message" class="text-green-800!">{{ $message }}</flux:callout.heading>
    </flux:callout>
@endif
