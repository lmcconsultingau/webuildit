@script
<script>
    $wire.$interceptMessage(({ message, onSuccess }) => {
        const action = Array.from(message.actions).find(action => ['previousPage', 'nextPage', 'gotoPage'].includes(action.name))
        if (!action) return

        const paginator = action.params.at(-1)
        onSuccess(({ onRender }) => onRender(() => {
            $wire.$el.querySelector(`[data-pagination-heading="${CSS.escape(paginator)}"]`)?.focus()
        }))
    })
</script>
@endscript
