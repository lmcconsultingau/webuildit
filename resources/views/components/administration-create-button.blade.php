@props(['booking' => false, 'secondary' => false])

<flux:button :href="route($booking ? 'administration.bookings.create' : 'administration.quotes.create')"
    icon="plus" :variant="$secondary ? 'outline' : 'primary'"
    class="min-h-11 grow rounded-xl! font-bold! @xl/page:grow-0 {{ $secondary ? 'border-royal! text-royal! hover:bg-blue-50!' : 'bg-sunshine! text-slate-950! hover:bg-yellow-300!' }}">
    {{ $booking ? __('Create a booking') : __('Create a quote') }}
</flux:button>
