<div>
    @if ($change && ! $submitted)
        <x-request-header :title="__('Request a')" :highlight="$change === 'reschedule' ? __('reschedule.') : __('cancellation.')"
            :description="__($change === 'reschedule' ? 'Sending this request immediately releases your visit on :date. Someone else can book that time.' : 'Your visit on :date stays booked until we confirm the change.', ['date' => \Carbon\CarbonImmutable::createFromTimestamp($visitTime, 'Australia/Melbourne')->format('j F Y \\a\\t g:i a')])" />
    @else
        <x-request-header :title="__('Get in')" :highlight="__('touch.')"
            :description="$submitted ? null : __('Have a question about our services? Once your email is confirmed, we’ll reply within one business day.')" />
    @endif

    @if ($submitted)
        <section wire:key="contact-result" aria-labelledby="result-heading" class="mx-auto grid w-[90%] max-w-5xl gap-6 py-7 text-lg @3xl/page:py-10 @3xl/page:text-xl">
            <x-request-result-header :title="__('We’ve received your enquiry.')" :label="__('Enquiry reference')" :reference="$submitted->customerReference()">
                @if ($submitted->pendingChange?->customerRescheduling())
                    <p>{{ __('We’ve released your original appointment. We’ll contact you to arrange a new time and transfer your $20 deposit.') }}</p>
                    <flux:link :href="route('enquiries.show', $submitted->reference)">{{ __('View enquiry') }}</flux:link>
                @elseif ($submitted->stage === \App\Models\EnquiryStage::Verification)
                    <p>{{ __('Check your email and confirm your enquiry within 24 hours. We’ll reply within one business day of confirmation.') }}</p>
                    <flux:link :href="route('enquiries.show', $submitted->reference)">{{ __('Need another verification email?') }}</flux:link>
                @else
                    <p>{{ __('Thanks for getting in touch. We’ll get back to you within one business day.') }}</p>
                    <flux:link :href="route('enquiries.show', $submitted->reference)">{{ __('View enquiry') }}</flux:link>
                @endif
            </x-request-result-header>
            <flux:button :href="route('home')" variant="primary" icon:trailing="arrow-right"
                class="min-h-14 rounded-xl! bg-sunshine! font-display text-lg! font-extrabold! text-slate-950! hover:bg-yellow-300! @min-[32rem]/page:justify-self-start">
                {{ __('Back to home') }}
            </flux:button>
        </section>
    @else
        <x-request-form id="contact-form" wire:key="contact-form" submit="submit" verify draft login-action="loginForEnquiry" x-data="{ oversizedPhotos: [] }">
            @include('livewire.contact-fields', [
                'guestHint' => __('You can send an enquiry as a guest. Already have an account?'),
                'loginAction' => 'loginForEnquiry', 'lockEmail' => (bool) $change,
            ])

            <flux:field>
                <flux:label>{{ $change ? __('Booking reference') : __('Booking or quote reference (optional)') }}</flux:label>
                @unless ($change)
                    <flux:description id="reference-hint" class="text-base! text-slate-700!">{{ __('For an existing booking or quote, enter the reference from your email.') }}</flux:description>
                @endunless
                <flux:input wire:model.live.debounce.400ms="relatedReference" :aria-describedby="$change ? 'reference-error' : 'reference-hint reference-error'"
                    :readonly="(bool) $change" maxlength="100" autocomplete="off" spellcheck="false" />
                <flux:error name="relatedReference" id="reference-error" />
            </flux:field>

            <section aria-labelledby="enquiry-heading" class="grid gap-6 border-t border-slate-300 pt-6 @3xl/page:gap-7">
                <flux:heading level="2" id="enquiry-heading" class="font-display text-3xl! leading-tight font-extrabold! tracking-tight text-slate-950 @3xl/page:text-4xl! @5xl/page:text-5xl!">
                    {{ __('Your enquiry') }}
                </flux:heading>
                <flux:input wire:model.live.debounce.400ms="subject" error:id="subject-error" aria-describedby="subject-error"
                    :readonly="(bool) $change" :label="__('Subject')" maxlength="150" required />
                <flux:textarea wire:model.live.debounce.400ms="message" error:id="message-error" aria-describedby="message-error"
                    :label="$change === 'reschedule' ? __('Which dates and times would suit you?') : __('Message')" rows="5" maxlength="5000" required />
            </section>

            @include('livewire.job-fields', ['attachmentsOnly' => true])

            @if ($change === 'reschedule')
                <flux:callout icon="information-circle" :heading="__('Your original appointment will be released')">
                    <flux:callout.text>{{ __('You can reschedule once. We’ll offer up to two new times and carry over your $20 deposit. Please reply by the deadline in our email. If you miss it or decline both times, we’ll cancel the visit and refund your $20.') }}</flux:callout.text>
                </flux:callout>
            @endif
            <div class="flex flex-wrap items-center justify-between gap-4 border-t border-slate-300 pt-6">
                <div class="w-full @3xl/page:max-w-sm">
                    <x-turnstile action="contact" />
                    <flux:error name="submission" />
                </div>
                @include('livewire.request-submit', ['submitLabel' => match ($change) { 'reschedule' => __('Release time and request a new one'), 'cancel' => __('Send request'), default => __('Send enquiry') }, 'showJobFeedback' => true])
            </div>
        </x-request-form>
    @endif

    <section aria-labelledby="other-help" class="bg-blue-50 py-8 @3xl/page:py-10 print:hidden">
        <div class="mx-auto flex w-[90%] max-w-5xl flex-col gap-5 @5xl/page:flex-row @5xl/page:items-center @5xl/page:justify-between">
            <flux:heading level="2" id="other-help" class="font-display text-3xl! leading-tight font-extrabold! tracking-tight text-balance text-slate-950 @3xl/page:text-4xl!">
                {{ __('Other ways we can help') }}
            </flux:heading>
            <div class="grid gap-4 @min-[34rem]/page:grid-cols-2 @5xl/page:flex">
                <flux:button :href="route('booking')" variant="primary" icon:trailing="arrow-right"
                    class="min-h-14 rounded-xl! bg-sunshine! px-6! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300! @3xl/page:text-lg!">
                    {{ __('Book a visit') }}
                </flux:button>
                <flux:button :href="route('quote')" variant="primary" icon:trailing="arrow-right"
                    class="min-h-14 rounded-xl! bg-royal! px-6! font-display text-base! font-extrabold! text-white! hover:bg-blue-800! @3xl/page:text-lg!">
                    {{ __('Request a free quote') }}
                </flux:button>
            </div>
        </div>
    </section>
</div>
