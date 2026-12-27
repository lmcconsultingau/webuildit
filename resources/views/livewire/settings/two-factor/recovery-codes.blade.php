<div class="grid min-w-0 grid-cols-1 gap-4 rounded-2xl bg-blue-50 p-5 @3xl/page:p-6">
    <flux:heading level="3" class="font-display text-xl! font-extrabold! text-slate-950">{{ __('Recovery codes') }}</flux:heading>
    <p class="max-w-3xl text-pretty">{{ __('If you lose access to your authenticator app, you can log in with a recovery code. Save them somewhere safe. Each code works once.') }}</p>
    <div class="flex flex-wrap gap-3">
        @if (filled($recoveryCodes))
            <flux:button wire:click="hideRecoveryCodes" icon="eye-slash" variant="outline" aria-expanded="true" aria-controls="recovery-codes-section"
                class="min-h-11 cursor-pointer rounded-xl! border-royal! text-base! font-semibold! text-royal!">
                {{ __('Hide recovery codes') }}
            </flux:button>
            <flux:button wire:click="regenerateRecoveryCodes" icon="arrow-path" variant="ghost"
                wire:confirm="{{ __('This will replace all your current recovery codes. Continue?') }}"
                class="min-h-11 cursor-pointer rounded-xl! text-base! font-semibold! text-royal!">
                {{ __('Get new codes') }}
            </flux:button>
        @else
            <flux:button wire:click="viewRecoveryCodes" icon="eye" variant="outline" aria-expanded="false" aria-controls="recovery-codes-section"
                class="min-h-11 cursor-pointer rounded-xl! border-royal! text-base! font-semibold! text-royal!">
                {{ __('View recovery codes') }}
            </flux:button>
        @endif
    </div>
    <div id="recovery-codes-section" @class(['hidden' => ! $recoveryCodes && ! $errors->has('recoveryCodes')])>
        <flux:error name="recoveryCodes" />
        @if ($recoveryCodes)
            <ul class="grid grid-cols-1 gap-3 rounded-xl bg-white p-4 font-mono text-base @3xl/page:grid-cols-2">
                @foreach ($recoveryCodes as $code)
                    <li class="wrap-anywhere select-all">{{ $code }}</li>
                @endforeach
            </ul>
        @endif
    </div>
</div>
