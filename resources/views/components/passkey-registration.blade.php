@assets
@vite('resources/js/passkeys.js')
@endassets

<div
    x-data="{
        supported: false,
        showForm: false,
        name: '',
        loading: false,
        error: null,
        updateSupport() {
            this.supported = Boolean(window.Passkeys?.isSupported());
        },
        getDefaultPasskeyName() {
            const ua = navigator.userAgent;

            const browser = [
                { pattern: /Edg|Edge/, name: 'Edge' },
                { pattern: /OPR|Opera|OPiOS/, name: 'Opera' },
                { pattern: /Firefox|FxiOS/, name: 'Firefox' },
                { pattern: /Chrome|CriOS/, name: 'Chrome' },
                { pattern: /Safari/, name: 'Safari' },
            ].find(({ pattern }) => pattern.test(ua))?.name;

            const os = [
                { pattern: /iPhone/, name: 'iPhone' },
                { pattern: /iPad|Macintosh(?=.*Mobile)/, name: 'iPad' },
                { pattern: /Android/, name: 'Android' },
                { pattern: /Mac/, name: 'Mac' },
                { pattern: /Windows/, name: 'Windows' },
            ].find(({ pattern }) => pattern.test(ua))?.name;

            return [browser, os].filter(Boolean).join(' on ') || '';
        },
        init() {
            this.name = this.getDefaultPasskeyName();
            this.updateSupport();

            window.addEventListener('passkeys:ready', () => this.updateSupport(), { once: true });
        },
        async register() {
            if (this.loading || !this.name.trim()) return;

            this.loading = true;
            this.error = null;

            try {
                await window.Passkeys.register({ name: this.name.trim() });
                this.closeForm();
                await $wire.loadPasskeys();
            } catch (e) {
                if (e.name !== 'UserCancelledError') {
                    this.error = 'We could not add this passkey. Please try again or refresh the page.';
                }
            } finally {
                this.loading = false;
            }
        },
        closeForm() {
            this.showForm = false;
            this.name = this.getDefaultPasskeyName();
            this.error = null;
            this.$nextTick(() => document.getElementById('add-passkey')?.focus());
        },
    }"
>
    <template x-if="!supported">
        <p>{{ __('This browser doesn’t support passkeys. You can still log in with your password.') }}</p>
    </template>

    <template x-if="supported && !showForm">
        <flux:button id="add-passkey" variant="outline" icon="plus" x-on:click="showForm = true"
            class="min-h-12 w-full cursor-pointer rounded-xl! border-royal! text-base! font-semibold! text-royal! hover:bg-blue-50! @min-[30rem]/page:w-auto">
            {{ __('Add passkey') }}
        </flux:button>
    </template>

    <template x-if="supported && showForm">
        <form class="grid max-w-xl gap-4" x-on:submit.prevent="register()">
            <flux:input :label="__('Passkey name')" :description="__('Choose a name you’ll recognise, like My phone.')"
                x-model="name" maxlength="255" required x-ref="passkeyNameInput" x-init="$nextTick(() => $refs.passkeyNameInput?.focus())" />
            <p x-show="error" x-text="error" x-cloak role="alert" class="text-red-700"></p>
            <div class="flex flex-wrap gap-3">
                <flux:button variant="primary" type="submit" x-bind:disabled="loading || !name.trim()"
                    class="min-h-12 cursor-pointer rounded-xl! bg-sunshine! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
                    <span x-show="!loading">{{ __('Save passkey') }}</span>
                    <span x-show="loading" x-cloak>{{ __('Saving…') }}</span>
                </flux:button>
                <flux:button type="button" variant="ghost" x-on:click="closeForm()" x-bind:disabled="loading"
                    class="min-h-12 cursor-pointer text-base! font-semibold! text-royal! hover:bg-blue-50!">
                    {{ __('Cancel') }}
                </flux:button>
            </div>
        </form>
    </template>
</div>
