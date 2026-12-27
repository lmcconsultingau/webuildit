@props(['minutes', 'labour', 'travel', 'metres' => null, 'showDeposit' => false])
@use('App\Models\BookingRequest')

<dl class="grid gap-3">
    <div class="flex justify-between gap-3">
        <dt>{{ __('Labour (:duration)', ['duration' => BookingRequest::durationFor($minutes)]) }}</dt>
        <dd class="font-semibold">{{ '$'.$labour }}</dd>
    </div>
    <div class="flex justify-between gap-3">
        <dt>{{ $metres === null ? __('Travel') : __('Travel (:distance km)', ['distance' => number_format($metres / 1000, 1)]) }}</dt>
        <dd class="font-semibold">{{ $travel ? '$'.$travel : __('Free') }}</dd>
    </div>
    <div class="flex justify-between gap-3 border-t border-slate-200 pt-3 font-bold">
        <dt>{{ __('Estimated total') }}</dt>
        <dd class="text-royal">{{ '$'.($labour + $travel) }}</dd>
    </div>
    @if ($showDeposit)
        <div class="flex justify-between gap-3">
            <dt>{{ __('Deposit when booking') }}</dt>
            <dd class="font-semibold">{{ '$'.BookingRequest::DEPOSIT }}</dd>
        </div>
        <div class="flex justify-between gap-3 font-bold">
            <dt>{{ __('Estimated balance after deposit') }}</dt>
            <dd>{{ '$'.($labour + $travel - BookingRequest::DEPOSIT) }}</dd>
        </div>
    @endif
</dl>
