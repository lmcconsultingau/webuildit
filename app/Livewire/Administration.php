<?php

namespace App\Livewire;

use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\Enquiry;
use App\Models\EnquiryStage;
use App\Models\QuoteRequest;
use Carbon\CarbonImmutable;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('components.administration-layout')]
#[Title('Administration | We Build It')]
class Administration extends Component
{
    public function render(): View
    {
        $today = CarbonImmutable::today('Australia/Melbourne');
        $visits = BookingRequest::where('starts_at', '>=', $today->utc())
            ->where('starts_at', '<', $today->addDays(8)->utc())
            ->whereIn('stage', BookingStage::VISITS)
            ->orderBy('starts_at')->orderBy('id')
            ->get(['id', 'details', 'job', 'starts_at', 'minutes', 'stage', 'status', 'final_paid_at',
                'extra_minutes', 'worked_seconds', 'work_running_since', 'work_finished_at'])
            ->groupBy(fn (BookingRequest $visit): string => $visit->starts_at->setTimezone('Australia/Melbourne')->toDateString());

        return view('administration', [
            'today' => $today,
            'todayVisits' => $visits->pull($today->toDateString(), collect()),
            'upcoming' => $visits,
            'attention' => $this->attention(),
        ]);
    }

    /** @return array<string, int> */
    private function attention(): array
    {
        return array_filter([
            'approvals' => BookingRequest::needsAttention('approvals')->count(),
            'changes' => BookingRequest::needsAttention('changes')->count(),
            'quotes' => QuoteRequest::needsAttention()->count(),
            'enquiries' => Enquiry::where('stage', EnquiryStage::AwaitingUs)
                ->whereNull('pending_change_id')->count(),
            'payments' => BookingRequest::needsAttention('payments')->count(),
        ]);
    }
}
