@props(['label', 'resetOn' => []])

@php($name = $attributes->get('wire:model'))

<flux:field variant="inline"
    x-init="@js($resetOn).forEach(field => $watch('$wire.' + field, () => $wire.{{ $name }} = false))">
    <flux:checkbox {{ $attributes }} aria-describedby="{{ $name }}-error" />
    <flux:label>{{ $label }}</flux:label>
    <flux:error :name="$name" id="{{ $name }}-error" />
</flux:field>
