@php($labour = $labour ?? $this->labourPrice)
<div class="flex justify-between gap-3">
    <dt>{{ $this->durationLabel }}</dt>
    <dd>{{ '$'.$labour }}</dd>
</div>
<div class="flex justify-between gap-3">
    <dt>{{ __('Travel') }}</dt>
    <dd>{{ match ($travelFee) { null => __('To confirm'), 0 => __('Free'), default => '$'.$travelFee } }}</dd>
</div>
<div class="flex flex-wrap justify-between gap-2 border-t border-slate-300 pt-3 font-display font-extrabold">
    <dt>{{ __('Estimated total') }}</dt>
    <dd class="text-royal">{{ $travelFee === null ? __('$:amount plus travel', ['amount' => $labour]) : '$'.($labour + $travelFee) }}</dd>
</div>
