@script
<script>
    $wire.$interceptMessage(({ message, onSuccess }) => {
        const actions = Array.from(message.actions, action => action.name)
        const forms = $wire.$el.querySelectorAll('form[wire\\:submit]:not([role="search"])')
        const form = Array.from(forms).find(form => actions.includes(form.getAttribute('wire:submit').split('(')[0]))
        if (!form) return

        onSuccess(({ onRender }) => onRender(() => {
            if (!form.isConnected) {
                if (form.dataset.focusAfter) document.getElementById(form.dataset.focusAfter)?.focus()
                return
            }

            const visibleError = '[data-flux-error]:not(.hidden)'
            const error = form.querySelector(visibleError) ?? (form.dataset.relatedError
                ? $wire.$el.querySelector(`#${form.dataset.relatedError}${visibleError}`)
                : null)
            if (!error) return

            const field = error.parentElement
            const control = field === form || error.id === 'start-time-error' ? null : field.querySelector(
                'input:not([type="hidden"], [type="file"]), textarea, select, ui-checkbox, ui-radio, ui-calendar td button:enabled, [aria-describedby="photos-error"]'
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
