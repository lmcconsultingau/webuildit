@props(['submit', 'label', 'placeholder', 'fieldClass' => '', 'inputClass' => 'min-h-12 rounded-xl!'])

<form wire:submit="{{ $submit }}" role="search" {{ $attributes }}>
    <div class="min-w-0 {{ $fieldClass }}">
        <flux:input wire:model="search" icon="magnifying-glass" maxlength="255" autocomplete="off"
            :aria-label="$label" aria-describedby="search-error" :placeholder="$placeholder" class:input="{{ $inputClass }} placeholder:text-slate-600!" />
        <flux:error name="search" id="search-error" />
    </div>
    {{ $slot }}
</form>

@script
<script>
    const restoreSearchFocus = (clear) => ({ onSuccess }) => {
        onSuccess(({ onRender }) => onRender(() => {
            if (document.activeElement !== document.body) return

            const form = $wire.$el.querySelector('form[role="search"]')
            if (!form) return

            const input = form.elements.namedItem('search')
            const target = clear || input.matches('[aria-invalid="true"]') ? input : form.querySelector('button[type="submit"]')
            target.focus()
        }))
    }

    $wire.$interceptMessage(@js($submit), restoreSearchFocus(false))
    $wire.$interceptMessage('clearSearch', restoreSearchFocus(true))
</script>
@endscript
