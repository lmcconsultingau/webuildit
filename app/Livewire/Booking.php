<?php

namespace App\Livewire;

use App\Actions\BookingAccess;
use App\Actions\BookingBalance;
use App\Actions\BookingDeposit;
use App\Actions\BookingHolds;
use App\Actions\BookingSchedule;
use App\Actions\BookingTravelDistance;
use App\Actions\ConfirmReviewedBooking;
use App\Actions\CustomerSearch;
use App\Actions\QuoteAccess;
use App\Actions\VerifyTurnstile;
use App\Concerns\HandlesJobDetails;
use App\Concerns\HandlesRequestSubmission;
use App\Concerns\SelectsVisitTime;
use App\Livewire\Forms\BookingDetails;
use App\Models\BookingRequest;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use App\Notifications\BookingAccessLink;
use App\Notifications\BookingUpdate;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use Livewire\WithFileUploads;
use RuntimeException;
use Stripe\Checkout\Session;
use Throwable;

/**
 * @property-read array<string, CarbonImmutable> $visitDays
 * @property-read array<string, array<string, CarbonImmutable>> $dailySlots
 * @property-read array<string, CarbonImmutable> $startTimes
 * @property-read int|null $simulatedMetres
 * @property-read bool $requiresReview
 */
#[Title('Book a visit | We Build It')]
class Booking extends Component
{
    use HandlesJobDetails, HandlesRequestSubmission, SelectsVisitTime, WithFileUploads;

    #[Locked]
    public ?string $quoteReference = null;

    #[Locked]
    public int $quoteVersion = 0;

    #[Locked]
    public ?int $quotedLabour = null;

    public string $travelScenario = 'automatic';

    public string $accessNotes = '';

    #[Locked]
    public int $step = 1;

    #[Locked]
    public int $minutes = 60;

    #[Locked]
    public ?int $travelFee = null;

    #[Locked]
    public bool $outsideArea = false;

    public ?string $visitDate = null;

    public ?string $startTime = null;

    public bool $needsHelp = false;

    public BookingDetails $details;

    #[Locked]
    public ?string $holdId = null;

    #[Locked]
    public ?int $holdUntil = null;

    #[Locked]
    public ?BookingRequest $submitted = null;

    #[Locked]
    public ?string $privateReference = null;

    #[Locked]
    public bool $linkSent = false;

    /** @var array{canPay: bool, message: string|null, confirming?: bool}|null */
    #[Locked]
    public ?array $paymentCheck = null;

    #[Locked]
    public string $reference;

    protected ?BookingRequest $preview = null;

    public function render(BookingDeposit $deposits): View
    {
        return view('livewire.booking', [
            'stripeConfigured' => $deposits->stripeConfigured(),
            'paymentFailure' => $this->submitted?->status === 'failed' ? $deposits->failureMessage($this->submitted) : null,
        ])->response(function (Response $response): void {
            $response->header('Permissions-Policy', 'payment=(self "https://js.stripe.com" "https://checkout.stripe.com")');
        });
    }

    public function mount(BookingDeposit $deposits, ?string $reference = null): void
    {
        $this->reference = (string) Str::uuid();
        $privateRoute = $reference !== null;
        $reference ??= request()->query('reference');
        $user = auth()->user();
        if (is_string($reference) && Str::isUuid($reference)) {
            $hasLink = BookingAccess::hasLink($reference);
            if ($privateRoute || $hasLink) {
                $this->privateReference = $reference;
                if (! $hasLink) {
                    return;
                }

                $this->submitted = BookingRequest::whereNull('user_id')->where('reference', $reference)->first();
                if (! $this->submitted || ! BookingAccess::allowed($this->submitted)) {
                    $this->submitted = null;

                    return;
                }
            } elseif (session()->hasAny(['booking.checkout.'.$reference, 'booking.result.'.$reference])) {
                $this->submitted = BookingRequest::where('reference', $reference)->firstOrFail();
            } elseif ($user?->hasVerifiedEmail()) {
                $this->submitted = $user->bookingRequests()->where('reference', $reference)->first();
            }
            if (! $this->submitted) {
                $source = QuoteRequest::whereRelation('booking', 'reference', $reference)->first();
                if ($source && QuoteAccess::allowed($source)) {
                    $this->submitted = $source->booking;
                }
            }
        }

        if ($this->submitted) {
            abort_if(BookingAccess::requiresNewLink($this->submitted), 403);
            $this->restoreSubmittedBooking($this->submitted, $deposits);

            return;
        }

        $source = request()->query('quote');
        if (! request()->has('draft') && is_string($source)) {
            $quote = QuoteRequest::where('reference', $source)->firstOrFail();
            abort_unless(QuoteAccess::allowed($quote), 404);
            if ($quote->currentStage() !== QuoteStage::Accepted) {
                $this->redirectRoute('quotes.show', $source);

                return;
            }

            $this->quoteReference = $source;
            $this->quoteVersion = $quote->version();
            $this->fill(Arr::only($quote->job, ['services', 'description', 'productLinks', 'address']));
            $this->details->fill($quote->details);
            $this->travelFee = $quote->travel_fee;
            $this->quotedLabour = $quote->labourPrice();
            $this->minutes = $quote->minutes;
            $this->visitDate = array_key_first($this->visitDays);
            $this->step = 2;

            return;
        }

        $repeat = request()->query('repeat');
        if (! request()->has('draft') && is_string($repeat) && Str::isUuid($repeat)) {
            abort_unless($user?->hasVerifiedEmail(), 404);
            $previous = $user->bookingRequests()->where('reference', $repeat)->firstOrFail();
            abort_unless($previous->canBookAgain(), 404);

            $this->initialiseRequestForm('booking.resume', fresh: true);
            $job = $previous->job;
            $this->services = $job['services'];
            $this->description = $job['description'];
            $this->address = $job['address'];
            $this->accessNotes = $job['accessNotes'] ?? '';
            $this->productLinks = empty($job['productLinks']) ? [''] : $job['productLinks'];
            $this->details->mobile = $user->mobile ?? $previous->details['mobile'] ?? '';
            $this->minutes = $previous->minutes ?? 60;

            return;
        }

        $this->initialiseRequestForm('booking.resume');
    }

    private function acceptedQuote(): QuoteRequest
    {
        $quote = QuoteRequest::where('reference', $this->quoteReference)->firstOrFail();
        abort_unless(QuoteAccess::allowed($quote), 403);
        if ($quote->currentStage() !== QuoteStage::Accepted || $quote->version() !== $this->quoteVersion) {
            throw ValidationException::withMessages(['submission' => __('This estimate is no longer available. Please return to your quote for the latest details.')]);
        }

        return $quote;
    }

    public function hydrate(): void
    {
        if ($this->submitted && BookingAccess::requiresNewLink($this->submitted)) {
            $this->privateReference = $this->submitted->reference;
            $this->submitted = null;
            $this->paymentCheck = null;
        }
        if ($this->privateReference && ($this->submitted?->user_id !== null || ! BookingAccess::hasLink($this->privateReference))) {
            $this->submitted = null;
            $this->paymentCheck = null;
        }

        if ($this->quoteReference && ! $this->submitted) {
            $quote = QuoteRequest::where('reference', $this->quoteReference)->firstOrFail();
            abort_unless(QuoteAccess::allowed($quote), 403);
        }
    }

    public function resendBookingLink(): void
    {
        abort_unless($this->privateReference && ! $this->submitted, 403);
        BookingAccess::throttle('link', $this->privateReference);
        $booking = BookingRequest::whereNull('user_id')->where('reference', $this->privateReference)->first();
        if ($booking && filled($booking->details['email'] ?? null)) {
            BookingAccess::throttle('recipient', $booking->details['email']);
            BookingAccessLink::sendFor($booking);
        }
        $this->linkSent = true;
    }

    public function confirmVisit(string $version, ConfirmReviewedBooking $confirm): void
    {
        $booking = $this->submitted;
        abort_unless($booking && ($this->privateReference === $booking->reference || $booking->user_id) && BookingAccess::allowed($booking), 403);

        try {
            $confirm($booking, $version);
        } catch (ValidationException $error) {
            $booking->refresh();
            throw $error;
        } catch (Throwable $error) {
            report($error);
            $booking->refresh();
            $this->addError('confirmation', __('We couldn’t confirm this booking. Please check your booking details and try again.'));

            return;
        }

        if ($booking->user_id) {
            $this->redirectRoute('booking', ['reference' => $booking->reference]);
        } else {
            $this->redirectRoute('bookings.show', $booking->reference);
        }
    }

    private function restoreDraft(string $draftId, bool $afterLogin): void
    {
        $saved = session()->cache()->get('booking.draft.'.$draftId);
        if (! $saved) {
            return;
        }

        $draft = decrypt($saved);
        $this->reference = $draftId;
        $this->fill($draft['state']);
        if ($this->quoteReference) {
            $this->hydrate();
        }
        $this->details->fill($afterLogin ? ['mobile' => $draft['details']['mobile'] ?: $this->details->mobile] : $draft['details']);
        $this->photos = array_values(array_filter(
            TemporaryUploadedFile::unserializeFromLivewireRequest($draft['photos']),
            fn (TemporaryUploadedFile $file): bool => $file->exists(),
        ));

        if ($this->step >= 3) {
            $this->checkVisit();
        } elseif ($this->step === 2) {
            $this->clearUnavailableSelection();
        }
    }

    public function dehydrate(): void
    {
        if ($this->privateReference) {
            return;
        }

        $key = 'booking.draft.'.$this->reference;
        if ($this->submitted) {
            session()->cache()->forget($key);

            return;
        }

        if ($this->step === 1 && ! Livewire::isLivewireRequest() && ! $this->services) {
            return;
        }

        session()->cache()->put($key, encrypt([
            'state' => $this->only([
                'step', 'quoteReference', 'quoteVersion', 'quotedLabour', 'services', 'description', 'productLinks', 'address', 'manualAddress',
                'suburb', 'postcode', 'accessNotes', 'visitDate', 'startTime', 'minutes',
                'travelScenario', 'travelFee', 'outsideArea', 'needsHelp', 'holdId', 'holdUntil',
            ]),
            'details' => $this->details->all(),
            'photos' => TemporaryUploadedFile::serializeMultipleForLivewireResponse($this->photos),
        ]), now()->addMinutes(config('session.lifetime')));
    }

    public function loginForBooking(): void
    {
        if ($this->submitted || $this->privateReference || auth()->check()) {
            return;
        }

        session()->put('booking.resume', $this->reference);
        redirect()->setIntendedUrl(route('booking'));
        $this->redirectRoute('login');
    }

    public function updating(string $property): void
    {
        abort_if($this->submitted !== null || $this->step === 4, 403);

        if ($this->quoteReference) {
            abort_unless($property === 'accessNotes' && $this->step === 1
                || in_array($property, ['visitDate', 'startTime'], true) && $this->step === 2
                || str_starts_with($property, 'details.') && $this->step === 3, 403);
        }

        if ($property === 'travelScenario') {
            abort_unless(app()->isLocal() && $this->step === 1, 403);
        }

        if ($this->step === 3) {
            abort_unless(str_starts_with($property, 'details.'), 403);
        } elseif ($this->step === 2) {
            abort_unless(in_array($property, ['visitDate', 'startTime', 'needsHelp'], true), 403);
        }
    }

    protected function canEditJob(): bool
    {
        return ! $this->quoteReference && $this->step === 1 && ! $this->submitted;
    }

    protected function offersSuggestions(): bool
    {
        return $this->simulatedMetres === null && filled(config('services.google.places_key'));
    }

    #[Computed]
    public function simulatedMetres(): ?int
    {
        if (! app()->isLocal()) {
            return null;
        }

        return match ($this->travelScenario) {
            'free' => 5000,
            'paid' => 15000,
            'review' => 25000,
            default => null,
        };
    }

    /** @return array<string, list<string>> */
    protected function rules(): array
    {
        return $this->jobRules() + ['accessNotes' => ['string']];
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return $this->jobMessages() + ['address.required' => __('Enter the address for your visit.')];
    }

    public function continueToDateAndTime(BookingTravelDistance $distance): void
    {
        if ($this->step !== 1) {
            return;
        }

        if ($this->quoteReference) {
            $this->acceptedQuote();
            $this->validate(['accessNotes' => ['string', 'max:5000']]);
            $this->showStep(2);

            return;
        }

        $this->validate($this->rules());

        $metres = $this->simulatedMetres ?? $this->jobDistance($distance);

        $this->outsideArea = $metres !== null && $metres > 20000;
        $this->travelFee = BookingRequest::travelFeeFor($metres);

        if (! $this->visitDate) {
            $this->visitDate = array_key_first($this->visitDays);
            if ($this->visitDate === CarbonImmutable::now(BookingSchedule::ZONE)->toDateString() && ! $this->startTimes) {
                $this->visitDate = array_keys($this->visitDays)[1] ?? null;
                unset($this->startTimes);
            }
        }
        $this->clearUnavailableSelection();
        $this->showStep(2);
    }

    public function backToJob(): void
    {
        if ($this->step !== 2) {
            return;
        }

        $this->resetValidation();
        $this->showStep(1);
    }

    private function showStep(int $step): void
    {
        $this->step = $step;
        $this->js("window.scrollTo(0, 0); document.querySelector('#your-job h2')?.focus({ preventScroll: true })");
    }

    public function adjustDuration(int $change): void
    {
        if ($this->quoteReference || $this->step !== 2 || ! in_array($change, [-30, 30], true)) {
            return;
        }

        $this->changeDuration($change);
    }

    protected function choosingVisitTime(): bool
    {
        return $this->step < 3;
    }

    protected function requiresOfferForShortNotice(): bool
    {
        return true;
    }

    protected function simulatedTravel(): bool
    {
        return $this->simulatedMetres !== null;
    }

    public function updatedVisitDate(): void
    {
        $this->startTime = null;
        $this->resetValidation();
    }

    public function updatedStartTime(): void
    {
        $this->resetValidation(['startTime', 'verification']);
    }

    public function updatedNeedsHelp(): void
    {
        $this->resetValidation();
    }

    #[Computed]
    public function durationLabel(): string
    {
        return BookingRequest::durationFor($this->submitted->minutes ?? $this->minutes);
    }

    public function continueToDetails(BookingHolds $holds, VerifyTurnstile $verify, ?string $token = null): void
    {
        if ($this->step !== 2) {
            return;
        }

        if ($this->quoteReference) {
            $this->acceptedQuote();
        }
        if (! $this->needsHelp) {
            $start = $this->validateVisitTime();

            if ($this->travelFee !== null && $start->greaterThanOrEqualTo(now()->addHours(4))) {
                try {
                    $verify($token, 'booking');
                    $owner = (string) Str::uuid();
                    $expires = $holds->reserve($owner, $start, $this->minutes, $this->visitAddress(), $this->simulatedMetres !== null);
                } finally {
                    if (filled($token) && ! isset($expires)) {
                        $this->js('window.turnstile?.reset()');
                    }
                }

                if ($expires === null) {
                    unset($this->startTimes);
                    $this->startTime = null;
                    $this->addError('startTime', __('That time is no longer available. Please choose another.'));

                    return;
                }

                $this->holdId = $owner;
                $this->holdUntil = $expires;
            }
        }

        $this->showStep(3);
    }

    public function backToDateAndTime(): void
    {
        if ($this->step < 3) {
            return;
        }

        if ($this->holdId !== null) {
            app(BookingHolds::class)->release($this->holdId);
            $this->reset('holdId', 'holdUntil');
        }

        $this->resetValidation();
        $this->showStep(2);
        unset($this->dailySlots, $this->visitDays, $this->startTimes);
        $this->clearUnavailableSelection();
    }

    private function checkVisit(bool $beforePayment = false): bool
    {
        if ($this->step < 3) {
            return false;
        }

        if ($this->needsHelp) {
            return true;
        }

        $start = $this->startTimes[$this->startTime] ?? null;

        $holds = app(BookingHolds::class);
        if (! $start || ($this->holdId && ! $holds->owns($this->holdId, $start, $this->minutes))) {
            if ($this->holdId) {
                $this->chooseAnotherTime(__('Your time is no longer held. Please choose a start time again.'));
            } else {
                $this->chooseAnotherTime();
            }

            return false;
        }

        $urgent = ! $this->holdId && $start->lt(now()->addHours(4));
        if (($urgent || ($beforePayment && $this->holdId)) && ! $holds->available(
            ['visit' => $start], $this->minutes, $this->visitAddress(), $this->simulatedTravel(), exceptHold: $this->holdId,
            customerRequest: $urgent,
        )) {
            $this->chooseAnotherTime();

            return false;
        }

        return true;
    }

    private function chooseAnotherTime(?string $message = null): void
    {
        $this->backToDateAndTime();
        $this->startTime = null;
        $this->addError($this->visitDays ? 'startTime' : 'visitDate', $message
            ?? __('Our schedule has changed and we can’t make that time. We’ve kept your details. Please choose another time.'));
    }

    #[Computed]
    public function requiresReview(): bool
    {
        $search = app(CustomerSearch::class);
        if ($search->requiresBookingReview(auth()->user()?->id, $this->details->email, $this->details->mobile)) {
            return true;
        }

        if ($this->quoteReference) {
            $quote = QuoteRequest::where('reference', $this->quoteReference)->firstOrFail();
            abort_unless(QuoteAccess::allowed($quote), 403);

            return $search->requiresBookingReview($quote->user_id, $quote->details['email'] ?? '', $quote->details['mobile'] ?? '');
        }

        return false;
    }

    public function continueToReview(): void
    {
        if ($this->step !== 3 || ! $this->checkVisit()) {
            return;
        }

        $this->details->validate();
        $this->showStep(4);
    }

    public function editBooking(int $step): void
    {
        if ($this->submitted || $this->step !== 4 || ! in_array($step, [1, 2, 3], true)) {
            return;
        }

        $this->resetValidation();

        if ($step === 3) {
            if ($this->checkVisit()) {
                $this->showStep(3);
            }

            return;
        }

        $this->backToDateAndTime();

        if ($step === 1) {
            $this->backToJob();
        }
    }

    public function submitBooking(BookingDeposit $deposits, BookingHolds $holds, VerifyTurnstile $verify, ?string $token = null): void
    {
        if ($this->submitted || $this->step !== 4) {
            return;
        }

        $reference = $this->holdId ?? $this->reference;
        $this->submitOnce('booking', $reference, $token, function () use ($reference, $deposits, $holds, $verify, $token): void {
            $existing = BookingRequest::where('reference', $reference)->first();
            if ($existing) {
                $this->restoreSubmittedBooking($existing, $deposits);

                return;
            }

            if (! $this->checkVisit(beforePayment: true)) {
                return;
            }

            $quote = $this->quoteReference ? $this->acceptedQuote() : null;
            if ($quote && ! $this->holdId) {
                throw ValidationException::withMessages(['submission' => __('Please select another available time.')]);
            }

            $details = $this->details->validate();

            $payNow = $this->holdId && ! $this->requiresReview;
            if ($payNow && app()->environment('local', 'testing') && ! $deposits->stripeConfigured()) {
                Flux::modal('booking-preview')->show();

                return;
            }

            $checkout = $payNow
                ? $deposits->checkout($reference, $details['email'])
                : null;

            if (! $this->holdId) {
                $this->resetValidation('verification');
                $verify($token, 'booking');
            }

            $this->withJobPhotos('bookings/'.$reference, function (array $paths) use ($details, $checkout, $holds, $deposits, $quote): void {
                $booking = $this->makeBooking($details, $paths, $checkout);

                try {
                    if (! $this->holdId || (! $quote && $booking->status === 'requested')) {
                        $this->saveBookingRequest($booking);
                        if ($this->holdId) {
                            $holds->release($this->holdId);
                        }
                    } elseif (! $holds->submit($booking, quote: $quote)) {
                        $this->chooseAnotherTime();

                        return;
                    }
                } catch (Throwable $error) {
                    // A hold can fail to release after the database has committed.
                    $saved = $booking->fresh();
                    if (! $saved || $saved->reference !== $booking->reference) {
                        throw $error;
                    }

                    report($error);
                    $this->restoreSubmittedBooking($saved, $deposits);

                    return;
                }

                $this->submitted = $booking;
                if ($checkout) {
                    session()->cache()->put('booking.card.'.$booking->reference, $checkout->client_secret, $booking->payment_due_at);
                }
            }, $quote);
        });
    }

    private function restoreSubmittedBooking(BookingRequest $booking, BookingDeposit $deposits): void
    {
        if (BookingAccess::requiresNewLink($booking)) {
            $this->privateReference = $booking->reference;

            return;
        }

        $this->submitted = $booking;
        if (BookingBalance::amount($booking)) {
            $this->refreshBalance(app(BookingBalance::class));
        } else {
            $this->paymentCheck = $deposits->check($booking, restorePaymentForm: true);
        }
    }

    private function balanceBooking(): BookingRequest
    {
        $booking = $this->submitted;
        abort_unless($booking && ! BookingAccess::requiresNewLink($booking), 403);
        if (BookingAccess::allowed($booking)) {
            return $booking;
        }
        abort_if($booking->user_id !== null, 403);
        if (! session()->hasAny(['booking.checkout.'.$booking->reference, 'booking.result.'.$booking->reference])) {
            $quote = QuoteRequest::whereRelation('booking', 'reference', $booking->reference)->first();
            abort_unless($quote && QuoteAccess::allowed($quote), 403);
        }

        return $booking;
    }

    public function payBalance(BookingBalance $balances): void
    {
        $booking = $this->balanceBooking();
        $this->resetValidation();
        if ($booking->final_checkout_id || ! BookingBalance::amount($booking)) {
            $this->refreshBalance($balances);

            return;
        }

        $balances->start($booking);
        $this->paymentCheck = null;
        $this->focusResult();
    }

    public function refreshBalance(BookingBalance $balances, bool $polling = false): void
    {
        $booking = $this->balanceBooking();
        if (! BookingBalance::amount($booking)) {
            $this->paymentCheck = null;
        } elseif (! $booking->final_checkout_id) {
            $this->paymentCheck = ['canPay' => true, 'message' => $balances->failureMessage($booking)];
        } elseif (! $polling || ! ($this->paymentCheck['canPay'] ?? true) || ! $booking->final_checkout_expires_at?->isFuture()) {
            $this->paymentCheck = $balances->check($booking, restore: true);
        }
        if ($booking->final_paid_at) {
            $this->focusResult();
        }
    }

    private function saveBookingRequest(BookingRequest $booking): void
    {
        DB::transaction(function () use ($booking): void {
            if (! $booking->save()) {
                throw new RuntimeException('Booking request could not be saved.');
            }

            BookingUpdate::sendFor($booking);
        });
    }

    public function refreshDeposit(BookingDeposit $deposits, bool $afterPayment = false): void
    {
        if ($this->submitted?->status === 'pending') {
            $check = $deposits->check($this->submitted, restorePaymentForm: true);
            if ($afterPayment || ($check['confirming'] ?? false) || ($this->paymentCheck && ! $this->paymentCheck['canPay'])) {
                $this->paymentCheck = $check;
            }
        }

        if ($this->submitted?->checkout_id && $this->submitted->status !== 'pending') {
            session()->cache()->forget('booking.card.'.$this->submitted->reference);
            $this->focusResult();
        }
    }

    public function previewResult(string $status, BookingDeposit $deposits): void
    {
        abort_unless(app()->isLocal() && ! $this->submitted && $this->step === 4 && $this->holdId
            && ! $this->requiresReview && in_array($status, ['paid', 'pending', 'expired'], true)
            && ! $deposits->stripeConfigured(), 403);

        Flux::modal('booking-preview')->close();

        if (! $this->checkVisit(beforePayment: true)) {
            return;
        }

        $this->preview = $this->makeBooking($this->details->validate());
        $this->preview->status = $status;
        $this->focusResult();
    }

    /**
     * @param  array{firstName: string, lastName: string, email: string, mobile: string}  $details
     * @param  list<string>  $paths
     */
    private function makeBooking(array $details, array $paths = [], ?Session $checkout = null): BookingRequest
    {
        $start = $this->needsHelp ? null : $this->startTimes[$this->startTime]->utc();

        $payNow = $this->holdId && ! $this->requiresReview;
        $reasons = $this->holdId ? [] : $this->reviewReasons($start);
        if ($this->requiresReview) {
            $reasons[] = __('Two or more missed appointments in the past 12 months. Check the booking before offering a time.');
        }

        return new BookingRequest([
            'reference' => $this->holdId ?? $this->reference,
            'user_id' => auth()->id(),
            'details' => $details,
            'job' => [
                'services' => $this->services,
                'description' => $this->description,
                'address' => $this->visitAddress(),
                'simulated_travel' => $this->simulatedMetres !== null,
                'reviewReasons' => $reasons,
                'accessNotes' => $this->accessNotes,
                'photos' => $paths,
                'productLinks' => array_values(array_filter($this->productLinks, 'filled')),
            ],
            'starts_at' => $start,
            'minutes' => $this->needsHelp ? null : $this->minutes,
            'labour' => $this->needsHelp ? null : $this->labourPrice(),
            'travel_fee' => $this->travelFee,
            'status' => $payNow ? 'pending' : 'requested',
            'payment_method' => $payNow ? 'stripe' : null,
            'payment_due_at' => $checkout
                ? CarbonImmutable::createFromTimestampUTC($checkout->expires_at)
                : ($payNow ? now()->addMinutes(30) : null),
            'checkout_id' => $checkout?->id,
        ]);
    }
}
