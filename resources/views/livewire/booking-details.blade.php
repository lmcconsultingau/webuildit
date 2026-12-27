@include('livewire.contact-fields', [
    'guestHint' => __('You can book as a guest. Already have an account?'),
    'loginAction' => 'loginForBooking',
])

@include('livewire.booking-hold')

@include('livewire.booking-summary')
