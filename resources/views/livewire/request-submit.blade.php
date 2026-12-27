<div class="grid w-full gap-2 @min-[40rem]/page:ms-auto @min-[40rem]/page:w-auto @min-[40rem]/page:justify-items-end">
    @if ($showJobFeedback)
        @if ($photos && ! $errors->hasAny(['photos', 'photos.*']))
            <p role="status">{{ trans_choice('{1} 1 photo attached|[2,*] :count photos attached', count($photos)) }}</p>
        @endif
        <p x-cloak x-show="oversizedPhotos.length > 0" class="font-semibold text-red-700">
            {{ __('Photos over :size MB won’t be included.', ['size' => $this::MAX_PHOTO_MB]) }}
        </p>
    @endif
    @if ($showJobFeedback && $errors->hasAny(['photos', 'photos.*']))
        <p role="alert" class="font-semibold text-red-700">{{ __('Check your photos. Some couldn’t be attached.') }}</p>
    @elseif ($errors->hasAny(['details.*', 'relatedReference', 'subject', 'message']) || ($showJobFeedback && $errors->any() && ! $errors->hasAny(['verification', 'submission'])))
        <p role="alert" class="font-semibold text-red-700">{{ __('Please check the highlighted fields above.') }}</p>
    @endif
    <flux:button type="submit" variant="primary" icon:trailing="arrow-right" wire:loading.attr="disabled" wire:target="photos"
        class="h-auto! min-h-14 w-full cursor-pointer rounded-xl! bg-sunshine! px-4! py-3! font-display text-base! @min-[22rem]/page:px-6! @min-[22rem]/page:text-lg! font-extrabold! whitespace-normal! text-slate-950! hover:bg-yellow-300! focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-royal @min-[40rem]/page:w-auto @3xl/page:text-xl!">
        {{ $submitLabel }}
    </flux:button>
</div>
