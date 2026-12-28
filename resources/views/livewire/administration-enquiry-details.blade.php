@use('App\Models\BookingRequest')
@use('App\Models\QuoteRequest')

<div class="grid grid-cols-1 gap-6 [--color-accent:var(--color-royal)] [--color-accent-content:var(--color-royal)]">
    <header>
        <flux:link :href="route('administration.enquiries')" variant="subtle" class="inline-flex min-h-11 items-center gap-2 font-bold text-royal!">
            <flux:icon.arrow-left class="size-5" /> {{ __('Back to enquiries') }}
        </flux:link>
        <flux:heading level="1" class="font-display text-3xl! font-extrabold! tracking-tight text-slate-950 @md/page:text-4xl! @3xl/page:text-5xl!">
            {{ __('Enquiry') }} <span class="text-royal">{{ $enquiry->customerReference() }}</span>
        </flux:heading>
        <div class="mt-3 flex flex-wrap items-center gap-3">
            <x-administration-enquiry-status :$enquiry />
            <span class="text-sm font-medium text-slate-700">{{ __('Received') }} {{ $enquiry->created_at->timezone('Australia/Melbourne')->format('j F Y, g:i a') }}</span>
        </div>
    </header>
    <x-success-message :message="session('administration.enquiry.status')" icon="check-circle" />
    <div class="grid grid-cols-1 items-start gap-5 @3xl/page:grid-cols-[minmax(0,3fr)_minmax(18rem,2fr)] @3xl/page:gap-6 [&_[data-flux-card]]:rounded-2xl [&_[data-flux-card]]:p-5 @3xl/page:[&_[data-flux-card]]:p-6 [&_h2]:font-display [&_h2]:text-2xl! [&_h2]:font-extrabold! [&_h2]:tracking-tight [&_h2]:text-slate-950">
        <flux:card class="grid grid-cols-1 gap-4">
            <flux:heading level="2">{{ $enquiry->subject }}</flux:heading>
            <x-administration-enquiry-messages :$enquiry />
            <flux:error name="submission" />
            @if (in_array($action, ['resolve', 'spam', 'restore'], true))
                <div wire:key="confirm-{{ $action }}" class="grid grid-cols-1 gap-4 border-t border-slate-200 pt-4">
                    <flux:heading level="3" id="confirm-heading" tabindex="-1">
                        {{ match ($action) {
                            'resolve' => __('Mark this enquiry as resolved?'),
                            'spam' => __('Move this enquiry to Spam?'),
                            'restore' => __('Restore this enquiry?'),
                        } }}
                    </flux:heading>
                    @if ($action === 'resolve')
                        <p class="wrap-anywhere text-slate-700">
                            {{ __('We’ll email') }} <strong>{{ $enquiry->details['email'] }}</strong>
                            {{ __('to let them know. Reminders will stop and the customer can reopen the enquiry within 30 days.') }}
                        </p>
                        <flux:button wire:click="confirmResolution" variant="primary" class="min-h-12 cursor-pointer rounded-xl! bg-sunshine! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
                            {{ __('Resolve and notify customer') }}
                        </flux:button>
                    @else
                        <p class="text-slate-700">
                            {{ match (true) {
                                $action === 'spam' => __('The customer will lose access and reminders will stop. You can restore this enquiry from the Spam filter.'),
                                (bool) $enquiry->resolved_at => __('The customer will regain access. The enquiry will stay resolved with its original reopening deadline.'),
                                default => __('The enquiry will return to Needs attention and the customer will regain access. Reminders will stay off.'),
                            } }}
                            {{ __('No email will be sent.') }}
                        </p>
                        <flux:button wire:click="confirmSpamChange" :variant="$action === 'spam' ? 'danger' : 'primary'"
                            class="min-h-12 cursor-pointer rounded-xl! font-display text-base! font-bold!">
                            {{ $action === 'spam' ? __('Move to Spam') : __('Restore enquiry') }}
                        </flux:button>
                    @endif
                    <flux:button wire:click="cancelReview" variant="ghost" class="min-h-11 cursor-pointer font-bold! text-royal!">
                        {{ __('Cancel') }}
                    </flux:button>
                </div>
            @elseif ($enquiry->canRestoreFromSpam())
                <p class="text-slate-700">{{ __('The customer can’t access this enquiry while it’s in Spam.') }}</p>
                <flux:button wire:click="restoreFromSpam" data-form-action="restore" class="min-h-12 cursor-pointer rounded-xl! border-royal! font-display text-base! font-bold! text-royal! hover:bg-blue-50!">
                    {{ __('Restore enquiry') }}
                </flux:button>
            @else
                @if ($enquiry->canReplyAsBusiness())
                    <x-administration-reply :editing="$action === 'reply'" :$preview :email="$enquiry->details['email']" can-resolve />
                    @if ($action === null)
                        <flux:button wire:click="markAsResolved" data-form-action="resolve" class="min-h-12 cursor-pointer rounded-xl! border-royal! font-display text-base! font-bold! text-royal! hover:bg-blue-50!">
                            {{ __('Mark as resolved') }}
                        </flux:button>
                    @endif
                @endif
                @if ($action === null && $enquiry->canMarkAsSpam())
                    <div class="grid border-t border-slate-200 pt-3">
                        <flux:button wire:click="markAsSpam" data-form-action="spam" variant="ghost" class="min-h-11 cursor-pointer rounded-xl! font-bold! text-slate-700! hover:bg-slate-100!">
                            {{ __('Mark as spam') }}
                        </flux:button>
                    </div>
                @endif
            @endif
        </flux:card>
        <div class="grid grid-cols-1 gap-5 @3xl/page:gap-6">
            <x-administration-customer :details="$enquiry->details" :subject="__('We Build It enquiry :reference', ['reference' => $enquiry->customerReference()])" />
            @if ($enquiry->related_reference)
                <flux:card class="grid grid-cols-1 gap-3">
                    <flux:heading level="2">{{ __('Related reference') }}</flux:heading>
                    <p>{{ $enquiry->related_reference }}</p>
                    @if ($related)
                        <flux:button :href="route($related instanceof BookingRequest ? 'administration.bookings.show' : 'administration.quotes.show', $related)"
                            icon:trailing="arrow-right" class="min-h-12 rounded-xl! border-royal! font-display text-base! font-bold! text-royal! hover:bg-blue-50!">
                            {{ $related instanceof QuoteRequest ? __('View quote') : __('View booking') }}
                        </flux:button>
                    @else
                        <p class="text-sm text-slate-700">{{ __('No matching booking or quote found.') }}</p>
                    @endif
                </flux:card>
            @endif
        </div>
    </div>
</div>

@include('partials.form-error-focus')
@include('partials.return-action-focus', ['cancelMethod' => 'cancelReview'])
