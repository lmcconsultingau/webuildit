@props(['action'])

<div {{ $attributes->class('w-full @3xl/page:max-w-sm') }} x-data="{ unavailable: false }">
    <div wire:ignore data-sitekey="{{ config('services.turnstile.site_key') }}" data-action="{{ $action }}"
        x-data="{
            widget: null,
            init() {
                const container = this.$el
                if (!container.dataset.sitekey) {
                    this.unavailable = true
                    return
                }

                const mount = () => {
                    if (!container.isConnected) return

                    this.widget = window.turnstile.render(container, {
                        sitekey: container.dataset.sitekey,
                        action: container.dataset.action,
                        size: container.clientWidth < 300 ? 'compact' : 'flexible',
                        theme: 'light',
                        callback: () => { this.unavailable = false },
                        'error-callback': () => {
                            this.unavailable = true
                            return false
                        },
                    })
                }

                if (window.turnstile?.render) {
                    mount()
                    return
                }

                const script = document.getElementById('turnstile-api')
                if (!script || document.readyState === 'complete') {
                    this.unavailable = true
                    return
                }

                script.addEventListener('load', mount, { once: true })
                script.addEventListener('error', () => { this.unavailable = true }, { once: true })
            },
            destroy() {
                if (this.widget !== null) window.turnstile.remove(this.widget)
            },
        }">
    </div>
    <flux:error x-cloak x-bind:class="{ hidden: !unavailable }" :message="__('The security check is unavailable. Refresh the page to try again.')" />
    <flux:error name="verification" x-show="!unavailable" />
</div>
