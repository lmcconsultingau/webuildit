@props(['job', 'directory'])
@use('App\Models\QuoteRequest')
@use('Illuminate\Support\Str')

<flux:card class="grid grid-cols-1 gap-4">
    <flux:heading level="2">{{ __('Job details') }}</flux:heading>
    <div>
        <p class="font-bold">{{ QuoteRequest::serviceNamesFor($job['services']) }}</p>
        <p class="mt-1 whitespace-pre-line">{{ $job['description'] }}</p>
    </div>
    <div class="flex items-start gap-3">
        <flux:icon.map-pin class="mt-0.5 size-5 shrink-0 text-royal" />
        <div>
            <p>{{ $job['address'] }}</p>
            @if (isset($job['metres']))
                <p class="mt-1 text-sm text-slate-700">{{ __(':distance km from Lovely Banks', ['distance' => number_format($job['metres'] / 1000, 1)]) }}</p>
            @endif
        </div>
    </div>
    @foreach ($job['productLinks'] ?? [] as $link)
        @if (Str::startsWith(Str::lower($link), ['https://', 'http://']))
            <flux:link wire:key="product-{{ $loop->index }}" :href="$link" external rel="noopener noreferrer" class="w-fit text-royal!">
                {{ __('Product link :number', ['number' => $loop->iteration]) }} ({{ parse_url($link, PHP_URL_HOST) }})
                <span class="sr-only">{{ __('(opens in a new tab)') }}</span>
            </flux:link>
        @endif
    @endforeach
    <x-administration-job-photos :$job :$directory />
    {{ $slot }}
</flux:card>
