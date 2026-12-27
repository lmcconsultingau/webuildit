<div>
    <x-request-header :title="__('Request a')" :highlight="__('free quote.')"
        :description="$submitted ? null : __('Tell us about your job. Once your email is confirmed, we’ll get back to you within one business day.')" />

    @if ($privateResult ?? false)
        <p class="mx-auto w-[90%] max-w-5xl py-10 text-lg">{{ __('Use the private link in your email to view your quote.') }}</p>
    @elseif ($submitted)
        @include('livewire.quote-result')
    @else
        <x-request-form id="quote-form" wire:key="quote-form" submit="submit" verify draft login-action="loginForQuote"
            x-data="{ oversizedPhotos: [] }">
            @include('livewire.job-fields')

            @include('livewire.address-fields', ['forVisit' => false])

            <div class="border-t border-slate-300 pt-6">
                @include('livewire.contact-fields', [
                    'guestHint' => __('You can request a quote as a guest. Already have an account?'),
                    'loginAction' => 'loginForQuote',
                ])
            </div>

            <div class="flex flex-wrap items-center justify-between gap-4 border-t border-slate-300 pt-6">
                <div class="w-full @3xl/page:max-w-sm">
                    <x-turnstile action="quote" />
                    <flux:error name="submission" />
                </div>
                @include('livewire.request-submit', ['submitLabel' => __('Request a free quote'), 'showJobFeedback' => true])
            </div>
        </x-request-form>
    @endif
</div>
