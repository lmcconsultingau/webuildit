@props(['action', 'email', 'preview', 'metres' => null])

<div wire:key="review-preview" class="grid grid-cols-1 gap-4">
    <p class="text-sm text-slate-700">{{ __('Send to') }} <strong>{{ $email }}</strong></p>
    @if ($price = $preview['price'])
        <x-quote-estimate :minutes="$price['minutes']" :labour="$price['labour']" :travel="$price['travel']"
            :metres="$metres" show-deposit />
    @endif
    @if ($preview['message'] !== '')
        <p class="rounded-xl bg-blue-50 p-4 wrap-anywhere whitespace-pre-line">{{ $preview['message'] }}</p>
    @endif
    <p class="text-sm text-slate-700">
        {{ match ($action) {
            'decline' => __('Sending this message will close the request and move it to History.'),
            'information' => __('Response due by :date', ['date' => $preview['expiry']]),
            default => __('Valid until :date', ['date' => $preview['expiry']]),
        } }}
    </p>
    <flux:button wire:click="sendReview" variant="primary" class="min-h-12 cursor-pointer rounded-xl! bg-sunshine! font-display text-base! font-extrabold! text-slate-950! hover:bg-yellow-300!">
        {{ match ($action) {
            'decline' => __('Send and close request'),
            'information' => __('Send request'),
            default => __('Send estimate'),
        } }}
    </flux:button>
    <flux:button wire:click="editReview" class="min-h-12 cursor-pointer rounded-xl! border-royal! font-display text-base! font-bold! text-royal! hover:bg-blue-50!">
        {{ match ($action) {
            'decline' => __('Edit message'),
            'information' => __('Edit request'),
            default => __('Edit estimate'),
        } }}
    </flux:button>
</div>
