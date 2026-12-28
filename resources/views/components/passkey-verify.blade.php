@props([
    'optionsRoute' => 'passkey.login-options',
    'submitRoute' => 'passkey.login',
    'label' => __('Sign in with a passkey'),
    'loadingLabel' => __('Authenticating...'),
])

@assets
@vite('resources/js/passkeys.js')
@endassets

<div
    x-data="{
        supported: false,
        loading: false,
        error: null,
        updateSupport() {
            this.supported = Boolean(window.Passkeys?.isSupported());
        },
        init() {
            this.updateSupport();

            window.addEventListener('passkeys:ready', () => this.updateSupport(), { once: true });
        },
        async verify() {
            this.loading = true;
            this.error = null;
            try {
                const response = await window.Passkeys.verify({
                    routes: {
                        options: '{{ route($optionsRoute) }}',
                        submit: '{{ route($submitRoute) }}',
                    },
                });
                Livewire.navigate(response.redirect || '/dashboard');
            } catch (e) {
                if (e.constructor?.name !== 'UserCancelledError') {
                    this.error = e.message;
                }
            } finally {
                this.loading = false;
            }
        },
    }"
>
    <template x-if="supported">
        <div class="flex flex-col">
            <flux:separator :text="__('or')" class="my-5 [&>span]:text-base! [&>span]:text-slate-600! dark:[&>span]:text-zinc-300!" />

            <div class="grid gap-2">
                <flux:button
                    variant="outline"
                    icon="finger-print"
                    class="min-h-13 w-full cursor-pointer rounded-xl! border-2! border-royal! font-display text-base! font-extrabold! text-royal! hover:bg-blue-50!"
                    x-on:click="verify()"
                    x-bind:disabled="loading"
                >
                    <span x-show="!loading">{{ $label }}</span>
                    <span x-show="loading" x-cloak>{{ $loadingLabel }}</span>
                </flux:button>
                <p role="alert" x-show="error" x-text="error" x-cloak
                   class="text-sm text-center text-red-700 dark:text-red-400"></p>
            </div>
        </div>
    </template>
</div>
