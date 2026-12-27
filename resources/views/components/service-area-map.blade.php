<flux:modal name="service-area-map" variant="bare" class="m-0! h-dvh max-h-none! w-full max-w-none! overflow-hidden! bg-royal! [&_button:enabled]:cursor-pointer">
    <div class="@container flex h-full flex-col text-white">
        <div class="flex items-center gap-3 border-b-4 border-sunshine px-4 py-2 @max-[18rem]:gap-1 @max-[18rem]:px-2 @min-[40rem]:px-6 @min-[40rem]:py-3">
            <flux:icon.map-pin class="size-7 text-sunshine @max-[18rem]:hidden @min-[40rem]:size-8" />
            <flux:heading id="map-heading" level="2" class="me-auto font-display text-xl! font-extrabold! tracking-tight text-white! @max-[18rem]:text-base! @min-[40rem]:text-3xl!">
                {{ __('Our service area') }}
            </flux:heading>
            <flux:modal.close>
                <flux:button autofocus variant="ghost" icon="x-mark" aria-label="{{ __('Close map') }}" class="size-[min(2.75rem,16vw)]! rounded-xl! bg-white/15! text-white! hover:bg-white/25! focus-visible:outline-white" />
            </flux:modal.close>
        </div>
        <template id="service-area-image">
            <x-service-area-image />
        </template>
        <div id="service-area-map" role="region" aria-label="{{ __('Service area map') }}" class="isolate min-h-0 flex-1 bg-blue-50!"></div>
        <div class="flex items-center justify-center gap-4 px-4 py-3 @max-[18rem]:gap-2 @max-[18rem]:px-1">
            <div class="flex gap-2">
                <flux:button id="map-zoom-out" variant="ghost" icon="magnifying-glass-minus" icon:class="size-[min(1.5rem,10vw)]!" aria-label="{{ __('Zoom out') }}" class="size-[min(2.75rem,16vw)]! rounded-xl! bg-white/15! text-white! aria-[disabled=false]:hover:bg-white/25! focus-visible:outline-white aria-disabled:cursor-not-allowed! aria-disabled:opacity-50" />
                <flux:button id="map-zoom-in" variant="ghost" icon="magnifying-glass-plus" icon:class="size-[min(1.5rem,10vw)]!" aria-label="{{ __('Zoom in') }}" class="size-[min(2.75rem,16vw)]! rounded-xl! bg-white/15! text-white! aria-[disabled=false]:hover:bg-white/25! focus-visible:outline-white aria-disabled:cursor-not-allowed! aria-disabled:opacity-50" />
            </div>
            <flux:button id="map-reset" variant="primary" icon="arrow-path" icon:class="@max-[18rem]:hidden" class="h-[min(2.75rem,16vw)]! @max-[18rem]:px-2! rounded-xl! bg-sunshine! px-5! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300! focus-visible:outline-white">
                {{ __('Reset') }}
            </flux:button>
        </div>
    </div>
</flux:modal>
