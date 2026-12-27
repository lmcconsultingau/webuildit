<x-site-layout :title="__('Privacy policy | We Build It')">
    <x-request-header :title="__('Privacy')" :highlight="__('policy.')"
        :description="__('How We Build It handles your information when you contact us, request a quote or book a visit.')" />

    <x-policy-article :title="__('Privacy policy')" updated="2026-12-22">
        <section>
            <flux:heading level="2">{{ __('What we collect') }}</flux:heading>
            <p>{{ __('When you contact us, we ask for your name, email address and message. You can include a mobile number and a booking or quote reference to help us follow up. You can also include product links and photos in your enquiry and replies.') }}</p>
            <p>{{ __('For quotes and bookings, we also ask for your mobile number, the job address and what you need done. You can add product links and photos. For a visit, we record your preferred time and any parking or access instructions you give us.') }}</p>
            <p>{{ __('You can use all three forms as a guest. If you create an account, we keep your name, email address, sign in details and any mobile number you save to your profile. We use your contact details to fill in new forms for you.') }}</p>
            <p>{{ __('We link requests you make while signed in to your account. We also show guest quotes and enquiries in your account when you’ve verified the same email address for both.') }}</p>
        </section>

        <section>
            <flux:heading level="2">{{ __('How we use your details') }}</flux:heading>
            <p>{{ __('We use your details to answer questions, prepare quotes, arrange visits and send updates. Our booking form uses your address, job details and requested time to calculate travel fees, show available times and work out whether we need to check the request before confirming it.') }}</p>
            <p>{{ __('We use cookies to keep you signed in and remember your progress. As you fill in a form, we temporarily save a draft so you can pick up where you left off. We use technical details such as your IP address and browser type to manage sessions and protect the website.') }}</p>
        </section>

        <section>
            <flux:heading level="2">{{ __('Your photos') }}</flux:heading>
            <p>{{ __('Photos help us assess the job and prepare for your visit. Please keep people, personal documents and anything unrelated to the job out of the picture.') }}</p>
            <p>{{ __('We store photos privately and use links that expire to view them. If we ask you to confirm your email and you don’t, we delete your quote request or enquiry and its photos after 24 hours.') }}</p>
            <p>{{ __('For enquiries and confirmed quote requests, we schedule each photo for deletion 90 days after you upload it. When you book from a quote, we copy the photos to your booking. For booking photos, we count 90 days from the request or the scheduled visit, whichever is later.') }}</p>
        </section>

        <section>
            <flux:heading level="2">{{ __('Who we share information with') }}</flux:heading>
            <p>{{ __('We use Laravel Cloud to host the website and store records and photos. Amazon Web Services delivers our emails and can send us booking alerts.') }}</p>
            <p>
                {{ __('Google Maps receives the address text you type when suggestions are active, even before you submit the form. We also send job addresses to Google to calculate driving distances and travel times. These features are subject to the') }}
                <flux:link href="https://maps.google.com/help/terms_maps/">{{ __('Google Maps terms') }}</flux:link>
                {{ __('and') }}
                <flux:link href="https://policies.google.com/privacy">{{ __('Google Privacy Policy') }}</flux:link>.
            </p>
            <p>
                <flux:link href="https://stripe.com/au/privacy">{{ __('Stripe') }}</flux:link>
                {{ __('processes online deposits. We send Stripe your email address, a booking reference and the deposit amount. Stripe collects payment details and checks for fraud. We keep payment references and the payment status. We don’t store your full card number or security code.') }}
            </p>
            <p>
                <flux:link href="https://www.cloudflare.com/turnstile-privacy-policy/">{{ __('Cloudflare Turnstile') }}</flux:link>
                {{ __('checks for automated submissions using your IP address and information about your browser and connection.') }}
            </p>
            <p>{{ __('Some providers process information outside Australia. For example, Stripe may transfer information to the United States and India.') }}</p>
        </section>

        <section>
            <flux:heading level="2">{{ __('How we protect and keep records') }}</flux:heading>
            <p>{{ __('We encrypt the contact details, job descriptions and messages saved with your requests. Bookings, verified quote requests and verified enquiries have no fixed deletion date. Deleting your account doesn’t automatically delete those records.') }}</p>
            <p>{{ __('You can delete your account at any time. Your visits, payments and refunds continue as arranged. We’ll send a private link to the email address on each open booking so you can manage it without logging in. You can keep using the links in your quote and enquiry emails.') }}</p>
            <p>{{ __('You can ask us to delete your information. We may need to keep some records to complete a job, resolve a dispute or meet tax and other legal obligations. We’ll explain if we need to keep something.') }}</p>
        </section>

        <section class="rounded-2xl bg-blue-50 p-5 @3xl/page:p-8">
            <flux:heading level="2">{{ __('Questions or concerns?') }}</flux:heading>
            <p>
                <flux:link :href="route('contact')">{{ __('Contact us') }}</flux:link>
                {{ __('to ask for a copy of your information, correct a mistake, request deletion or make a privacy complaint. Include your reference if you have one. We may need to check your identity before sharing or changing records.') }}
            </p>
            <p>
                {{ __('We’ll review your concern and email you a link to our reply. If you’re unhappy with the outcome or haven’t received a response within 30 days, you can check whether the') }}
                <flux:link href="https://www.oaic.gov.au/privacy/privacy-complaints/complain-to-an-organisation-or-agency">{{ __('Office of the Australian Information Commissioner') }}</flux:link>
                {{ __('can help.') }}
            </p>
        </section>
    </x-policy-article>
</x-site-layout>
