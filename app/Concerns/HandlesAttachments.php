<?php

namespace App\Concerns;

use App\Models\QuoteRequest;
use Closure;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

trait HandlesAttachments
{
    public const MAX_PHOTO_MB = 10;

    /** @var array<int, string> */
    public array $productLinks = [''];

    /** @var list<TemporaryUploadedFile> */
    public array $photos = [];

    /** @param Closure(list<string>): void $save */
    private function withJobPhotos(string $directory, Closure $save, ?QuoteRequest $quote = null): void
    {
        $paths = [];
        try {
            foreach ($quote?->job['photos'] ?? [] as $source) {
                $path = $directory.'/'.Str::random(40).'.'.pathinfo($source, PATHINFO_EXTENSION);
                if (dirname($source) !== 'quotes/'.$quote->reference || ! Storage::disk()->copy($source, $path)) {
                    throw ValidationException::withMessages(['submission' => __('We couldn’t add your quote photos to this booking. Please try again.')]);
                }
                $paths[] = $path;
            }

            foreach ($this->photos as $photo) {
                $paths[] = $this->storeJobPhoto($directory, $photo);
            }

            $save($paths);
        } finally {
            if ($paths && empty($this->submitted)) {
                rescue(fn () => Storage::disk()->delete($paths));
            }
        }
    }

    private function storeJobPhoto(string $directory, TemporaryUploadedFile $photo): string
    {
        $path = Storage::disk()->putFile($directory, $photo);
        if (! $path) {
            throw ValidationException::withMessages(['submission' => __('We couldn’t save your photos. Please try again.')]);
        }

        return $path;
    }

    public function addLink(): void
    {
        if ($this->canEditJob()) {
            $this->productLinks[] = '';
        }
    }

    public function removeLink(int $index): void
    {
        if ($this->canEditJob() && $index > 0) {
            unset($this->productLinks[$index]);
            $this->resetValidation('productLinks.'.$index);
        }
    }

    public function updatedPhotos(): void
    {
        $this->validateOnly('photos');
        $this->validateOnly('photos.*');
    }

    public function removePhoto(int $index): void
    {
        if ($this->canEditJob() && isset($this->photos[$index])) {
            $this->photos[$index]->delete();
            array_splice($this->photos, $index, 1);
            $this->resetValidation(['photos', 'photos.*']);
            $this->updatedPhotos();
        }
    }

    /** @return array<string, list<string>> */
    protected function attachmentRules(): array
    {
        return [
            'productLinks.*' => ['nullable', 'url:http,https'],
            'photos' => ['array', 'max:10'],
            'photos.*' => ['image', 'max:'.(self::MAX_PHOTO_MB * 1024)],
        ];
    }

    /** @return array<string, string> */
    protected function attachmentMessages(): array
    {
        return [
            'productLinks.*.url' => __('Enter a complete product link starting with https:// or http://.'),
            'photos.max' => __('Choose up to 10 photos.'),
            'photos.*.image' => __('Please choose an image file.'),
            'photos.*.max' => __('Each photo must be :size MB or smaller.', ['size' => self::MAX_PHOTO_MB]),
        ];
    }
}
