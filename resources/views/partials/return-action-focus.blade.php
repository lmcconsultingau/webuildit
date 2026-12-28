@script
<script>
    $wire.$interceptMessage(@js($cancelMethod), ({ onSuccess }) => {
        const action = $wire.action
        if (!action) return

        onSuccess(({ onRender }) => onRender(() => {
            if (!$wire.action) $wire.$el.querySelector(`[data-form-action="${CSS.escape(action)}"]`)?.focus()
        }))
    })
</script>
@endscript
