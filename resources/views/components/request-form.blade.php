@props(['submit', 'verify' => false, 'draft' => false, 'loginAction' => null])

@assets
<script id="turnstile-api" src="https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit" async defer></script>
@endassets

<form {{ $attributes }} novalidate
    @if ($verify)
        wire:submit="{{ $submit }}($event.target.elements.namedItem('cf-turnstile-response')?.value ?? '')"
    @else
        wire:submit="{{ $submit }}"
    @endif
    class="mx-auto flex w-[90%] max-w-5xl flex-col gap-6 py-7 [--color-accent:var(--color-royal)] [--color-accent-content:var(--color-royal)] @3xl/page:gap-7 @3xl/page:py-10
        [&_[data-flux-label]]:gap-x-1 [&_[data-flux-label]]:font-display [&_[data-flux-label]]:text-lg! [&_[data-flux-label]]:font-extrabold! [&_[data-flux-label]]:text-slate-950 @3xl/page:[&_[data-flux-label]]:text-xl!
        [&_:is(input,textarea)[data-flux-control]]:text-base! [&_:is(input,textarea)[data-flux-control]]:placeholder:text-slate-600 [&_:is(input,textarea)[data-flux-control]:not([data-invalid])]:border-slate-400
        [&_input[data-flux-control]]:min-h-12 [&_[data-flux-error]]:text-red-700">
    @if ($loginAction && auth()->guest())
        <p x-data="{ uploading: false, waiting: false }" x-cloak x-show="waiting" role="status"
            x-on:livewire-upload-start.window="uploading = true"
            x-on:livewire-upload-error.window="uploading = waiting = false"
            x-on:livewire-upload-cancel.window="uploading = waiting = false"
            x-on:livewire-upload-finish.window="
                uploading = false
                if (waiting) {
                    waiting = false
                    $wire.{{ $loginAction }}()
                }
            "
            x-on:click.window.capture="
                if ($event.button !== 0 || $event.ctrlKey || $event.metaKey || $event.shiftKey || $event.altKey) return
                if ($event.target.closest('a')?.href !== @js(route('login'))) return
                $event.preventDefault()
                if (uploading) waiting = true
                else $wire.{{ $loginAction }}()
            ">
            {{ __('We’ll take you to log in when your photos finish uploading.') }}
        </p>
    @endif

    {{ $slot }}
</form>

@script
<script>
    @if ($draft)
        const url = new URL(window.location.href)
        url.searchParams.delete('reference')
        url.searchParams.delete('booking')
        url.searchParams.delete('change')
        url.searchParams.set('draft', $wire.reference)
        history.replaceState(history.state, '', url)
    @endif

    $wire.$interceptMessage(({ message, onSuccess }) => {
        const submit = $wire.$el.querySelector('form[wire\\:submit]')?.getAttribute('wire:submit')?.split('(')[0]
        if (!submit || !Array.from(message.actions).some(action => action.name === submit)) return

        onSuccess(({ onRender }) => onRender(() => {
            const form = $wire.$el.querySelector('form[wire\\:submit]')
            const error = form?.querySelector('[data-flux-error]:not(.hidden)')
            if (!error) return

            const field = error.parentElement
            const control = field === form || error.id === 'start-time-error' ? null : field.querySelector(
                'input:not([type="hidden"], [type="file"]), textarea, ui-checkbox, ui-radio, ui-calendar td button:enabled, [aria-describedby="photos-error"]'
            )

            if (!control) error.tabIndex = -1
            const target = control ?? error
            target.focus({ preventScroll: true })
            target.scrollIntoView({ block: 'center' })
            error.scrollIntoView({ block: 'nearest' })
        }))
    })
</script>
@endscript
