@use('App\Models\EnquiryStage')
@use('Carbon\CarbonImmutable')

<div>
    <x-request-header :title="__('Your')" :highlight="__('enquiry.')" />
    <div class="mx-auto grid w-[90%] max-w-5xl grid-cols-1 gap-6 py-7 [--color-accent-content:var(--color-royal)] @3xl/page:gap-8 @3xl/page:py-10">
        @if (! $enquiry)
            <flux:heading level="2" class="font-display text-3xl! font-extrabold!">{{ __('Need a new link?') }}</flux:heading>
            @if ($sent)
                <p wire:key="enquiry-link-sent" role="status" tabindex="-1" x-init="$nextTick(() => $el.focus())">
                    {{ __('If this enquiry is still available, we’ve sent a link to the original email address. Check your junk folder too.') }}
                </p>
            @else
                <p>{{ __('To see your messages, open the private link in your email. Requesting a new link won’t extend the time to confirm or reopen your enquiry.') }}</p>
                <flux:button wire:click="resend" variant="primary" class="min-h-12 cursor-pointer justify-self-start rounded-xl! bg-sunshine! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
                    {{ __('Email a new link') }}
                </flux:button>
                <flux:error name="submission" />
            @endif
            <flux:link :href="route('contact')" class="w-fit text-royal!">{{ __('Send a new enquiry') }}</flux:link>
        @elseif ($enquiry->stage === EnquiryStage::Verification)
            <flux:heading level="2" class="font-display text-3xl! font-extrabold!">{{ __('Confirm your enquiry') }}</flux:heading>
            <p>{{ __('If you sent us an enquiry, confirm your email so we can reply. If this wasn’t you, close this page.') }}</p>
            <p>{{ $enquiry->customerReference() }} · {{ __('Confirm by') }} {{ $enquiry->deadline_at->timezone('Australia/Melbourne')->format('j F Y, g:i a') }}</p>
            <flux:button wire:click="verifyEmail" variant="primary" class="min-h-12 cursor-pointer justify-self-start rounded-xl! bg-sunshine! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
                {{ __('Confirm my enquiry') }}
            </flux:button>
        @else
            <x-success-message :message="session('enquiry.updated')" icon="check-circle" />
            <x-account-enquiry :enquiry="$enquiry" :related-url="$relatedUrl" detail />
            <section class="grid gap-4 wrap-anywhere">
                <flux:heading level="2" class="font-display text-2xl! font-extrabold!">{{ __('Messages') }}</flux:heading>
                @foreach ($enquiry->messages() as $entry)
                    @php($date = CarbonImmutable::parse($entry['date'])->timezone('Australia/Melbourne')->format('j F Y, g:i a'))
                    @if ($entry['from'] === 'system')
                        <p wire:key="notice-{{ $loop->index }}" class="text-pretty text-slate-700">{{ $entry['text'] }} · {{ $date }}</p>
                    @else
                        <div wire:key="entry-{{ $loop->index }}" @class(['grid min-w-0 gap-2 rounded-xl p-4 @3xl/page:p-5',
                            'bg-blue-50' => $entry['from'] === 'business', 'bg-slate-50' => $entry['from'] === 'customer'])>
                            <p class="text-sm text-slate-700"><strong>{{ $entry['from'] === 'customer' ? __('You') : __('We Build It') }}</strong> · {{ $date }}</p>
                            <p class="whitespace-pre-line">{{ $entry['text'] }}</p>
                            @foreach ($entry['links'] as $link)
                                <p><flux:link :href="$link" external rel="noopener noreferrer" class="text-royal!">{{ $link }}<span class="sr-only"> {{ __('(opens in a new tab)') }}</span></flux:link></p>
                            @endforeach
                            @if ($entry['photos'])
                                <div class="flex flex-wrap gap-3">
                                    @foreach ($entry['photos'] as $path)
                                        @php($url = URL::temporarySignedRoute('job-photos.show', now()->addMinutes(10), ['path' => $path]))
                                        <a href="{{ $url }}" target="_blank" rel="noopener noreferrer">
                                            <img class="size-24 rounded-xl object-cover" src="{{ $url }}" alt="{{ __('View photo :number in a new tab', ['number' => $loop->iteration]) }}">
                                        </a>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endif
                @endforeach
            </section>
            @if ($enquiry->pending_change_id)
                <p>{{ __('Closing or reopening this conversation won’t change your booking or your request.') }}</p>
            @endif
            @if ($enquiry->stage === EnquiryStage::AwaitingCustomer)
                <p>{{ __('Please reply by :date to keep this enquiry open.', ['date' => $enquiry->deadline_at->timezone('Australia/Melbourne')->format('j F Y, g:i a')]) }}</p>
            @elseif ($enquiry->stage === EnquiryStage::AwaitingUs)
                <p>{{ __('We’ll get back to you within one business day. We’ll email you when we reply.') }}</p>
            @elseif ($enquiry->canReply())
                <p>{{ __('Reply by :date to reopen this enquiry.', ['date' => $enquiry->resolved_at->addDays(30)->timezone('Australia/Melbourne')->format('j F Y, g:i a')]) }}</p>
            @else
                <p>{{ __('It’s been more than 30 days since this enquiry was resolved. If you need more help, please send a new enquiry.') }}</p>
                <flux:link :href="route('contact')" class="w-fit text-royal!">{{ __('Send a new enquiry') }}</flux:link>
            @endif
            @if (auth()->user()?->hasVerifiedEmail() && $enquiry->user_id === auth()->id())
                <flux:link :href="route('dashboard', ['tab' => 'enquiries'])" class="w-fit text-royal!">{{ __('Back to My account') }}</flux:link>
            @endif
        @endif
    </div>
    @if ($enquiry?->canReply())
        <x-request-form id="enquiry-response" wire:key="enquiry-response" submit="reply" x-data="{ oversizedPhotos: [] }">
            <flux:textarea wire:model="message" :label="__('Your reply')" rows="4" maxlength="5000" required
                error:id="reply-error" aria-describedby="reply-error" />
            @include('livewire.job-fields', ['attachmentsOnly' => true])
            <flux:error name="submission" />
            <div class="flex flex-wrap items-center gap-4">
                @if ($enquiry->stage !== EnquiryStage::Resolved)
                    <flux:button type="button" wire:click="resolve" wire:confirm="{{ __('Mark this enquiry as resolved? Any unsent reply will be lost.') }}"
                        class="min-h-14 w-full cursor-pointer rounded-xl! border-royal! text-base! text-royal! @min-[40rem]/page:w-auto">
                        {{ __('Mark as resolved') }}
                    </flux:button>
                @endif
                @include('livewire.request-submit', [
                    'showJobFeedback' => true,
                    'submitLabel' => $enquiry->stage === EnquiryStage::Resolved ? __('Reply and reopen') : __('Send reply'),
                ])
            </div>
        </x-request-form>
    @endif
</div>
