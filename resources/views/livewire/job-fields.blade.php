@unless ($attachmentsOnly ?? false)
    <section aria-labelledby="job-heading">
        <flux:heading id="job-heading" level="2" tabindex="-1" class="focus:outline-none font-display text-3xl! leading-tight font-extrabold! tracking-tight text-balance text-slate-950 @3xl/page:text-4xl! @5xl/page:text-5xl!">
            {{ ($assisted ?? false) ? __('Services') : __('What do you need help with?') }}
        </flux:heading>
        @if ($errors->has('services'))
            <flux:error name="services" id="service-hint" />
        @else
            <p id="service-hint" class="mt-2 text-lg @3xl/page:text-xl">{{ __('Choose one or both services.') }}</p>
        @endif
        <flux:checkbox.group variant="cards" wire:model.live="services" aria-labelledby="job-heading" aria-describedby="service-hint"
            class="mt-5 flex-col @min-[30rem]/page:flex-row @3xl/page:gap-6!">
            @foreach (['flatpack' => [__('Flatpack assembly'), 'flatpack-assembly.webp'], 'setup' => [__('Product setup'), 'product-setup.webp']] as $value => [$label, $image])
                <flux:checkbox wire:key="service-{{ $value }}" :value="$value"
                    class="min-w-0 cursor-pointer flex-col gap-0! rounded-2xl! border-2! border-slate-300 p-0! shadow-none! after:rounded-2xl! hover:border-royal! focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-royal data-checked:border-royal! data-checked:ring-1 data-checked:ring-royal">
                    <img src="{{ asset('images/'.$image) }}" width="1536" height="1024" alt="" class="aspect-[5/2] h-auto w-full rounded-t-[0.875rem] object-cover @min-[30rem]/page:aspect-[17/10]">
                    <span class="flex items-center gap-3 p-3 font-display text-lg leading-tight font-extrabold tracking-tight @3xl/page:p-5 @3xl/page:text-2xl">
                        <flux:checkbox.indicator class="size-6! border-slate-500! [ui-checkbox[data-checked]_&]:border-royal! @3xl/page:size-7!" />
                        {{ $label }}
                    </span>
                </flux:checkbox>
            @endforeach
        </flux:checkbox.group>
    </section>

    <flux:textarea wire:model.live.debounce.400ms="description" error:id="job-description-error" aria-describedby="job-description-error"
        :label="($assisted ?? false) ? __('Job description') : __('Tell us about the job')" rows="3" required
        :placeholder="($assisted ?? false) ? __('For example, assemble a queen bed and two bedside tables.') : __('For example, I need a queen bed and two bedside tables assembled.')" />
@endunless

<div class="grid gap-2" x-data="{
    async focusLinkAfter(action, position) {
        const group = this.$root
        await action
        await this.$nextTick()
        Array.from(group.querySelectorAll('input[type=url]')).at(position)?.focus()
    },
}">
    <flux:label for="product-link-0">{{ __('Product links') }} <span class="font-sans font-medium">{{ __('(optional)') }}</span></flux:label>
    @foreach ($productLinks as $index => $link)
        <div wire:key="product-link-{{ $index }}" class="grid gap-2">
            <div class="flex flex-wrap items-center gap-3">
                <flux:input id="product-link-{{ $index }}" wire:model.live.debounce.400ms="productLinks.{{ $index }}" type="url" icon="link"
                    aria-describedby="product-link-{{ $index }}-error" :aria-label="__('Product link :number', ['number' => $loop->iteration])" :placeholder="__('Paste a product link')" class="min-w-0 flex-1" />
                @if ($loop->first)
                    <flux:button type="button" x-on:click="focusLinkAfter($wire.addLink(), -1)" icon="plus" class="min-h-12 w-full cursor-pointer rounded-xl! border-2! border-royal! font-display text-base! font-extrabold! text-royal! hover:bg-blue-50! @min-[34rem]/page:w-auto">
                        {{ __('Add another link') }}
                    </flux:button>
                @else
                    <flux:button type="button" x-on:click="focusLinkAfter($wire.removeLink({{ $index }}), {{ $loop->index - 1 }})" variant="subtle" icon="x-mark" class="size-12! cursor-pointer" :aria-label="__('Remove product link :number', ['number' => $loop->iteration])" />
                @endif
            </div>
            <flux:error name="productLinks.{{ $index }}" id="product-link-{{ $index }}-error" />
        </div>
    @endforeach
</div>

<flux:field x-data="{
    checkPhotoSizes(files) {
        const limit = {{ $this::MAX_PHOTO_MB * 1024 * 1024 }}
        this.oversizedPhotos = files.filter(file => file.size > limit).map(file => file.name)
        if (this.oversizedPhotos.length) {
            files.splice(0, files.length, ...files.filter(file => file.size <= limit))
        }
    },
    async removePhoto(index) {
        const group = this.$root
        await this.$wire.removePhoto(index)
        await this.$nextTick()
        const previous = group.querySelectorAll('[data-flux-file-item-remove]')[index - 1]
        const target = previous ?? group.querySelector('[data-flux-file-upload-dropzone]')
        target?.focus()
    },
}">
    <flux:label>{{ __('Photos') }} <span class="font-sans font-medium">{{ __('(optional)') }}</span></flux:label>
    <flux:file-upload wire:model="photos" multiple accept="image/*" x-on:change.capture.self="checkPhotoSizes($event.target.files)"
        class="cursor-pointer rounded-xl focus-within:outline-2 focus-within:outline-offset-4 focus-within:outline-royal">
        <flux:file-upload.dropzone inline with-progress role="button" icon:variant="outline" :text="__('Up to 10 photos, :size MB each', ['size' => $this::MAX_PHOTO_MB])"
            class="justify-center rounded-xl! border-slate-400! bg-white! hover:bg-blue-50! in-data-dragging:bg-blue-50! [&_*]:cursor-pointer [&_svg]:size-9! [&_svg]:text-royal! [&_.text-xs]:text-sm! [&_.text-xs]:text-slate-600!">
            <x-slot:heading>
                <span class="text-base"><strong class="font-display font-extrabold text-royal">{{ __('Choose photos') }}</strong> <span class="hidden @min-[30rem]/page:inline">{{ __('or drag them here') }}</span></span>
            </x-slot:heading>
        </flux:file-upload.dropzone>
    </flux:file-upload>
    <div role="alert" wire:ignore>
        <template x-for="(name, index) in oversizedPhotos" :key="index">
            <p class="mt-2 text-base text-red-700">
                <strong x-text="name"></strong> {{ __('is too large. Please choose a photo of :size MB or less.', ['size' => $this::MAX_PHOTO_MB]) }}
            </p>
        </template>
    </div>
    @foreach ($photos as $index => $photo)
        <flux:file-item wire:key="photo-{{ $photo->getFilename() }}" icon="photo" :heading="$photo->getClientOriginalName()" :size="$photo->getSize()" :invalid="$errors->has('photos.'.$index)">
            <x-slot:actions>
                <flux:file-item.remove x-on:click="removePhoto({{ $index }})" :aria-label="__('Remove :photo', ['photo' => $photo->getClientOriginalName()])"
                    :aria-describedby="$errors->has('photos.'.$index) || ($loop->last && $errors->has('photos')) ? 'photos-error' : null" />
            </x-slot:actions>
        </flux:file-item>
    @endforeach
    <flux:error name="photos" id="photos-error" />
</flux:field>
