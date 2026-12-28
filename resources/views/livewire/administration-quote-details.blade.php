@use('App\Actions\QuoteLifecycle')
@use('App\Models\QuoteStage')
@use('Carbon\CarbonImmutable')
@use('Illuminate\Support\Str')

<div class="grid grid-cols-1 gap-6 [--color-accent:var(--color-royal)] [--color-accent-content:var(--color-royal)]">
    @php($printable = $quote->assistance && in_array($stage, [QuoteStage::Provided, QuoteStage::Accepted], true))
    @if ($printable)
        <x-administration-quote-print :$quote />
    @endif
    <header>
        <flux:link :href="route('administration.quotes')" variant="subtle" class="inline-flex min-h-11 items-center gap-2 font-bold text-royal!">
            <flux:icon.arrow-left class="size-5" /> {{ __('Back to quotes') }}
        </flux:link>
        <flux:heading level="1" class="font-display text-3xl! font-extrabold! tracking-tight text-slate-950 @md/page:text-4xl! @3xl/page:text-5xl!">
            {{ __('Quote') }} <span class="text-royal">{{ $quote->customerReference() }}</span>
        </flux:heading>
        <div class="mt-3 flex flex-wrap items-center gap-3">
            <x-administration-quote-status :$quote />
            <span class="text-sm font-medium text-slate-700">{{ $quote->assistance ? __('Created') : __('Received') }} {{ $quote->created_at->timezone('Australia/Melbourne')->format('j F Y, g:i a') }}</span>
        </div>
    </header>

    <x-success-message :message="session('administration.quote.status')" icon="check-circle" />
    <flux:error name="submission" />

    <div class="grid grid-cols-1 items-start gap-5 @3xl/page:grid-cols-[minmax(0,3fr)_minmax(18rem,2fr)] @3xl/page:gap-6 [&_[data-flux-card]]:rounded-2xl [&_[data-flux-card]]:p-5 @3xl/page:[&_[data-flux-card]]:p-6 [&_h2]:font-display [&_h2]:text-2xl! [&_h2]:font-extrabold! [&_h2]:tracking-tight [&_h2]:text-slate-950">
        <div class="grid grid-cols-1 gap-5 @3xl/page:gap-6">
            <x-administration-customer :$details :subject="__('We Build It quote :reference', ['reference' => $quote->customerReference()])" />
            <x-administration-quote-job :$job :directory="'quotes/'.$quote->reference" />
            <flux:card class="grid grid-cols-1 gap-4">
                <flux:heading level="2">{{ __('Messages') }}</flux:heading>
                @forelse ($quote->conversation ?? [] as $entry)
                    <div wire:key="message-{{ $loop->index }}" @class(['grid grid-cols-1 gap-2 rounded-xl p-4', 'bg-blue-50' => $entry['from'] === 'business', 'bg-slate-50' => $entry['from'] === 'customer'])>
                        <p class="text-sm text-slate-700">
                            <strong>{{ $entry['from'] === 'customer' ? $quote->customerName() : __('We Build It') }}</strong>
                            · {{ CarbonImmutable::parse($entry['date'])->timezone('Australia/Melbourne')->format('j M Y, g:i a') }}
                        </p>
                        @if (filled($entry['text']))
                            <p class="wrap-anywhere whitespace-pre-line">{{ $entry['text'] }}</p>
                        @endif
                        @foreach ($entry['links'] ?? [] as $link)
                            @if (Str::startsWith(Str::lower($link), ['https://', 'http://']))
                                <flux:link wire:key="link-{{ $loop->parent->index }}-{{ $loop->index }}" :href="$link" external rel="noopener noreferrer" class="text-royal!">
                                    {{ $link }}<span class="sr-only"> {{ __('(opens in a new tab)') }}</span>
                                </flux:link>
                            @endif
                        @endforeach
                        @if (! empty($entry['photos']))
                            <p>{{ trans_choice('One photo supplied.|:count photos supplied.', count($entry['photos'])) }}</p>
                        @endif
                    </div>
                @empty
                    <p class="text-slate-700">{{ __('No messages yet.') }}</p>
                @endforelse
                @if ($canReply)
                    <x-administration-reply :editing="$action === 'reply'" :preview="$preview['message'] ?? null" :email="$details['email']" />
                @endif
            </flux:card>
        </div>
        <div class="grid grid-cols-1 gap-5 @3xl/page:gap-6">
            <flux:card class="grid grid-cols-1 gap-4">
                <flux:heading level="2" id="review-heading" tabindex="-1">
                    {{ match (true) {
                        $action === 'spam' => __('Move this request to Spam?'),
                        $action === 'restore' => __('Restore this request?'),
                        $stage === QuoteStage::Spam => __('Marked as spam'),
                        $stage === QuoteStage::Response => __('Information requested'),
                        $stage === QuoteStage::Unable => __('Unable to assist'),
                        $action === 'decline' => $preview ? __('Message preview') : __('Unable to assist'),
                        $action === 'information' => $preview ? __('Request preview') : __('Request information'),
                        $action === 'estimate' && $preview => __('Estimate preview'),
                        default => __('Estimate'),
                    } }}
                </flux:heading>
                @if (in_array($action, ['spam', 'restore'], true))
                    <div wire:key="confirm-{{ $action }}" class="grid grid-cols-1 gap-4">
                        <p class="text-slate-700">
                            {{ $action === 'spam'
                                ? __('The customer will lose access to this request. You can restore it from the Spam filter. No email will be sent.')
                                : __('The request will return to Needs attention and the customer will regain access. No email will be sent.') }}
                        </p>
                        <flux:button wire:click="confirmSpamChange" :variant="$action === 'spam' ? 'danger' : 'primary'"
                            class="min-h-12 cursor-pointer rounded-xl! font-display text-base! font-bold!">
                            {{ $action === 'spam' ? __('Move to Spam') : __('Restore request') }}
                        </flux:button>
                        <flux:button wire:click="cancelReview" variant="ghost" class="min-h-11 cursor-pointer font-bold! text-royal!">
                            {{ __('Cancel') }}
                        </flux:button>
                    </div>
                @elseif ($stage === QuoteStage::Spam)
                    <p class="text-slate-700">{{ __('The customer can’t access this request while it’s in Spam.') }}</p>
                    <flux:button wire:click="restoreFromSpam" data-form-action="restore" class="min-h-12 cursor-pointer rounded-xl! border-royal! font-display text-base! font-bold! text-royal! hover:bg-blue-50!">
                        {{ __('Restore request') }}
                    </flux:button>
                @elseif ($stage === QuoteStage::Review && $action !== 'reply' && $preview)
                    <x-quote-review-preview :$action :$preview :email="$details['email']" :metres="$job['metres'] ?? null" />
                @elseif ($stage === QuoteStage::Review && $action !== 'reply' && $reviewVersion)
                    <form wire:key="review-form" wire:submit="previewReview" class="grid grid-cols-1 gap-4 [&_[data-flux-control]:not([data-flux-checkbox])]:min-h-11 [&_[data-flux-control]]:text-base! [&_[data-flux-checkbox]]:mt-0 [&_[data-flux-checkbox]]:self-center [&_[data-flux-checkbox]+[data-flux-label]]:min-h-11">
                        @if ($action === 'decline')
                            <x-decline-reason :$reasons />
                            <flux:textarea wire:model="message" rows="5" maxlength="5000" required
                                :label="__('Message to customer')"
                                description:id="message-hint" error:id="message-error" aria-describedby="message-hint message-error"
                                :description="__('You can edit the suggested message before sending.')" />
                        @elseif ($action === 'information')
                            <flux:textarea wire:model="message" rows="5" maxlength="5000" required
                                :label="__('What information do you need?')"
                                description:id="message-hint" error:id="message-error" aria-describedby="message-hint message-error"
                                :description="__('The customer can reply with a message, photos and product links.')" />
                        @else
                            @include('livewire.estimate-fields', ['metres' => $job['metres'] ?? null])
                        @endif
                        <flux:button type="submit" variant="primary" class="min-h-12 cursor-pointer rounded-xl! bg-sunshine! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
                            {{ match ($action) {
                                'decline' => __('Preview message'),
                                'information' => __('Preview request'),
                                default => __('Preview estimate'),
                            } }}
                        </flux:button>
                        <flux:button type="button" wire:click="cancelReview" variant="ghost" class="min-h-11 cursor-pointer font-bold! text-royal!">
                            {{ __('Cancel') }}
                        </flux:button>
                    </form>
                @elseif ($stage === QuoteStage::Response)
                    <p class="text-slate-700">{{ __('Waiting for the customer to reply.') }}</p>
                @elseif ($stage === QuoteStage::Unable)
                    <p class="text-slate-700">{{ __('Request closed. You can read the message sent to the customer in Messages.') }}</p>
                @elseif ($quote->total() !== null)
                    <x-quote-estimate :minutes="$quote->minutes" :labour="$quote->labourPrice()" :travel="$quote->travel_fee"
                        :metres="$job['metres'] ?? null"
                        :show-deposit="in_array($stage, [QuoteStage::Provided, QuoteStage::Accepted, QuoteStage::AwaitingDeposit], true)" />
                    @if ($stage === QuoteStage::Accepted)
                        <flux:button :href="route('administration.bookings.create', ['quote' => $quote->reference])" variant="primary" icon:trailing="arrow-right"
                            class="min-h-12 rounded-xl! bg-sunshine! font-bold! text-slate-950! hover:bg-yellow-300!">
                            {{ __('Create a booking') }}
                        </flux:button>
                    @endif
                    @if ($printable)
                        @if ($stage === QuoteStage::Provided)
                            @include('livewire.quote-approval')
                        @endif
                        <flux:button x-on:click="window.print()" icon="printer" class="min-h-11 cursor-pointer rounded-xl! border-royal! font-bold! text-royal! hover:bg-blue-50!">
                            {{ __('Print quote') }}
                        </flux:button>
                    @endif
                @else
                    <p class="text-slate-700">{{ $quote->version() ? __('No current estimate.') : __('No estimate sent.') }}</p>
                    @if ($stage === QuoteStage::Review)
                        <flux:button wire:click="prepareEstimate" data-form-action="estimate" variant="primary" class="min-h-12 cursor-pointer rounded-xl! bg-sunshine! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
                            {{ __('Prepare estimate') }}
                        </flux:button>
                        <flux:button wire:click="requestInformation" data-form-action="information" class="min-h-12 cursor-pointer rounded-xl! border-royal! font-display text-base! font-bold! text-royal! hover:bg-blue-50!">
                            {{ __('Request information') }}
                        </flux:button>
                        <flux:button wire:click="unableToAssist" data-form-action="decline" variant="ghost" class="min-h-11 cursor-pointer rounded-xl! font-display text-base! font-bold! text-red-700! hover:bg-red-50!">
                            {{ __('Unable to assist') }}
                        </flux:button>
                        <div class="grid border-t border-slate-200 pt-3">
                            <flux:button wire:click="markAsSpam" data-form-action="spam" variant="ghost" class="min-h-11 cursor-pointer rounded-xl! font-bold! text-slate-700! hover:bg-slate-100!">
                                {{ __('Mark as spam') }}
                            </flux:button>
                        </div>
                    @endif
                @endif
                @if ($action !== 'reply')
                    <flux:error name="review" />
                @endif
                @if ($quote->expires_at && in_array($stage, [QuoteStage::Response, QuoteStage::Provided, QuoteStage::Accepted, QuoteStage::Expired], true))
                    <p class="text-sm text-slate-700">
                        {{ match ($stage) {
                            QuoteStage::Response => __('Response due'),
                            QuoteStage::Expired => __('Expired'),
                            default => __('Valid until'),
                        } }}
                        {{ $quote->expires_at->timezone('Australia/Melbourne')->format('j M Y, g:i a') }}
                    </p>
                @endif
                @if ($quote->feedback)
                    <div class="grid gap-1 border-t border-slate-200 pt-3">
                        <h3 class="font-bold">{{ __('Reason for declining') }}</h3>
                        <p>{{ $quote->feedback['reason'] }}</p>
                        <p class="whitespace-pre-line">{{ $quote->feedback['comment'] }}</p>
                    </div>
                @endif
            </flux:card>
            @if ($quote->assistance)
                <flux:card class="grid grid-cols-1 gap-3 print:hidden!">
                    <flux:heading level="2">{{ __('Assisted quote') }}</flux:heading>
                    @foreach ($quote->assistance as $entry)
                        <div class="grid gap-1 border-t border-slate-200 pt-3">
                            <p class="font-bold">
                                {{ $entry['action'] === 'approved'
                                    ? __('Customer approval recorded') . ' · ' . __(QuoteLifecycle::APPROVAL_METHODS[$entry['method']])
                                    : match ($entry['method']) {
                                        'email' => __('Quote email queued'),
                                        'print' => __('Quote prepared for printing'),
                                        'verbal' => __('Verbal quote recorded'),
                                    } }}
                            </p>
                            <p class="text-sm text-slate-700">{{ $entry['name'] }} · {{ CarbonImmutable::parse($entry['date'])->timezone('Australia/Melbourne')->format('j M Y, g:i a') }}</p>
                            <p class="text-sm">{{ __('Estimate :version', ['version' => $entry['version']]) }} · {{ '$'.$quote->versions[$entry['version'] - 1]['total'] }}</p>
                            @if ($entry['notes'] !== '')
                                <p class="whitespace-pre-line">{{ $entry['notes'] }}</p>
                            @endif
                        </div>
                    @endforeach
                </flux:card>
            @endif
            @if ($previousEstimates = $quote->previousEstimates())
                <flux:card>
                    <flux:accordion>
                        <flux:accordion.item>
                            <flux:accordion.heading class="min-h-11 cursor-pointer font-display text-xl! font-extrabold! text-slate-950">
                                {{ __('Previous estimates') }}
                            </flux:accordion.heading>
                            <flux:accordion.content class="grid grid-cols-1 gap-5 wrap-anywhere">
                                @foreach (array_reverse($previousEstimates) as $estimate)
                                    <div class="grid grid-cols-1 gap-3 border-t border-slate-200 pt-4 text-base text-slate-950">
                                        <h3 class="font-bold">
                                            {{ CarbonImmutable::parse($estimate['date'])->timezone('Australia/Melbourne')->format('j F Y, g:i a') }}
                                        </h3>
                                        <p class="whitespace-pre-line">{{ $estimate['job']['description'] }}</p>
                                        <p class="text-sm text-slate-700">{{ $estimate['job']['address'] }}</p>
                                        <x-quote-estimate :minutes="$estimate['minutes']" :travel="$estimate['travel']"
                                            :labour="$estimate['labour'] ?? ($estimate['total'] - $estimate['travel'])"
                                            :metres="$estimate['job']['metres'] ?? null" />
                                    </div>
                                @endforeach
                            </flux:accordion.content>
                        </flux:accordion.item>
                    </flux:accordion>
                </flux:card>
            @endif
            @if ($booking = $quote->booking)
                <flux:card class="grid grid-cols-1 gap-3">
                    <flux:heading level="2">{{ __('Linked booking') }}</flux:heading>
                    <p class="font-bold">{{ $booking->customerReference() }}</p>
                    <p>{{ $booking->stage->label() }}</p>
                    @if ($booking->starts_at)
                        <p>{{ $booking->starts_at->timezone('Australia/Melbourne')->format('l j F Y, g:i a') }}</p>
                    @endif
                    <flux:button :href="route('administration.bookings.show', $booking)" icon:trailing="arrow-right"
                        class="min-h-12 rounded-xl! border-royal! font-display text-base! font-bold! text-royal! hover:bg-blue-50!">
                        {{ __('View booking') }}
                    </flux:button>
                </flux:card>
            @endif
        </div>
    </div>
</div>

@include('partials.form-error-focus')
@include('partials.return-action-focus', ['cancelMethod' => 'cancelReview'])
