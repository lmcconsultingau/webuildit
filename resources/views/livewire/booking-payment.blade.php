<form id="booking-card" wire:ignore aria-labelledby="payment-heading" class="grid min-w-0 gap-5 print:hidden"
    data-key="{{ config('services.stripe.key') }}" data-secret="{{ $clientSecret }}" data-amount="{{ $balance ?: $result::DEPOSIT * 100 }}"
    data-previous-error="{{ $paymentCheck['message'] ?? '' }}"
    x-data="{
        state: 'loading',
        payTo: false,
        amount: '',
        message: '',
        paymentMessages: @js(\App\Actions\BookingDeposit::paymentMessages()),
        async init() {
            const container = this.$refs.payment
            const { key, secret, amount } = this.$el.dataset
            const checkPayment = () => @js($balanceOpen) ? this.$wire.refreshBalance() : this.$wire.refreshDeposit(true)
            try {
                if (!window.Stripe) {
                    await new Promise((resolve, reject) => {
                        const script = document.createElement('script')
                        script.src = 'https://js.stripe.com/endive/stripe.js'
                        script.onload = resolve
                        script.onerror = reject
                        document.head.appendChild(script)
                    })
                }
                if (!container.isConnected) return

                const checkout = window.Stripe(key).initCheckoutElementsSdk({
                    clientSecret: secret,
                    elementsOptions: {
                        appearance: {
                            variables: {
                                colorPrimary: '#1044cc',
                                colorText: '#020617',
                                colorTextSecondary: '#475569',
                                colorDanger: '#b91c1c',
                                fontFamily: 'Arial, sans-serif',
                                fontSizeBase: '16px',
                                borderRadius: '12px',
                                spacingUnit: '5px',
                            },
                            rules: {
                                '.Label': { fontSize: '17px', fontWeight: '700', marginBottom: '8px' },
                                '.Input, .Tab': { border: '1px solid #94a3b8', boxShadow: 'none' },
                                '.Input:focus, .Tab:focus': { borderColor: '#1044cc', boxShadow: '0 0 0 2px #fff, 0 0 0 4px #1044cc' },
                                '.Tab': { fontWeight: '700', padding: '14px' },
                                '.Tab--selected': { backgroundColor: '#eff6ff', borderColor: '#1044cc', boxShadow: '0 0 0 1px #1044cc' },
                            },
                        },
                    },
                })
                const result = await checkout.loadActions()
                if (!container.isConnected) return
                if (result.type !== 'success') {
                    this.state = 'error'
                    return
                }

                const { actions } = result
                const session = actions.getSession()
                if (session.status.type !== 'open') {
                    this.state = 'checking'
                    await checkPayment()
                    return
                }
                if (session.currency !== 'aud' || session.total.total.minorUnitsAmount !== Number(amount)) {
                    this.state = 'error'
                    return
                }
                this.amount = new Intl.NumberFormat('en-AU', {
                    style: 'currency',
                    currency: session.currency,
                    minimumFractionDigits: 0,
                }).format(session.total.total.minorUnitsAmount / session.minorUnitsAmountDivisor)
                const payment = checkout.createPaymentElement({
                    layout: 'tabs',
                    fields: {
                        billingDetails: { email: 'never', address: 'if_required' },
                        payto: { billingDetails: { name: 'never', address: { country: 'never' } } },
                    },
                })
                let payToIncomplete = false
                let finishWait = null
                payment.on('change', event => {
                    this.payTo = event.value.type === 'payto'
                    payToIncomplete = this.payTo && !event.complete
                    if (!payToIncomplete) finishWait?.(this.payTo)
                    if (event.complete) this.message = ''
                })
                payment.on('focus', () => finishWait?.(false))
                this.message = this.$el.dataset.previousError
                this.destroy = () => {
                    finishWait?.(false)
                    payment.destroy()
                }
                this.pay = async () => {
                    if (this.state !== 'ready') return
                    this.state = 'paying'
                    this.message = ''
                    if (payToIncomplete) {
                        const complete = await new Promise(resolve => {
                            const timer = setTimeout(() => finishWait?.(null), 1500)
                            finishWait = ready => {
                                clearTimeout(timer)
                                finishWait = null
                                resolve(ready)
                            }
                        })
                        if (!container.isConnected || this.state !== 'paying') return
                        if (!complete) {
                            this.state = 'ready'
                            if (complete === null) {
                                this.message = @js(__('Check your PayID or bank account details.'));
                                this.$nextTick(() => this.$refs.error.focus())
                            }
                            return
                        }
                    }
                    try {
                        const options = { redirect: 'if_required' }
                        if (this.payTo) {
                            options.billingAddress = { name: this.$refs.accountName.value.trim(), address: { country: 'AU' } }
                        }
                        const response = await actions.confirm(options)
                        if (response.type === 'error') {
                            const reason = response.error.paymentFailed?.declineCode
                            if (response.error.code === 'paymentFailed') {
                                this.state = reason === 'duplicate_transaction' ? 'unconfirmed' : 'ready'
                                const fallback = reason ? 'card_declined' : 'failed'
                                this.message = this.paymentMessages[Object.hasOwn(this.paymentMessages, reason) ? reason : fallback]
                                this.$nextTick(() => this.$refs.error.focus())
                                if (this.state === 'ready') return
                            } else {
                                const validation = await actions.validateElements()
                                if (validation.type === 'error' && validation.error.code === 'validation_error') {
                                    this.state = 'ready'
                                    container.scrollIntoView({ block: 'nearest' })
                                    return
                                }
                                this.state = 'unconfirmed'
                            }
                        } else {
                            this.state = 'checking'
                        }
                    } catch {
                        this.state = 'unconfirmed'
                    }
                    if (container.isConnected) {
                        await checkPayment()
                        const check = this.$wire.paymentCheck
                        if (container.isConnected && this.state === 'unconfirmed' && !this.message && check?.canPay && check.message) {
                            this.message = check.message
                            this.state = 'ready'
                            this.$nextTick(() => this.$refs.error.focus())
                        }
                    }
                }
                payment.on('ready', () => this.state = 'ready')
                payment.on('loaderror', () => this.state = 'error')
                payment.mount(container)
            } catch {
                this.state = 'error'
            }
        },
        destroy() {},
    }"
    x-on:submit.prevent="if (state === 'ready') pay()">
    <flux:heading level="3" id="payment-heading" class="font-display text-2xl! font-extrabold! tracking-tight text-slate-950 @3xl/page:text-3xl!">
        {{ __('Payment method') }}
    </flux:heading>
    <p x-cloak x-show="state === 'ready'" class="text-base text-pretty">{{ __('To pay with PayID, choose PayTo and approve the payment in your banking app.') }}</p>

    <div x-show="state === 'loading'" role="status" class="grid gap-4">
        <span class="sr-only">{{ __('Loading secure payment options…') }}</span>
        <flux:skeleton class="h-16 w-full rounded-xl" />
        <flux:skeleton class="h-12 w-full rounded-xl" />
    </div>
    <div x-ref="payment" x-show="state === 'ready' || state === 'paying'"></div>
    <div x-cloak x-show="payTo && (state === 'ready' || state === 'paying')">
        <flux:input x-ref="accountName" :label="__('Name on bank account')"
            :value="trim($result->details['firstName'].' '.$result->details['lastName'])"
            x-bind:disabled="!payTo || state !== 'ready'" autocomplete="billing name" required pattern=".*\S.*"
            class:input="min-h-12 rounded-xl! border-slate-400! text-base! text-slate-950!" />
    </div>
    <p x-ref="error" x-cloak x-show="message" x-text="message" role="alert" tabindex="-1" class="font-semibold text-red-700"></p>
    <p role="status" x-cloak x-show="state === 'checking'">{{ __('We’re checking your payment. Please don’t pay again.') }}</p>
    <div x-cloak x-show="state === 'error' || state === 'unconfirmed'">
        <p x-show="state === 'error'" role="alert">{{ __('We couldn’t load the payment options. Refresh to try again with the same booking.') }}</p>
        <p x-show="state === 'unconfirmed' && !message" role="alert">{{ __('We couldn’t confirm your payment. Check its status before trying again.') }}</p>
        <flux:button type="button" x-on:click="window.location.reload()" class="mt-3 min-h-12 cursor-pointer rounded-xl! border-royal! font-bold! text-royal!">
            <span x-show="state === 'error'">{{ __('Try again') }}</span>
            <span x-show="state === 'unconfirmed'">{{ __('Check payment status') }}</span>
        </flux:button>
    </div>

    <div x-cloak x-show="state === 'ready' || state === 'paying'" class="grid gap-3">
        <flux:button type="submit" variant="primary" icon="lock-closed" x-bind:disabled="state !== 'ready'" :loading="false"
            class="h-auto! min-h-14 w-full cursor-pointer rounded-xl! bg-sunshine! px-4! py-3! font-display text-lg! font-extrabold! text-slate-950! hover:bg-yellow-300! focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-royal disabled:cursor-wait @3xl/page:text-xl!">
            <span x-show="state === 'ready'">{{ __('Pay') }} <span x-text="amount"></span> {{ $balanceOpen ? __('balance') : __('deposit') }}</span>
            <span x-show="state === 'paying'">{{ __('Processing payment…') }}</span>
        </flux:button>
        <p class="text-center text-base text-slate-600">{{ __('Secure payment by Stripe') }}</p>
    </div>
</form>
