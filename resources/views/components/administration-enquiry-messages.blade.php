@props(['enquiry'])

@use('Carbon\CarbonImmutable')
@use('Illuminate\Support\Str')

@php($customer = $enquiry->customerName())

@foreach ($enquiry->messages() as $entry)
    @php($date = CarbonImmutable::parse($entry['date'])->timezone('Australia/Melbourne')->format('j F Y, g:i a'))
    @if ($entry['from'] === 'system')
        <p wire:key="notice-{{ $loop->index }}" class="text-sm text-slate-700">{{ $entry['text'] }} · {{ $date }}</p>
    @else
        <div wire:key="message-{{ $loop->index }}" @class(['grid grid-cols-1 gap-2 rounded-xl p-4', 'bg-blue-50' => $entry['from'] === 'business', 'bg-slate-50' => $entry['from'] === 'customer'])>
            <p class="text-sm text-slate-700">
                <strong>{{ $entry['from'] === 'customer' ? $customer : __('We Build It') }}</strong> · {{ $date }}
            </p>
            <p class="whitespace-pre-line">{{ $entry['text'] }}</p>
            @foreach ($entry['links'] as $link)
                @if (Str::startsWith(Str::lower($link), ['https://', 'http://']))
                    <flux:link :href="$link" external rel="noopener noreferrer" class="text-royal!">
                        {{ $link }}<span class="sr-only"> {{ __('(opens in a new tab)') }}</span>
                    </flux:link>
                @endif
            @endforeach
            @if ($entry['photos'])
                <x-administration-job-photos :job="$entry" :directory="'enquiries/'.$enquiry->reference" :name="'enquiry-photos-'.$loop->index" />
            @endif
        </div>
    @endif
@endforeach
