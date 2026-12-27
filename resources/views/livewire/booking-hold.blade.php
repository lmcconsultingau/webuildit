@if ($holdUntil)
    <div wire:key="hold-{{ $holdUntil }}" class="flex items-center gap-3 text-lg @3xl/page:text-xl"
        x-data="{
            seconds: {{ max(0, $holdUntil - now()->timestamp) }},
            init() {
                const end = Date.now() + this.seconds * 1000
                this.timer = setInterval(() => {
                    this.seconds = Math.max(0, Math.ceil((end - Date.now()) / 1000))
                    if (!this.seconds) {
                        clearInterval(this.timer)
                        this.$dispatch('hold-expired')
                    }
                }, 1000)
            },
            destroy() { clearInterval(this.timer) }
        }">
        <flux:icon.clock class="size-7 shrink-0 text-royal" />
        <p x-show="seconds">
            {{ __('We’re holding your time for another') }}
            <strong role="timer" class="font-display text-xl text-royal tabular-nums" x-text="Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0')"></strong>
        </p>
        <p x-cloak x-show="!seconds" role="alert">{{ __('Your hold has expired. Go back to choose a start time again.') }}</p>

        <flux:modal name="release-time" class="min-w-0! max-w-[min(28rem,90%)] rounded-2xl! [&_button:enabled]:cursor-pointer"
            x-init="
                const dialog = $el.querySelector('dialog')
                dialog.setAttribute('aria-labelledby', 'release-time-heading')
                dialog.setAttribute('aria-describedby', 'release-time-description')
            ">
            <flux:heading id="release-time-heading" level="3" class="pe-7 font-display text-2xl! font-extrabold! text-slate-950">
                {{ __('Release your reserved time?') }}
            </flux:heading>
            <p id="release-time-description" class="mt-3 text-lg">{{ __('Editing these details will release your reserved time. You may need to choose another time.') }}</p>
            <div class="mt-6 grid gap-3">
                <flux:modal.close>
                    <flux:button type="button" autofocus variant="primary" class="min-h-12 w-full rounded-xl! bg-sunshine! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
                        {{ __('Keep my time') }}
                    </flux:button>
                </flux:modal.close>
                <flux:button type="button" x-on:click="goToStep(editStep)" wire:loading.attr="disabled"
                    class="min-h-12 w-full rounded-xl! border-2! border-royal! font-display text-base! font-extrabold! text-royal! hover:bg-blue-50!">
                    {{ __('Continue editing') }}
                </flux:button>
            </div>
        </flux:modal>
    </div>
@endif
