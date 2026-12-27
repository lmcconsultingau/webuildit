<x-site-layout :title="__('Terms and conditions | We Build It')">
    <x-request-header :title="__('Terms and')" :highlight="__('conditions.')"
        :description="__('What to expect when you request a quote, book a visit or change your plans.')" />

    <x-policy-article :title="__('Terms and conditions')" updated="2026-12-22">
        <section>
            <flux:heading level="2">{{ __('What we do') }}</flux:heading>
            <p>{{ __('We assemble flatpack furniture and set up products at your place. You can combine multiple jobs in one visit. We unpack your items, check our work, tidy up and take away the packaging and rubbish from the job. We recycle as much as we can.') }}</p>
        </section>

        <section>
            <flux:heading level="2">{{ __('Quotes and bookings') }}</flux:heading>
            <p>
                {{ __('You can') }} <flux:link :href="route('quote')">{{ __('request a free quote') }}</flux:link>
                {{ __('without committing to a visit. Once we have your request and your email is confirmed, we’ll get back to you within one business day.') }}
            </p>
            <p>{{ __('Your quote estimates the cost of the job and is valid for 14 days. Requesting or accepting a quote doesn’t reserve a time. Choose a time before your quote expires and pay the $20 deposit by the deadline shown at checkout.') }}</p>
            <p>{{ __('We’ll confirm your visit once we receive your deposit.') }}</p>
            <p>{{ __('If you see “Request received”, we need to check the job before we can confirm your visit. There’s nothing to pay yet. We’ll contact you to agree on a time and price.') }}</p>
        </section>

        <section>
            <flux:heading level="2">{{ __('How we charge') }}</flux:heading>
            <p>{{ __('The first hour costs $60, even if we finish sooner. You can book extra time in blocks of 30 minutes for $25 each. After the first hour, we charge by the minute at $50 per hour for the time we actually work.') }}</p>
            <p>{{ __('We charge from arrival until we leave. This includes assessing the job, unpacking, assembly, setup, testing, cleanup and paperwork at your place. If we need more time, we’ll ask first. Without your approval, we stop when your booked time ends.') }}</p>
            <p>
                {{ __('For example, if you book two hours and we finish in 90 minutes, you pay $85 plus any travel fee.') }}
                <flux:link :href="route('pricing')">{{ __('See more pricing examples') }}</flux:link>
            </p>
        </section>

        <section>
            <flux:heading level="2">{{ __('Travel') }}</flux:heading>
            <p>{{ __('We measure the shortest practical driving route from Lovely Banks to your address, one way. Travel is free up to 10 km. Over 10 km and up to 20 km, we charge $15 per visit. Further out, we’ll check your address and quote any travel fee before you book.') }}</p>
            <p>{{ __('The $60 minimum and any travel fee apply once per visit, even if you have multiple jobs. There’s no callout fee and we don’t bill you for driving time.') }}</p>
        </section>

        <section>
            <flux:heading level="2">{{ __('Deposits and payments') }}</flux:heading>
            <p>{{ __('Your $20 deposit goes towards your final bill. You have 30 minutes to pay online. We show the deadline on the payment screen. If your time expires after you’ve paid, contact us before booking again.') }}</p>
            <p>{{ __('You can pay your deposit and balance online by card or with PayID through Stripe PayTo. Apple Pay and Google Pay are available on supported devices. The balance is due when we finish the job. We accept cash and can email you a link if you’d like to pay online.') }}</p>
        </section>

        <section>
            <flux:heading level="2">{{ __('Changing or cancelling a visit') }}</flux:heading>
            <p>
                <flux:link :href="route('contact')">{{ __('Contact us') }}</flux:link>
                {{ __('with your booking reference if your plans change. With more than 24 hours notice, you can reschedule once and keep your full $20 deposit. For later or further changes, cancel and book again.') }}
            </p>
            <p>{{ __('When you submit a reschedule request, we release your original time immediately. We can offer up to two new times. We hold each offer for up to four working hours, allowing time to prepare and travel. Your email will show the deadline.') }}</p>
            <p>{{ __('If you decline both times or miss a deadline, we’ll cancel the visit and refund your $20. You can also choose a full refund while we arrange a new time.') }}</p>
            <p>{{ __('If we need to move your visit, you can ask for another time or a full refund. We’ll follow up if you don’t reply. This won’t count as your change.') }}</p>
            <p>{{ __('If you miss a confirmed visit, your deposit won’t be refunded. After two missed visits in 12 months, we’ll review future requests before confirming a time.') }}</p>
            <p>{{ __('If you cancel, your refund depends on how long before your visit you let us know.') }}</p>
            <x-deposit-refunds />
            <p>{{ __('These cancellation amounts don’t limit your rights under Australian Consumer Law.') }}</p>
        </section>

        <section>
            <flux:heading level="2">{{ __('Your consumer rights') }}</flux:heading>
            <p>{{ __('We must carry out the work with due care and skill. Our work must be fit for the purpose you tell us about when you reasonably rely on our advice. If we haven’t agreed on a timeframe, we must complete the work within a reasonable time.') }}</p>
            <p>{{ __('If there’s a minor problem with our work, we must fix it free of charge within a reasonable time. If we don’t, you can ask someone else to fix it and claim the reasonable cost from us.') }}</p>
            <p>{{ __('For a major problem, you can cancel and get a refund for the affected work, or keep the service and pay a reduced price. You may also be entitled to compensation for reasonably foreseeable loss or damage.') }}</p>
            <p>
                {{ __('Nothing in these terms takes away your rights under Australian Consumer Law. The ACCC explains') }}
                <flux:link href="https://www.accc.gov.au/consumers/problem-with-a-product-or-service-you-bought/repair-replace-refund-cancel">{{ __('your options if something goes wrong') }}</flux:link>.
            </p>
        </section>

        <section>
            <flux:heading level="2">{{ __('Using our website') }}</flux:heading>
            <p>
                {{ __('We use Google Maps for address suggestions, driving distances and travel times. Your use of these features is subject to the current') }}
                <flux:link href="https://maps.google.com/help/terms_maps/">{{ __('Google Maps Additional Terms of Service') }}</flux:link>
                {{ __('and') }} <flux:link href="https://policies.google.com/privacy">{{ __('Google Privacy Policy') }}</flux:link>.
            </p>
            <p>
                {{ __('Our') }} <flux:link :href="route('privacy')">{{ __('privacy policy') }}</flux:link>
                {{ __('explains how we handle your details and job photos.') }}
            </p>
        </section>

        <section class="rounded-2xl bg-blue-50 p-5 @3xl/page:p-8">
            <flux:heading level="2">{{ __('Questions or concerns?') }}</flux:heading>
            <p>
                <flux:link :href="route('contact')">{{ __('Contact us') }}</flux:link>
                {{ __('if you have a question about these terms or a concern about our work. Include your booking or quote reference if you have one so we can follow up.') }}
            </p>
        </section>
    </x-policy-article>
</x-site-layout>
