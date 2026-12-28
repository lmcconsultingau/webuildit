<div>
    @if ($privateReference)
        <x-request-header :title="__('Your')" :highlight="__('booking.')" />
    @else
        <x-request-header :title="__('Book a')" :highlight="__('visit.')" />
    @endif

    @if ($privateReference && ! $submitted)
        <div class="mx-auto grid w-[90%] max-w-5xl gap-6 py-7 @3xl/page:py-10">
            <flux:heading level="2" class="font-display text-3xl! font-extrabold!">{{ __('Need a new link?') }}</flux:heading>
            @if ($linkSent)
                <p wire:key="booking-link-sent" role="status" tabindex="-1" x-init="$nextTick(() => $el.focus())">
                    {{ __('If this booking is available, we’ve sent a new link to the email address on the booking. Check your junk folder too.') }}
                </p>
            @else
                <p>{{ __('Open the private link in your email to manage your booking. Requesting a new link won’t extend a payment deadline.') }}</p>
                <flux:button wire:click="resendBookingLink" variant="primary" class="min-h-12 cursor-pointer justify-self-start rounded-xl! bg-sunshine! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
                    {{ __('Email a new link') }}
                </flux:button>
                <flux:error name="submission" />
            @endif
        </div>
    @elseif ($submitted || $this->preview)
        @include('livewire.booking-result', ['result' => $submitted ?? $this->preview])
    @else
        @php
            $start = $step >= 2 && ! $needsHelp ? ($this->startTimes[$startTime] ?? null) : null;
            $shortNotice = ! $holdId && $start && $start->isBefore(now('Australia/Melbourne')->addHours(4));
            $reviewOnly = match ($step) {
                1 => false,
                2 => $needsHelp || $travelFee === null || $shortNotice,
                4 => ! $holdId || $this->requiresReview,
                default => $holdId === null,
            };
            $verify = ($step === 2 && $start && ! $reviewOnly) || ($step === 4 && ! $holdId);
        @endphp

        <x-request-form id="your-job" wire:key="booking-step-{{ $step }}" :verify="$verify" login-action="loginForBooking"
            :submit="match ($step) { 1 => 'continueToDateAndTime', 2 => 'continueToDetails', 3 => 'continueToReview', 4 => 'submitBooking' }"
            x-data="{
                oversizedPhotos: [],
                editStep: null,
                holdingTime: {{ $holdUntil > now()->timestamp ? 'true' : 'false' }},
                browserBack(event) {
                    if (event.state?.bookingPage !== 'start' || this.$wire.step === 1) return

                    const dialog = document.querySelector('dialog[open]')
                    if (dialog || this.$wire.step > 2) history.forward()
                    if (dialog) {
                        dialog.close()
                        return
                    }
                    this.requestEdit(this.$wire.step - 1)
                },
                requestEdit(target) {
                    if (this.holdingTime && target !== 3) {
                        this.editStep = target
                        this.$flux.modal('release-time').show()
                        return
                    }
                    this.goToStep(target)
                },
                goToStep(target) {
                    if (this.$wire.step === 4) return this.$wire.editBooking(target)
                    if (this.$wire.step === 3) return this.$wire.backToDateAndTime()
                    return this.$wire.backToJob()
                },
            }"
            x-on:popstate.window="browserBack($event)"
            x-on:hold-expired="holdingTime = false; $flux.modal('release-time').close()">
            <ol aria-label="{{ __('Booking progress') }}" class="flex items-center gap-2 @3xl/page:gap-3 @5xl/page:gap-5 @5xl/page:mx-8">
                @foreach ([__('Your job'), __('Date and time'), __('Your details'), $reviewOnly ? __('Review') : __('Review and pay')] as $label)
                    <li wire:key="step-{{ $loop->iteration }}" @if ($loop->iteration === $step) aria-current="step" @endif
                        class="flex flex-auto items-center gap-2 last:flex-none @3xl/page:gap-3 @5xl/page:gap-5">
                        <span @class(['flex shrink-0 items-center gap-2 text-base whitespace-nowrap @max-[22rem]/page:text-sm @5xl/page:text-xl', 'font-bold text-royal' => $loop->iteration === $step, 'text-slate-600' => $loop->iteration !== $step])>
                            <span @class(['grid size-8 shrink-0 place-items-center rounded-full border-2 font-bold @max-[22rem]/page:size-7 @3xl/page:size-10', 'border-royal bg-royal text-white' => $loop->iteration === $step, 'border-emerald-700 bg-emerald-700 text-white' => $loop->iteration < $step, 'border-slate-400' => $loop->iteration > $step])>
                                @if ($loop->iteration < $step)
                                    <flux:icon.check variant="mini" />
                                    <span class="sr-only">{{ __('Completed') }}</span>
                                @else
                                    {{ $loop->iteration }}
                                @endif
                            </span>
                            <span @class(['@max-3xl/page:sr-only' => $loop->iteration !== $step])>{{ $label }}</span>
                        </span>
                        @unless ($loop->last)
                            <span class="h-px flex-1 bg-slate-300"></span>
                        @endunless
                    </li>
                @endforeach
            </ol>

            @if ($step === 4)
                @include('livewire.booking-review')
            @elseif ($step === 3)
                @include('livewire.booking-details')
            @elseif ($step === 2)
                @include('livewire.booking-schedule')
            @elseif ($quoteReference)
                <flux:heading level="2" tabindex="-1" class="font-display text-3xl! font-extrabold!">{{ __('Your quoted job') }}</flux:heading>
                <p class="whitespace-pre-line wrap-anywhere">{{ $description }}</p>
                <p>{{ $address }}</p>
                <flux:textarea wire:model="accessNotes" error:id="access-notes-error" aria-describedby="access-notes-error"
                    :label="__('Parking and access (optional)')" rows="3" maxlength="5000" />
            @else
                @include('livewire.job-fields')

                @include('livewire.address-fields', ['forVisit' => true])
            @endif

            @if ($verify)
                <x-turnstile action="booking" class="@3xl/page:ms-auto" />
            @endif

            @if ($quoteReference)
                <flux:link :href="route('quotes.show', $quoteReference)" class="w-fit font-semibold text-royal!">{{ __('View quote or request changes') }}</flux:link>
            @endif
            @if ($step === 4 || $quoteReference)
                <flux:error name="submission" />
            @endif

            <div class="flex flex-wrap items-center justify-end gap-4">
                @if ($step > 1)
                    <flux:button type="button" x-on:click="requestEdit({{ $step - 1 }})" icon="arrow-left"
                        class="min-h-14 w-full cursor-pointer rounded-xl! border-2! border-royal! font-display text-base! font-extrabold! text-royal! hover:bg-blue-50! @min-[40rem]/page:me-auto @min-[40rem]/page:w-auto @3xl/page:text-lg!">
                        {{ match ($step) { 2 => __('Back to your job'), 3 => __('Back to date and time'), 4 => __('Back to your details') } }}
                    </flux:button>
                @endif
                @includeWhen($step !== 2 || $needsHelp || $this->visitDays, 'livewire.request-submit', [
                    'showJobFeedback' => $step === 1,
                    'submitLabel' => match ($step) {
                        1 => __('Continue to date and time'),
                        2 => __('Continue to your details'),
                        3 => __('Continue to review'),
                        4 => $reviewOnly ? __('Submit request') : __('Continue to payment'),
                    },
                ])
            </div>
        </x-request-form>

        @env(['local', 'testing'])
            <flux:modal name="booking-preview" class="min-w-0! max-w-[min(24rem,90%)]"
                x-init="
                    const dialog = $el.querySelector('dialog')
                    dialog.setAttribute('aria-labelledby', 'booking-preview-heading')
                    dialog.setAttribute('aria-describedby', 'booking-preview-description')
                ">
                <flux:heading id="booking-preview-heading" level="2" size="lg" tabindex="-1" autofocus class="pe-7">{{ __('Booking preview') }}</flux:heading>
                <flux:text id="booking-preview-description" class="mt-3">
                    {{ __('This is a preview of the Stripe checkout option. No payment has been taken or booking made.') }}
                </flux:text>
                @env('local')
                    <div class="mt-5 grid gap-3">
                        @foreach (['paid' => __('Preview confirmation'), 'pending' => __('Preview pending deposit'), 'expired' => __('Preview expired deposit')] as $status => $label)
                            <flux:button type="button" wire:click="previewResult('{{ $status }}')" class="min-h-12 cursor-pointer rounded-xl! border-royal! font-bold! text-royal! hover:bg-blue-50!">
                                {{ $label }}
                            </flux:button>
                        @endforeach
                    </div>
                @endenv
            </flux:modal>
        @endenv
    @endif
</div>

@script
<script>
    if ($wire.$el.querySelector('#your-job')) {
        const url = new URL(window.location.href)
        url.searchParams.delete('repeat')
        url.searchParams.delete('quote')
        url.searchParams.set('draft', $wire.reference)
        history.replaceState({ ...history.state, bookingPage: history.state?.bookingPage ?? 'start' }, '', url)

        document.querySelector('header [data-book-now]')?.addEventListener('click', event => {
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
            const form = $wire.$el.querySelector('#your-job')
            if (!form) return

            event.preventDefault()
            form.scrollIntoView()
            form.querySelector('h2')?.focus({ preventScroll: true })
        })

        // Reuse one extra entry while the customer is beyond the first step.
        const syncHistory = () => {
            if ($wire.step > 1 && $wire.$el.querySelector('#your-job')) {
                if (history.state?.bookingPage === 'start') {
                    history.pushState({ ...history.state, bookingPage: 'editing' }, '', url)
                }
                return
            }

            if (history.state?.bookingPage !== 'editing') return
            const destination = location.href
            window.addEventListener('popstate', () => {
                history.replaceState({ ...history.state, bookingPage: 'start' }, '', destination)
            }, { once: true })
            history.back()
        }

        syncHistory()
        $wire.$interceptMessage(({ onSuccess }) => onSuccess(({ onRender }) => onRender(syncHistory)))
    }
</script>
@endscript
