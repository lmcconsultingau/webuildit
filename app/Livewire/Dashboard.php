<?php

namespace App\Livewire;

use App\Actions\ConfirmReviewedBooking;
use App\Models\BookingStage;
use App\Models\EnquiryStage;
use App\Models\QuoteStage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

#[Title('My account | We Build It')]
class Dashboard extends Component
{
    use WithPagination;

    public string $tab = 'bookings';

    public function mount(): void
    {
        $bill = request()->query('bill');
        if (is_string($bill) && Str::isUuid($bill) && auth()->user()->bookingRequests()->where('reference', $bill)->exists()) {
            $this->redirectRoute('booking', ['reference' => $bill]);

            return;
        }

        if (in_array(request()->query('tab'), ['quotes', 'enquiries'], true)) {
            $this->tab = request()->query('tab');
        }
    }

    public function confirmBooking(string $reference, string $version, ConfirmReviewedBooking $confirm): void
    {
        $user = auth()->user();
        abort_unless($user?->hasVerifiedEmail(), 403);
        $booking = $user->bookingRequests()->where('reference', $reference)->firstOrFail();
        $this->resetValidation();

        try {
            $confirm($booking, $version);
        } catch (ValidationException $error) {
            $this->addError('confirmation.'.$booking->id, $error->getMessage());

            return;
        } catch (Throwable $error) {
            report($error);
            $this->addError('confirmation.'.$booking->id, __('We couldn’t confirm this booking. Please check your booking details and try again.'));

            return;
        }

        $this->redirectRoute('booking', ['reference' => $reference]);
    }

    public function render(): View
    {
        $user = auth()->user();
        $visits = $user->bookingRequests()->select([
            'id', 'reference', 'job', 'status', 'starts_at', 'minutes', 'labour', 'travel_fee', 'deposit_check_pending', 'payment_due_at', 'payment_method', 'checkout_id', 'created_at',
            'stage', 'released_start_at', 'approved_at', 'refund_amount', 'refund_status', 'response_type', 'response_due_at', 'replacement_at', 'customer_message',
            'final_paid_at', 'final_labour_cents', 'final_paid_cents', 'work_finished_at', 'work_running_since', 'worked_seconds', 'extra_minutes',
        ]);

        $upcoming = (clone $visits)->where('stage', BookingStage::Confirmed)->where('starts_at', '>', now())
            ->orderBy('starts_at')->get();

        $quotes = $user->quoteRequests()->whereNotIn('stage', [QuoteStage::Verification, QuoteStage::Spam])
            ->with('booking:id,reference,status,stage,job,payment_due_at,payment_method,checkout_id')->latest('id');

        $enquiries = $user->enquiries()->whereNotIn('stage', [EnquiryStage::Verification, EnquiryStage::Spam])
            ->latest('updated_at')->latest('id');
        $columns = ['id', 'reference', 'subject', 'message', 'related_reference', 'updated_at', 'stage', 'unread'];
        $activeEnquiries = (clone $enquiries)->where('stage', '!=', EnquiryStage::Resolved)->simplePaginate(5, $columns, 'enquiries');
        $pastEnquiries = (clone $enquiries)->where('stage', EnquiryStage::Resolved)->simplePaginate(5, $columns, 'enquiryHistory');
        $related = collect($activeEnquiries->items())->concat($pastEnquiries->items())
            ->map(fn ($item) => strtoupper((string) $item->related_reference))->filter();
        $relatedUrls = [];
        foreach (['booking' => $user->bookingRequests(), 'quotes.show' => $user->quoteRequests()->whereNotIn('stage', [QuoteStage::Verification, QuoteStage::Spam])] as $route => $requests) {
            $prefix = $route === 'booking' ? 'WBI-' : 'WBI-Q-';
            $ids = $related->filter(fn (string $ref) => preg_match('/^'.$prefix.'[0-9]{5,18}$/D', $ref) === 1)
                ->map(fn (string $ref) => (int) substr($ref, strlen($prefix)));
            if ($ids->isNotEmpty()) {
                foreach ($requests->whereKey($ids->all())->get(['id', 'reference']) as $record) {
                    $relatedUrls[$record->customerReference()] = route($route, ['reference' => $record->reference]);
                }
            }
        }

        return view('dashboard', [
            'firstName' => $user->first_name ?: Str::before(trim($user->name), ' '),
            'upcoming' => $upcoming,
            'bookings' => (clone $visits)->whereNotIn('stage', BookingStage::HISTORY)
                ->whereNotIn('id', $upcoming->modelKeys())->latest('id')
                ->simplePaginate(5, pageName: 'bookings'),
            'history' => $visits->whereIn('stage', BookingStage::HISTORY)->latest('updated_at')->latest('id')
                ->simplePaginate(5, pageName: 'history'),
            'quotes' => (clone $quotes)->whereNot(fn (Builder $query) => $query->closed())->simplePaginate(5, pageName: 'quotes'),
            'quoteHistory' => $quotes->closed()->simplePaginate(5, pageName: 'quoteHistory'),
            'enquiries' => $activeEnquiries,
            'enquiryHistory' => $pastEnquiries,
            'relatedUrls' => $relatedUrls,
            'unreadEnquiries' => $enquiries->where('unread', true)->count(),
        ]);
    }
}
