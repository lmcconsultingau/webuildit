@props(['job', 'directory', 'name' => 'job-photos'])

@use('Illuminate\Support\Facades\URL')

@php
    $photos = [];
    foreach ($job['photos'] ?? [] as $path) {
        if (dirname($path) === $directory && preg_match('/^[a-zA-Z0-9]+\.[a-zA-Z0-9]+$/D', basename($path))) {
            $photos[] = URL::temporarySignedRoute('job-photos.show', now()->addMinutes(10), ['path' => $path]);
        }
    }
@endphp

@if ($photos)
    <div x-data="{ current: 0 }">
        <h3 class="mb-3 font-bold">{{ __('Job photos') }}</h3>
        <div class="flex flex-wrap gap-3">
            @foreach ($photos as $url)
                <flux:modal.trigger :name="$name" wire:key="{{ $name }}-thumbnail-{{ $loop->index }}">
                    <button type="button" x-on:click="current = {{ $loop->index }}" class="size-24 cursor-zoom-in overflow-hidden rounded-xl bg-blue-50 hover:ring-2 hover:ring-royal focus-visible:ring-2 focus-visible:ring-royal">
                        <img src="{{ $url }}" class="size-full object-cover" alt="{{ __('View job photo :number', ['number' => $loop->iteration]) }}">
                    </button>
                </flux:modal.trigger>
            @endforeach
        </div>
        <flux:modal :name="$name" class="w-full min-w-0! max-w-[min(56rem,94%)]! rounded-2xl! p-4! sm:p-6! [&_button:enabled]:cursor-pointer"
            x-init="$el.querySelector('dialog').setAttribute('aria-labelledby', '{{ $name }}-title')">
            <flux:heading id="{{ $name }}-title" level="2" tabindex="-1" autofocus class="mb-4 pr-10" aria-live="polite">
                {{ __('Photo') }} <span x-text="current + 1"></span> {{ __('of') }} {{ count($photos) }}
            </flux:heading>
            @foreach ($photos as $url)
                <img wire:key="{{ $name }}-preview-{{ $loop->index }}" x-show="current === {{ $loop->index }}" src="{{ $url }}"
                    class="max-h-[62dvh] w-full rounded-xl object-contain" alt="{{ __('Job photo :number', ['number' => $loop->iteration]) }}">
            @endforeach
            @if (count($photos) > 1)
                <div class="mt-4 flex justify-between gap-2"
                    x-on:click.capture="if ($event.target.closest('[aria-disabled=true]')) $event.stopPropagation()">
                    <flux:button icon="chevron-left" x-on:click="current--" x-bind:aria-disabled="current === 0" class="min-h-11 cursor-pointer border-royal! text-royal! aria-disabled:cursor-not-allowed! aria-disabled:opacity-50">{{ __('Previous') }}</flux:button>
                    <flux:button icon:trailing="chevron-right" x-on:click="current++" x-bind:aria-disabled="current === {{ count($photos) - 1 }}" class="min-h-11 cursor-pointer border-royal! text-royal! aria-disabled:cursor-not-allowed! aria-disabled:opacity-50">{{ __('Next') }}</flux:button>
                </div>
            @endif
        </flux:modal>
    </div>
@elseif ($job['photosExpired'] ?? false)
    <p class="text-slate-600">{{ __('The job photos expired after 90 days and have been deleted.') }}</p>
@endif
