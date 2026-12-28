@use('App\Models\BookingRequest')
@use('App\Models\QuoteStage')
@use('App\Actions\QuoteLifecycle')
@use('Carbon\CarbonImmutable')

<div>
    <x-request-header :title="__('Your')" :highlight="__('quote.')" />
    <div class="mx-auto grid w-[90%] max-w-5xl grid-cols-1 gap-6 py-7 [--color-accent-content:var(--color-royal)] @3xl/page:gap-8 @3xl/page:py-10">
        @if (! $quote)
            <flux:heading level="2" class="font-display text-3xl! font-extrabold!">{{ __('Need a new link?') }}</flux:heading>
            @if ($sent)
                <p wire:key="quote-link-sent" role="status" tabindex="-1" x-init="$nextTick(() => $el.focus())">
                    {{ __('If this request is still available, we’ve sent a new link to the original email address. Check your junk folder too.') }}
                </p>
            @else
                <p>{{ __('For your privacy, you’ll need a current link from your email. Requesting a new link won’t extend your quote or verification deadline.') }}</p>
                <flux:button wire:click="resend" variant="primary" class="min-h-12 cursor-pointer justify-self-start rounded-xl! bg-sunshine! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
                    {{ __('Email a new link') }}
                </flux:button>
                <flux:error name="submission" />
            @endif
            <flux:link :href="route('quote')" class="w-fit text-royal!">{{ __('Request a new quote') }}</flux:link>
        @elseif ($stage === QuoteStage::Verification)
            <flux:heading level="2" class="font-display text-3xl! font-extrabold!">{{ __('Confirm your request') }}</flux:heading>
            <p>{{ __('Did you request a quote for :service? Confirm your email so we can review your request. If this wasn’t you, close this page.', ['service' => $quote->serviceNames()]) }}</p>
            <p>{{ $quote->customerReference() }} · {{ __('Confirm by') }} {{ $quote->expires_at->timezone('Australia/Melbourne')->format('j F Y, g:i a') }}</p>
            <flux:button wire:click="verifyEmail" variant="primary" class="min-h-12 cursor-pointer justify-self-start rounded-xl! bg-sunshine! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
                {{ __('Confirm my request') }}
            </flux:button>
        @else
            <x-success-message :message="session('quote.updated')" icon="check-circle" />
            <x-account-quote :quote="$quote" detail />
            <div class="grid min-w-0 grid-cols-1 gap-6 @3xl/page:grid-cols-2 @3xl/page:gap-10">
                <section class="grid min-w-0 content-start gap-3 wrap-anywhere">
                    <flux:heading level="2" class="font-display text-2xl! font-extrabold!">{{ __('Your job') }}</flux:heading>
                    <p class="whitespace-pre-line">{{ $quote->job['description'] }}</p>
                    @foreach ($quote->job['productLinks'] as $link)
                        <flux:link :href="$link" external rel="noopener noreferrer" class="text-royal!">
                            {{ $link }}<span class="sr-only"> {{ __('(opens in a new tab)') }}</span>
                        </flux:link>
                    @endforeach
                    @if ($quote->job['photos'])
                        <div class="flex flex-wrap gap-3">
                            @foreach ($quote->job['photos'] as $path)
                                @php($url = URL::temporarySignedRoute('job-photos.show', now()->addMinutes(10), ['path' => $path]))
                                <a href="{{ $url }}" target="_blank" rel="noopener noreferrer">
                                    <img class="size-24 rounded-xl object-cover" src="{{ $url }}" alt="{{ __('View job photo :number in a new tab', ['number' => $loop->iteration]) }}">
                                </a>
                            @endforeach
                        </div>
                    @endif
                </section>
                @if ($quote->total() !== null)
                    <section class="grid content-start gap-3">
                        <flux:heading level="2" class="font-display text-2xl! font-extrabold!">{{ __('Your estimate') }}</flux:heading>
                        <x-quote-estimate :minutes="$quote->minutes" :labour="$quote->labourPrice()" :travel="$quote->travel_fee"
                            :show-deposit="in_array($stage, [QuoteStage::Provided, QuoteStage::Accepted, QuoteStage::AwaitingDeposit], true)" />
                        <p>{{ __('We charge for time worked, with a one hour minimum. We’ll ask before working beyond your booked time.') }}</p>
                        <flux:link :href="route('pricing')" class="w-fit text-royal!">{{ __('How pricing works') }}</flux:link>
                    </section>
                @endif
            </div>
            @if ($previousEstimates = $quote->previousEstimates())
                <flux:accordion>
                    <flux:accordion.item>
                        <flux:accordion.heading class="min-h-12 font-display text-xl! font-bold!">{{ __('Previous estimates') }}</flux:accordion.heading>
                        <flux:accordion.content class="grid gap-4 wrap-anywhere">
                            @foreach ($previousEstimates as $estimate)
                                <div class="grid gap-1 text-base text-slate-800">
                                    <strong>{{ CarbonImmutable::parse($estimate['date'])->timezone('Australia/Melbourne')->format('j F Y') }} · {{ '$'.$estimate['total'] }}</strong>
                                    <p>{{ $estimate['job']['description'] }} · {{ $estimate['job']['address'] }}</p>
                                    <p>{{ BookingRequest::durationFor($estimate['minutes']) }} · {{ $estimate['travel'] ? __('Includes $:travel for travel', ['travel' => $estimate['travel']]) : __('Free travel') }}</p>
                                    <p>{{ $estimate['note'] }}</p>
                                </div>
                            @endforeach
                        </flux:accordion.content>
                    </flux:accordion.item>
                </flux:accordion>
            @endif
            @if ($quote->conversation)
                <section class="grid gap-3 wrap-anywhere">
                    <flux:heading level="2" class="font-display text-2xl! font-extrabold!">{{ __('Messages') }}</flux:heading>
                    @foreach ($quote->conversation as $entry)
                        <div @class(['rounded-xl p-4', 'bg-blue-50' => $entry['from'] === 'business', 'bg-slate-50' => $entry['from'] === 'customer'])>
                            <p class="mb-1 text-sm text-slate-700"><strong>{{ $entry['from'] === 'customer' ? __('You') : __('We Build It') }}</strong> · {{ CarbonImmutable::parse($entry['date'])->timezone('Australia/Melbourne')->format('j F Y, g:i a') }}</p>
                            <p class="whitespace-pre-line">{{ $entry['text'] }}</p>
                            @foreach ($entry['links'] as $link)
                                <p><flux:link :href="$link" external rel="noopener noreferrer" class="text-royal!">{{ $link }}<span class="sr-only"> {{ __('(opens in a new tab)') }}</span></flux:link></p>
                            @endforeach
                            @if ($entry['photos'])
                                <p>{{ trans_choice('One photo supplied.|:count photos supplied.', count($entry['photos'])) }}</p>
                            @endif
                        </div>
                    @endforeach
                </section>
            @endif
            @if (! $action && $options)
                <div class="grid gap-3 border-t border-slate-300 pt-6 @3xl/page:flex @3xl/page:flex-wrap">
                    @foreach ($options as $key => $label)
                        <flux:button wire:click="start('{{ $key }}')" data-form-action="{{ $key }}" variant="outline"
                            @class(['h-auto! min-h-12 cursor-pointer rounded-xl! py-2! font-display text-base! font-bold! whitespace-normal!',
                                'border-sunshine! bg-sunshine! text-slate-950! hover:bg-yellow-300!' => in_array($key, ['accept', 'respond']),
                                'border-royal! text-royal! hover:bg-blue-50!' => ! in_array($key, ['accept', 'respond'])])>
                            {{ $label }}
                        </flux:button>
                    @endforeach
                </div>
            @endif
            @if (auth()->user()?->hasVerifiedEmail() && ! $action)
                <flux:link :href="route('dashboard', ['tab' => 'quotes'])" class="w-fit text-royal!">{{ __('Back to My account') }}</flux:link>
            @endif
        @endif
    </div>

    @if ($quote && $action)
        <x-request-form id="quote-response" wire:key="quote-{{ $action }}" submit="submit" x-data="{ oversizedPhotos: [] }">
            <flux:heading level="2" id="quote-action" tabindex="-1" class="font-display text-3xl! font-extrabold!">{{ $options[$action] ?? __('Quote updated') }}</flux:heading>
            @if ($action === 'accept')
                <p>{{ __('Your estimated total is $:total. Next, choose your visit time and pay the $20 deposit to confirm. Accepting alone doesn’t reserve a time.', ['total' => $quote->total()]) }}</p>
            @elseif ($action === 'withdraw')
                <p>{{ __('This will close your request. There’s no fee to withdraw.') }}</p>
            @else
                @if ($action === 'decline')
                    <flux:select wire:model="reason" :label="__('Reason (optional)')" :placeholder="__('Choose a reason')">
                        @foreach (QuoteLifecycle::REASONS as $reasonLabel)
                            <flux:select.option :value="$reasonLabel">{{ $reasonLabel }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @elseif ($action === 'revise')
                    <p>{{ __('We’ll review your updated details and prepare a new estimate. You won’t be able to accept the previous estimate.') }}</p>
                    @include('livewire.job-fields')
                    @include('livewire.address-fields', ['forVisit' => false])
                @endif
                <flux:textarea wire:model="message" :label="match ($action) {
                    'ask' => __('Your question'), 'respond' => __('Your reply'),
                    'revise' => __('Changes to the job or duration (optional)'), default => __('Comment (optional)'),
                }" rows="3" maxlength="5000" :required="in_array($action, ['ask', 'respond'], true)"
                    error:id="message-error" aria-describedby="message-error" />
                @if ($action === 'respond')
                    @include('livewire.job-fields', ['attachmentsOnly' => true])
                @endif
            @endif
            <flux:error name="submission" />
            <div class="grid gap-4 @3xl/page:flex @3xl/page:items-center">
                <flux:button type="button" wire:click="cancel" class="min-h-12 cursor-pointer rounded-xl! border-royal! text-base! text-royal!">{{ __('Go back') }}</flux:button>
                @include('livewire.request-submit', [
                    'showJobFeedback' => in_array($action, ['revise', 'respond']),
                    'submitLabel' => match ($action) {
                        'accept' => __('Accept and continue'), 'withdraw' => __('Confirm withdrawal'), 'decline' => __('Confirm decline'),
                        default => $options[$action] ?? __('Submit'),
                    },
                ])
            </div>
        </x-request-form>
    @endif
</div>

@include('partials.return-action-focus', ['cancelMethod' => 'cancel'])
