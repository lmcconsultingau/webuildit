<?php

namespace App\Actions;

use App\Livewire\Forms\ContactDetails;
use App\Models\AssistedDraft;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use App\Notifications\BookingDecision;
use App\Notifications\BookingUpdate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class IssueAssistedBooking
{
    public const OPTIONS = [
        'offer' => 'Email the visit for approval',
        'link' => 'Email a deposit link',
        'cash' => 'Cash received',
        'payid' => 'PayID transfer verified',
    ];

    public function __construct(private CustomerSearch $customers, private BookingHolds $holds, private BookingDeposit $deposits) {}

    /** @param  list<string>  $warnings */
    public function __invoke(string $draftId, int $revision, ?int $accountId, array $warnings, string $choice,
        string $method, string $notes, ?CarbonImmutable $deadline): BookingRequest
    {
        $administrator = auth()->user();
        abort_unless($administrator?->hasVerifiedEmail() && $administrator->can('access administration'), 403);
        abort_unless(isset(self::OPTIONS[$choice]) && ($choice === 'offer' || isset(QuoteLifecycle::APPROVAL_METHODS[$method])), 422);
        $draft = AssistedDraft::activeFor($administrator->id, true)->find($draftId);
        if (! $draft || $draft->revision !== $revision || $draft->payload['step'] !== 'visit') {
            $this->stale();
        }
        $payload = $draft->payload;
        $visit = $payload['visit'] ?? null;
        abort_unless($visit && $visit['pricedAddress'] && ! $visit['needsHelp'] && $visit['startTime'] && $visit['visitDate'], 422);
        $start = CarbonImmutable::parse($visit['visitDate'].' '.$visit['startTime'], BookingSchedule::ZONE);
        $minutes = $visit['minutes'];
        $labour = $visit['quotedLabour'] ?? BookingRequest::labourFor($minutes);
        $travel = $visit['travelFee'];
        $approval = $visit['exceptionApproval'] ?? null;
        if (! $start->isFuture() || $minutes < 60 || $minutes > 600 || $minutes % 30 !== 0
            || $travel === null || $travel < 0 || $labour < 0 || $labour + $travel < BookingRequest::DEPOSIT
            || ($warnings && (! $approval || $approval['administrator'] !== $administrator->id || $approval['warnings'] !== $warnings))) {
            $this->stale();
        }

        $details = $payload['details'];
        if (in_array($choice, ['offer', 'link'], true) && blank($details['email'])) {
            throw ValidationException::withMessages(['bookingAction' => __('Add a customer email address first.')]);
        }
        $details['mobile'] = ContactDetails::normaliseMobile($details['mobile']);
        $quote = $visit['quoteReference'] ? QuoteRequest::where('reference', $visit['quoteReference'])->first() : null;
        if ($visit['quoteReference'] && (! $quote || $quote->currentStage() !== QuoteStage::Accepted || $quote->version() !== $visit['quoteVersion'])) {
            $this->stale();
        }
        $account = $quote ? $quote->user_id : $this->customers->verifiedAccount($details)?->id;
        if ($account !== $accountId) {
            throw ValidationException::withMessages(['submission' => __('The customer’s account has changed. Review their details before continuing.')]);
        }

        $reference = (string) Str::uuid();
        $booking = new BookingRequest([
            'reference' => $reference, 'user_id' => $account, 'details' => $details,
            'starts_at' => $start->utc(), 'minutes' => $minutes, 'labour' => $labour, 'travel_fee' => $travel,
            'status' => 'requested', 'stage' => BookingStage::AwaitingReview,
        ]);
        $booking->recordActivity(__('Booking created for customer'), $administrator->name);
        if ($warnings) {
            $booking->recordActivity(__('Exceptions approved'), $administrator->name,
                implode("\n", [...$warnings, $approval['reason']]), $approval['at']);
        }
        if ($choice !== 'offer') {
            $booking->approved_at = now();
            $booking->recordActivity(__('Customer approval recorded'), $administrator->name,
                trim(__(QuoteLifecycle::APPROVAL_METHODS[$method]).' · '.$start->format('j M Y, g:i a').' · $'.($labour + $travel)."\n".$notes));
        }
        if ($choice === 'link') {
            $this->holds->checkDepositLinkTime($start, $visit['pricedAddress']);
            $this->deposits->prepare($booking);
            $booking->recordActivity(__('Deposit link requested'), $administrator->name);
        } elseif ($choice !== 'offer') {
            $booking->fill(['status' => 'paid', 'stage' => BookingStage::Confirmed, 'payment_method' => $choice]);
            $booking->recordActivity(__('Deposit received'), $administrator->name, BookingBill::METHODS[$choice].' · $'.BookingRequest::DEPOSIT);
        }

        $directory = 'bookings/'.$reference;
        $hasPhotos = $quote ? ! empty($quote->job['photos']) : ! empty($payload['photos']);
        try {
            $booking->job = [
                'assisted' => true,
                'services' => $visit['services'], 'description' => $visit['description'],
                'address' => $visit['pricedAddress'], 'accessNotes' => $visit['accessNotes'],
                'productLinks' => array_values(array_filter($visit['productLinks'], 'filled')),
                'photos' => $draft->copyPhotosTo($directory, $quote),
                'simulated_travel' => false, 'reviewReasons' => [],
                ...($quote ? ['quote' => $quote->customerReference()] : []),
            ];
            $this->holds->schedule($booking, $start, $minutes, $visit['pricedAddress'],
                fn () => $this->saveBooking($draft, $booking, $quote, $choice, $deadline), $deadline);
        } catch (Throwable $exception) {
            if ($hasPhotos && ! BookingRequest::where('reference', $reference)->exists()) {
                rescue(fn () => Storage::disk()->deleteDirectory($directory));
            }
            throw $exception;
        }
        if (! empty($payload['photos'])) {
            DB::afterCommit(fn () => rescue(fn () => Storage::disk()->deleteDirectory('drafts/'.$draftId)));
        }

        return $booking;
    }

    private function saveBooking(AssistedDraft $draft, BookingRequest $booking, ?QuoteRequest $quote, string $choice, ?CarbonImmutable $deadline): void
    {
        DB::transaction(function () use ($draft, $booking, $quote, $choice, $deadline): void {
            $administrator = auth()->user();
            $current = AssistedDraft::activeFor($administrator->id, true)->lockForUpdate()->find($draft->id);
            $start = $booking->starts_at;
            if (! $current || $current->revision !== $draft->revision || ! $start?->isFuture()
                || ($booking->payment_due_at && ! $booking->payment_due_at->isFuture())) {
                $this->stale();
            }
            $booking->saveOrFail();
            if ($quote) {
                $this->linkQuote($quote, $booking);
            }
            if ($choice === 'offer') {
                if (! $deadline || ! $deadline->isFuture() || $deadline->gte($start) || $deadline->gt(now()->addDay())) {
                    throw ValidationException::withMessages(['replyBy' => __('Choose a future deadline before the visit and within 24 hours.')]);
                }
                $minutes = $booking->minutes;
                $labour = $booking->labour;
                $travel = $booking->travel_fee;
                if ($minutes === null || $minutes < 1 || $labour === null || $travel === null) {
                    $this->stale();
                }
                BookingManagement::offer($booking, $start, $deadline, $minutes, $labour, $travel, '');
                $booking->recordActivity(__('Visit sent for approval'), $administrator->name);
                $booking->saveOrFail();
            } elseif ($choice === 'link') {
                BookingDecision::requestDeposit($booking);
            } else {
                BookingUpdate::sendFor($booking);
            }
            $current->deleteOrFail();
        });
    }

    private function linkQuote(QuoteRequest $quote, BookingRequest $booking): void
    {
        $current = QuoteRequest::lockForUpdate()->find($quote->id);
        if (! $current || $current->currentStage() !== QuoteStage::Accepted || $current->managementVersion() !== $quote->managementVersion()
            || $current->minutes !== $booking->minutes || $current->labourPrice() !== $booking->labour
            || $current->travel_fee !== $booking->travel_fee || $current->job['address'] !== $booking->job['address']) {
            $this->stale();
        }
        $current->associateBooking($booking);
        $current->stage_changed_at = now();
        $current->saveOrFail();
    }

    private function stale(): never
    {
        throw ValidationException::withMessages(['submission' => __('The draft or quote has changed or already been used. Check My drafts before continuing.')]);
    }
}
