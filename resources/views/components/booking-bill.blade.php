@props(['booking', 'bill'])

@use('App\Actions\BookingBill')

<dl {{ $attributes->class('grid gap-3 tabular-nums [&>div]:flex [&>div]:flex-wrap [&>div]:justify-between [&>div]:gap-x-3 [&_dd]:font-semibold') }}>
    <div>
        <dt>{{ __('Labour') }}</dt>
        <dd>{{ BookingBill::money($bill->labourCents) }}</dd>
    </div>
    <div>
        <dt>{{ __('Travel') }}</dt>
        <dd>{{ $bill->travelCents ? BookingBill::money($bill->travelCents) : __('Free') }}</dd>
    </div>
    <div class="border-t border-slate-300 pt-3 font-bold">
        <dt>{{ __('Final total') }}</dt>
        <dd>{{ BookingBill::money($bill->totalCents) }}</dd>
    </div>
    <div>
        <dt>{{ __('Deposit paid') }}</dt>
        <dd>{{ '−$'.$booking::DEPOSIT }}</dd>
    </div>
    @if ($booking->final_paid_cents)
        <div>
            <dt>{{ __('Final payment') }} ({{ BookingBill::methodLabel($booking->final_payment_method) }})</dt>
            <dd>{{ '−'.BookingBill::money($booking->final_paid_cents) }}</dd>
        </div>
    @endif
    <div class="border-t border-slate-300 pt-3 font-display text-xl font-extrabold text-royal">
        <dt>{{ __('Balance due') }}</dt>
        <dd>{{ BookingBill::money($bill->balanceCents - ($booking->final_paid_cents ?? 0)) }}</dd>
    </div>
</dl>
