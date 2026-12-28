@use('Illuminate\Support\Facades\URL')

<div wire:key="assisted-step-{{ $step }}" class="grid grid-cols-1 gap-5 [&_h2]:font-display [&_h2]:text-2xl! [&_h2]:font-extrabold! [&_h2]:tracking-tight [&_h2]:text-slate-950">
    <flux:heading level="2" id="assisted-step" tabindex="-1" class="focus:outline-none">
        {{ match ($step) {
            'job' => __('Job details'),
            'schedule' => __('Date and time'),
            'adjust' => $quoteReference ? __('Set a visit time') : __('Adjust visit details'),
            'visit' => __('Review booking'),
            'pricing' => __('Pricing'),
            'review' => __('Quote preview'),
        } }}
    </flux:heading>

    @if ($quoteReference)
        <p class="font-bold text-royal">{{ __('Accepted quote') }} {{ $this->sourceQuote->customerReference() }}</p>
    @endif

    @if ($step === 'job')
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-blue-50 p-5">
            <div>
                <p class="text-lg font-bold">{{ $details->firstName }} {{ $details->lastName }}</p>
                <p>{{ $details->mobile }}</p>
                @if ($details->email)
                    <p>{{ $details->email }}</p>
                @endif
            </div>
            @unless ($quoteReference)
                <flux:button wire:click="editCustomer" wire:loading.attr="disabled" wire:target="photos" class="border-royal! text-royal! hover:bg-blue-50!">{{ __('Edit customer') }}</flux:button>
            @endunless
        </div>
        @if ($quoteReference)
            <x-administration-quote-job :job="$this->sourceQuote->job" :directory="'quotes/'.$quoteReference">
                <x-quote-estimate :$minutes :labour="$this->labourPrice" :travel="$travelFee" :$metres show-deposit />
            </x-administration-quote-job>
        @endif
        <flux:card class="rounded-2xl!">
            <form wire:submit="{{ $booking ? 'prepareSchedule' : 'preparePricing' }}" novalidate
                x-data="{
                    oversizedPhotos: [],
                    async removeDraftPhoto(index) {
                        const form = this.$root
                        await this.$wire.removeDraftPhoto(index)
                        await this.$nextTick()
                        const previous = form.querySelectorAll('[data-remove-draft-photo]')[index - 1]
                        const target = previous ?? form.querySelector('[data-flux-file-upload-dropzone]')
                        target?.focus()
                    },
                }"
                class="grid grid-cols-1 gap-6 [&_:is(input,textarea)[data-flux-control]]:placeholder:text-slate-600">
                @unless ($quoteReference)
                    @include('livewire.job-fields', ['assisted' => true])
                    <flux:error name="submission" />
                    @if ($draftPhotos)
                        <div class="flex flex-wrap gap-3">
                            @foreach ($draftPhotos as $index => $path)
                                <div wire:key="draft-photo-{{ $path }}" class="grid gap-1">
                                    <img src="{{ URL::temporarySignedRoute('job-photos.show', now()->addMinutes(10), ['path' => $path]) }}"
                                        class="size-28 rounded-xl object-cover" alt="{{ __('Job photo :number', ['number' => $loop->iteration]) }}">
                                    <flux:button data-remove-draft-photo x-on:click="removeDraftPhoto({{ $index }})" type="button" variant="ghost" icon="trash"
                                        :aria-label="__('Remove photo :number', ['number' => $loop->iteration])" class="text-red-700!">{{ __('Remove') }}</flux:button>
                                </div>
                            @endforeach
                        </div>
                    @endif
                    @include('livewire.address-fields', ['forVisit' => false, 'assisted' => true])
                @endunless
                @if ($booking)
                    <flux:textarea wire:model.live.debounce.400ms="accessNotes" rows="2" maxlength="5000"
                        :label="__('Parking and access (optional)')" :placeholder="__('Parking, stairs, gates or access instructions')" />
                @endif
                <div class="flex flex-wrap justify-end gap-3">
                    <flux:button type="submit" wire:loading.attr="disabled" wire:target="photos,preparePricing,prepareSchedule" variant="primary" icon:trailing="arrow-right" class="bg-sunshine! text-slate-950! hover:bg-yellow-300!">
                        {{ $booking ? __('Continue to date and time') : __('Continue to pricing') }}
                    </flux:button>
                </div>
            </form>
        </flux:card>
    @elseif ($step === 'schedule')
        @include('livewire.assisted-booking')
    @else
        <div class="grid grid-cols-1 items-start gap-5 @3xl/page:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
            <div class="grid grid-cols-1 gap-5">
                <x-administration-customer :details="$details->all()" :subject="$booking ? __('We Build It booking') : __('We Build It quote')" />
                <x-administration-quote-job :directory="$quoteReference ? 'quotes/'.$quoteReference : 'drafts/'.$draftId" :job="$this->sourceQuote?->job ?? [
                    'services' => $services,
                    'description' => $description,
                    'address' => $this->visitAddress,
                    'metres' => $metres,
                    'productLinks' => array_values(array_filter($productLinks, 'filled')),
                    'photos' => $draftPhotos,
                ]">
                    @if ($booking && filled($accessNotes))
                        <div>
                            <p class="font-bold">{{ __('Parking and access') }}</p>
                            <p class="mt-1 whitespace-pre-line">{{ $accessNotes }}</p>
                        </div>
                    @endif
                    <flux:button wire:click="editJob" class="border-royal! text-royal! hover:bg-blue-50!">{{ $quoteReference ? __('Edit access notes') : __('Edit job details') }}</flux:button>
                </x-administration-quote-job>
            </div>
            @if ($booking)
                @include('livewire.assisted-booking')
            @else
                @include('livewire.assisted-quote')
            @endif
        </div>
    @endif
</div>
