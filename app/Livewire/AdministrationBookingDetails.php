<?php

namespace App\Livewire;

use App\Actions\BookingBalance;
use App\Actions\BookingBill;
use App\Actions\BookingDeposit;
use App\Actions\BookingHolds;
use App\Actions\BookingManagement;
use App\Actions\BookingRefund;
use App\Actions\BookingTravelDistance;
use App\Actions\BookingWork;
use App\Actions\QuoteLifecycle;
use App\Concerns\HasDeclineReasons;
use App\Livewire\Forms\AssistedDetails;
use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\Enquiry;
use App\Notifications\BookingDecision;
use App\Notifications\BookingReceipt;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('components.administration-layout')]
#[Title('Booking details | We Build It')]
class AdministrationBookingDetails extends Component
{
    use HasDeclineReasons;

    public BookingRequest $booking;

    public bool $showAllActivity = false;

    #[Locked]
    public string $version;

    #[Locked]
    public string $action = '';

    public string $visit = '';

    public string $deadline = '';

    public ?int $minutes = null;

    public ?int $labour = null;

    public ?int $travel = null;

    public string $message = '';

    public string $cancellationBy = '';

    public string $correction = '';

    public string $contactedAt = '';

    #[Locked]
    public ?int $suggestedRefund = null;

    public ?int $refund = null;

    #[Locked]
    public ?int $checkedRefundCount = null;

    public AssistedDetails $contact;

    public string $address = '';

    public string $description = '';

    public string $accessNotes = '';

    /** @var list<string> */
    public array $services = [];

    public string $links = '';

    #[Locked]
    public ?string $checkedAddress = null;

    #[Locked]
    public ?int $calculatedTravel = null;

    public bool $confirmPrice = false;

    public ?int $extraMinutes = null;

    /** @var array{heading:string, text:string, deadline:int}|null */
    #[Locked]
    public ?array $workWarning = null;

    public bool $customerApproved = false;

    public string $approvalMethod = '';

    public string $approvalNotes = '';

    public bool $approvalConfirmed = false;

    public string $finalLabour = '';

    public string $paymentEmail = '';

    #[Locked]
    public bool $editingPaymentEmail = false;

    public string $finalMethod = '';

    public bool $paymentReceived = false;

    public bool $depositVerified = false;

    public string $newDepositMethod = '';

    public function mount(BookingRequest $booking, BookingHolds $holds): void
    {
        $this->booking = $booking;
        $this->version = $booking->managementVersion();
        $this->workWarning = $holds->workWarning($booking);
    }

    public function begin(string $action): void
    {
        $this->resetValidation();
        $this->checkEmailForAction($action);
        if ($action !== '' && (in_array($action, BookingWork::IMMEDIATE, true) || ! isset(BookingManagement::options($this->booking)[$action]))) {
            throw ValidationException::withMessages(['management' => __('Refresh to check the latest booking status.')]);
        }

        $this->action = $action;
        $this->reset('approvalMethod', 'approvalNotes', 'approvalConfirmed', 'correction');
        $this->reset('message', 'reason', 'deadline', 'confirmPrice', 'checkedAddress', 'calculatedTravel', 'extraMinutes', 'customerApproved', 'depositVerified', 'newDepositMethod');
        $booking = $this->booking;
        $this->minutes = $booking->minutes ?? 60;
        $this->labour = $booking->labour ?? BookingRequest::labourFor($this->minutes);
        $this->travel = $booking->travel_fee;
        $this->visit = $action === 'approve' ? ($booking->starts_at?->timezone('Australia/Melbourne')->format('Y-m-d\TH:i') ?? '') : '';
        if ($action === 'edit') {
            $this->contact->fill($booking->details);
            $job = $booking->job;
            $this->address = $job['address'];
            $this->description = $job['description'];
            $this->accessNotes = $job['accessNotes'] ?? '';
            $this->services = $job['services'];
            $this->links = implode("\n", $job['productLinks'] ?? []);
        }
        if ($action === 'cancel') {
            $this->reset('cancellationBy', 'contactedAt', 'suggestedRefund', 'refund');
            if ($booking->stage === BookingStage::RescheduleRequested) {
                $this->cancellationBy = 'business';
                $this->message = __('We’re sorry we couldn’t arrange a new time. We’ll refund your full $20 deposit.');
            } elseif ($booking->stage === BookingStage::CancellationRequested) {
                $this->cancellationBy = 'customer';
                $this->suggestedRefund = $this->refund = $booking->suggestedRefund('customer');
                $this->message = __('We’ve cancelled your visit as requested.');
            }
        }
    }

    private function checkEmailForAction(string $action): void
    {
        if (in_array($action, ['approve', 'move', 'ask'], true) && blank($this->booking->details['email'] ?? null)) {
            throw ValidationException::withMessages(['management' => __('Add an email address in Edit details before sending an offer or request.')]);
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'correction') {
            $this->reset('visit', 'approvalMethod', 'approvalNotes', 'approvalConfirmed');
            $this->resetValidation();
        }
        if ($this->action === 'cancel' && ! in_array($this->booking->stage, [BookingStage::CancellationRequested, BookingStage::RescheduleRequested], true)
            && in_array($property, ['cancellationBy', 'contactedAt'], true)) {
            $this->resetValidation(['cancellationBy', 'contactedAt', 'refund', 'reason']);
            $this->reset('suggestedRefund', 'refund', 'reason');
            if ($property === 'cancellationBy') {
                $this->message = match ($this->cancellationBy) {
                    'customer' => __('We’ve cancelled your visit as requested.'),
                    'business' => __('We’re sorry we need to cancel your visit.'),
                    default => '',
                };
                $this->contactedAt = now('Australia/Melbourne')->format('Y-m-d\TH:i');
            }
            if ($this->cancellationBy === 'customer') {
                $this->suggestedRefund = $this->refund = $this->booking->suggestedRefund('customer', $this->contactTime());
            }
        }
        if ($property === 'finalMethod') {
            $this->reset('paymentReceived');
        }
        if ($property === 'extraMinutes' && $this->action === 'extend') {
            $this->resetValidation('schedule');
            if ($this->extraMinutes && $this->extraMinutes > 0 && $this->extraMinutes <= 1440
                && isset(BookingWork::options($this->booking)['extend'])) {
                $conflict = app(BookingHolds::class)->checkExtension($this->booking, $this->extraMinutes);
                if ($conflict) {
                    $this->addError('schedule', $conflict);
                }
            }
        }
        if (in_array($property, ['visit', 'minutes', 'address'], true)) {
            $this->resetValidation('schedule');
        }
        if (in_array($property, ['visit', 'approvalMethod'], true)) {
            $this->reset('approvalConfirmed');
        }
        if ($property === 'minutes' && $this->minutes >= 60 && $this->minutes <= 600) {
            $this->labour = BookingRequest::labourFor($this->minutes);
        }
        if (in_array($property, ['travel', 'address'], true)) {
            $this->confirmPrice = false;
        }
    }

    public function checkTravel(BookingTravelDistance $distance): void
    {
        abort_unless($this->action === 'edit' && $this->booking->canEditAddress(), 403);
        $this->validate(['address' => ['required', 'string', 'max:500']]);
        $metres = $distance($this->address);
        $this->checkedAddress = $this->address;
        $this->travel = $this->calculatedTravel = BookingRequest::travelFeeFor($metres);
        $this->confirmPrice = false;
    }

    public function track(string $action, BookingHolds $holds): void
    {
        abort_unless(in_array($action, BookingWork::IMMEDIATE, true), 403);
        $this->reset('action');
        $this->recordWork($action, $holds);
    }

    private function recordWork(string $action, BookingHolds $holds): void
    {
        if ($action === 'extend') {
            $this->validate([
                'extraMinutes' => ['required', 'integer', 'min:1', 'max:1440'],
                'customerApproved' => ['accepted'],
            ], ['customerApproved.accepted' => __('Confirm the customer has approved the extra time.')]);
        } elseif ($action === 'noShow') {
            $this->validate(['reason' => ['required', 'string', 'max:1000']]);
        }

        $save = function () use ($action): void {
            BookingManagement::update($this->booking->id, $this->version, function (BookingRequest $current) use ($action): void {
                BookingWork::record($current, $action, auth()->user()->name, $this->extraMinutes, $this->reason);
                $this->booking = $current;
            });
        };
        if (in_array($action, ['start', 'resume'], true)) {
            if (! isset(BookingWork::options($this->booking)[$action]) || $this->version !== $this->booking->managementVersion()) {
                throw ValidationException::withMessages(['management' => __('Refresh to check the latest booking status.')]);
            }
            $acknowledged = $this->action === $action ? ($this->workWarning['deadline'] ?? null) : null;
            $this->reset('action', 'workWarning');
            $this->resetValidation();
            $warning = $holds->startWork($this->booking, $acknowledged, $save);
            if ($warning) {
                $this->action = $action;
                $this->workWarning = $warning;

                return;
            }
        } elseif ($action === 'extend') {
            $conflict = $holds->checkExtension($this->booking, $this->extraMinutes, $save);
            if ($conflict) {
                throw ValidationException::withMessages(['schedule' => $conflict]);
            }
        } else {
            $save();
        }

        if ($action === 'noShow') {
            $start = $this->booking->starts_at->timezone('Australia/Melbourne');
            BookingDecision::send($this->booking, __('Your visit on :date at :time', [
                'date' => $start->format('l j F Y'), 'time' => $start->format('g:i a'),
            ]), $this->booking->customerUpdate());
        }

        $this->version = $this->booking->managementVersion();
        $this->workWarning = $holds->workWarning($this->booking);
        $this->reset('action', 'reason', 'extraMinutes', 'customerApproved');
        $this->resetValidation();

        $this->dispatch('work-updated')->self();
    }

    public function confirmLabour(): void
    {
        $this->validate(['finalLabour' => ['required', 'regex:/^\d{1,5}(?:\.\d{1,2})?$/D']], [
            'finalLabour.regex' => __('Enter a dollar amount with up to two decimal places.'),
        ]);

        BookingManagement::update($this->booking->id, $this->version, function (BookingRequest $current): void {
            BookingBill::confirmLabour($current, $this->finalLabour, auth()->user()->name);
            $this->booking = $current;
        });

        $this->version = $this->booking->managementVersion();
        $this->reset('finalMethod', 'paymentReceived');
        $this->resetValidation();
    }

    public function editPaymentEmail(): void
    {
        if ($this->version !== $this->booking->managementVersion() || ! BookingBill::canSetEmail($this->booking, editing: true)) {
            throw ValidationException::withMessages(['management' => __('Refresh to check the booking and customer email.')]);
        }

        $this->editingPaymentEmail = true;
        $this->paymentEmail = $this->booking->details['email'];
        $this->resetValidation('paymentEmail');
    }

    public function cancelPaymentEmail(): void
    {
        $this->reset('paymentEmail', 'editingPaymentEmail');
        $this->resetValidation('paymentEmail');
    }

    public function savePaymentEmail(): void
    {
        $this->paymentEmail = trim($this->paymentEmail);
        $this->validate(['paymentEmail' => ['required', 'email', 'max:255']], [
            'paymentEmail.required' => __('Enter the customer’s email address.'),
            'paymentEmail.email' => __('Enter a valid email address.'),
        ]);

        BookingManagement::update($this->booking->id, $this->version, function (BookingRequest $current): void {
            if (! BookingBill::canSetEmail($current, $this->editingPaymentEmail)) {
                throw ValidationException::withMessages(['paymentEmail' => __('Refresh to check the booking and customer email.')]);
            }
            if ($this->paymentEmail === ($current->details['email'] ?? null)) {
                return;
            }

            $current->details = [...$current->details, 'email' => $this->paymentEmail];
            $current->job = [...$current->job, 'linkRevision' => (string) Str::uuid()];
            $current->recordActivity($this->editingPaymentEmail
                ? __('Customer email corrected at final payment')
                : __('Customer email added at final payment'), auth()->user()->name);
            $this->booking = $current;
        });

        $this->version = $this->booking->managementVersion();
        $this->cancelPaymentEmail();
    }

    private function checkPaymentEmail(): void
    {
        if ($this->editingPaymentEmail) {
            throw ValidationException::withMessages(['paymentEmail' => __('Save or cancel the email change before continuing.')]);
        }
        if (filled($this->paymentEmail) && BookingBill::canSetEmail($this->booking)) {
            throw ValidationException::withMessages(['paymentEmail' => __('Save the email address or clear it before completing the booking.')]);
        }
    }

    public function recordPayment(): void
    {
        $this->checkPaymentEmail();

        $this->validate(['paymentReceived' => ['accepted']], [
            'paymentReceived.accepted' => __('Confirm the balance has been paid before completing the booking.'),
        ]);

        BookingManagement::update($this->booking->id, $this->version, function (BookingRequest $current): void {
            BookingBill::record($current, $this->finalMethod, auth()->user()->name);
        });

        session()->flash('booking.managed', filled($this->booking->details['email'] ?? null)
            ? __('Paid in full. The receipt is queued for email.')
            : __('Paid in full. Print a receipt for the customer.'));
        $this->redirectRoute('administration.bookings.show', $this->booking);
    }

    public function emailPaymentLink(BookingDeposit $payments): void
    {
        $this->checkPaymentEmail();

        BookingManagement::update($this->booking->id, $this->version, function (BookingRequest $current) use ($payments): void {
            if (! $payments->stripeConfigured() || ! BookingBalance::amount($current) || blank($current->details['email'] ?? null) || $current->final_checkout_id) {
                throw ValidationException::withMessages(['management' => __('Check the booking and customer email before sending a payment link.')]);
            }
            BookingDecision::requestBalance($current);
            $current->recordActivity(__('Balance payment link requested'), auth()->user()->name);
        });

        session()->flash('booking.managed', __('The payment link is queued for email.'));
        $this->redirectRoute('administration.bookings.show', $this->booking);
    }

    public function refreshFinalPayment(): void
    {
        if (BookingBill::pending($this->booking) && $this->version !== $this->booking->managementVersion()) {
            $this->reset('finalMethod', 'paymentReceived', 'paymentEmail', 'editingPaymentEmail');
            $this->resetValidation();
            $this->version = $this->booking->managementVersion();
        }
    }

    public function closeCheckout(BookingBalance $balances): void
    {
        if (! $this->booking->final_checkout_id || ! BookingBalance::amount($this->booking) || $this->version !== $this->booking->managementVersion()) {
            throw ValidationException::withMessages(['management' => __('Refresh to check the latest payment status.')]);
        }
        $balances->close($this->booking);
        session()->flash('booking.managed', $this->booking->final_paid_at ? __('Stripe has confirmed payment. The bill is paid in full.') : __('Online checkout closed. You can now accept payment in person.'));
        $this->redirectRoute('administration.bookings.show', $this->booking);
    }

    public function refreshDepositStatus(): void
    {
        if ($this->booking->managementVersion() !== $this->version) {
            $this->redirectRoute('administration.bookings.show', $this->booking);
        }
    }

    public function checkRefundStatus(BookingRefund $refunds): void
    {
        $this->reviewRefund($refunds);
    }

    public function retryRefund(BookingRefund $refunds): void
    {
        if ($this->checkedRefundCount === null) {
            throw ValidationException::withMessages(['management' => __('Check the refund status before retrying.')]);
        }

        $this->reviewRefund($refunds, $this->checkedRefundCount);
    }

    private function reviewRefund(BookingRefund $refunds, ?int $retryAfter = null): void
    {
        $this->resetValidation('management');
        $this->checkedRefundCount = null;
        $this->checkedRefundCount = $refunds->check($this->booking, $this->version, auth()->user()->name, $retryAfter);
        if ($this->checkedRefundCount === null) {
            $this->booking->refresh();
            $this->version = $this->booking->managementVersion();
            if ($this->booking->refund_status === 'failed') {
                $this->addError('management', __('Stripe didn’t complete the refund. Review the payment in Stripe.'));
            }
        }
    }

    public function resendDepositLink(BookingDeposit $payments): void
    {
        $payments->resendLink($this->booking, $this->version, auth()->user()->name);

        session()->flash('booking.managed', __('The deposit link is queued for email. The payment deadline stays the same.'));
        $this->redirectRoute('administration.bookings.show', $this->booking);
    }

    public function resendReceipt(): void
    {
        BookingManagement::update($this->booking->id, $this->version, function (BookingRequest $current): void {
            if (! BookingReceipt::sendFor($current)) {
                throw ValidationException::withMessages(['receipt' => __('A receipt can only be emailed for a paid visit with a customer email address.')]);
            }

            $current->recordActivity(__('Receipt requested again'), auth()->user()->name);
        });

        session()->flash('booking.managed', __('Another copy of the receipt is queued for email.'));
        $this->redirectRoute('administration.bookings.show', $this->booking);
    }

    public function save(BookingHolds $holds, BookingDeposit $deposits): void
    {
        $booking = $this->booking;
        if (! isset(BookingManagement::options($booking)[$this->action]) || $this->version !== $booking->managementVersion()) {
            throw ValidationException::withMessages(['management' => __('The booking changed. Refresh to review the latest details.')]);
        }

        $action = $this->action;
        $this->checkEmailForAction($action);
        if (isset(BookingWork::options($booking)[$action])) {
            $this->recordWork($action, $holds);

            return;
        }
        $admin = auth()->user()->name;
        if ($action === 'correctNoShow') {
            $this->correctNoShow($holds, $admin);
        } elseif ($action === 'requestMove') {
            $methods = $this->rescheduleMethods();
            $this->validate([
                'approvalMethod' => ['required', Rule::in(array_keys($methods))],
                'approvalNotes' => ['string', 'max:1000'],
                'approvalConfirmed' => ['accepted'],
            ], ['approvalConfirmed.accepted' => __('Confirm the customer agreed to release the appointment.')]);
            BookingManagement::update($booking->id, $this->version, function (BookingRequest $current) use ($admin, $methods): void {
                $current->requestChange('reschedule', $admin, trim(__($methods[$this->approvalMethod])."\n".$this->approvalNotes));
                BookingDecision::send($current, __('We’ve received your reschedule request'), $current->customerUpdate());
            });
        } elseif (in_array($action, ['approve', 'move', 'confirmMove'], true)) {
            $this->scheduleVisit($holds, $admin);
        } elseif ($action === 'edit') {
            $this->editDetails($holds, $admin);
        } elseif ($action === 'switchDeposit') {
            $this->validate(['newDepositMethod' => ['required', 'in:cash,payid']]);
            $deposits->switchToManual($booking, $this->version, $this->newDepositMethod, $admin);
        } elseif (in_array($action, ['confirmCash', 'confirmPayId'], true)) {
            $this->validate(['depositVerified' => ['accepted']], [
                'depositVerified.accepted' => $action === 'confirmCash'
                    ? __('Confirm you received the $20 cash deposit.')
                    : __('Check your bank account and confirm receipt of the $20 deposit.'),
            ]);
            BookingManagement::update($booking->id, $this->version, function (BookingRequest $current) use ($admin): void {
                BookingDeposit::confirmManual($current, $admin);
            });
        } else {
            $this->decide($admin);
        }

        session()->flash('booking.managed', match ($action) {
            'correctNoShow' => __('No show corrected.'),
            'switchDeposit' => __('Online checkout closed. Confirm the deposit once you’ve received it. The payment deadline stays the same.'),
            'confirmCash' => __('Cash deposit received. Booking confirmed.'),
            'confirmPayId' => __('PayID deposit received. Booking confirmed.'),
            default => __('Booking updated.'),
        });
        $this->redirectRoute('administration.bookings.show', $booking);
    }

    private function correctNoShow(BookingHolds $holds, string $admin): void
    {
        $this->validate([
            'correction' => ['required', 'in:restore,move,cancel'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        if ($this->correction === 'move') {
            $this->scheduleVisit($holds, $admin);

            return;
        }

        $booking = $this->booking;
        if ($this->correction === 'cancel') {
            BookingManagement::update($booking->id, $this->version, function (BookingRequest $current) use ($admin): void {
                BookingManagement::correctNoShow($current, $admin, $this->reason, 'cancel');
            });

            return;
        }

        $minutes = BookingManagement::restorationMinutes($booking);
        if ($minutes === null) {
            throw ValidationException::withMessages(['correction' => __('The original appointment has ended. Choose a new time or cancel and refund the deposit.')]);
        }
        $this->scheduled($holds, $booking->starts_at, $minutes, $booking->job['address'], function (BookingRequest $current) use ($admin, $minutes): void {
            if (BookingManagement::restorationMinutes($current) !== $minutes) {
                throw ValidationException::withMessages(['schedule' => __('The time changed during the availability check. Please try again.')]);
            }
            BookingManagement::correctNoShow($current, $admin, $this->reason, 'restore');
        });
    }

    private function scheduleVisit(BookingHolds $holds, string $admin): void
    {
        $booking = $this->booking;
        $approve = $this->action === 'approve';
        $this->validate(['visit' => ['required', 'date_format:Y-m-d\TH:i']]);
        $start = CarbonImmutable::parse($this->visit, 'Australia/Melbourne');
        if (! $start->isFuture() || (! $approve && $start->equalTo($booking->starts_at ?? $booking->released_start_at))) {
            throw ValidationException::withMessages(['visit' => __('Choose a new appointment in the future.')]);
        }
        if (in_array($this->action, ['confirmMove', 'correctNoShow'], true)) {
            $this->confirmMove($holds, $start, $admin);

            return;
        }

        $this->validate([
            'deadline' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'message' => [$approve ? 'nullable' : 'required', 'string', 'max:2000'],
        ]);
        if ($approve) {
            $this->validate([
                'minutes' => ['required', 'integer', 'between:60,600', 'multiple_of:30'],
                'labour' => ['required', 'integer', 'between:0,65535'],
                'travel' => ['required', 'integer', 'between:0,65535'],
            ]);
            if ($this->labour + $this->travel < BookingRequest::DEPOSIT) {
                throw ValidationException::withMessages(['labour' => __('The total must cover the $20 deposit.')]);
            }
        }
        if ($booking->customerRescheduling()) {
            $deadline = $holds->replacementDeadline($booking, $start);
        } else {
            $deadline = $this->deadline ? CarbonImmutable::parse($this->deadline, 'Australia/Melbourne') : BookingManagement::deadline($start);
            if (! $deadline->isFuture() || $deadline->gte($start) || $deadline->gt(now()->addHours(24))) {
                throw ValidationException::withMessages(['deadline' => __('For urgent visits, set a future deadline before the appointment and within 24 hours.')]);
            }
        }
        $minutes = $approve ? $this->minutes : $booking->minutes;
        $labour = $approve ? $this->labour : $booking->labour;
        $travel = $approve ? $this->travel : $booking->travel_fee;
        if ($minutes === null || $minutes < 1 || $labour === null || $labour < 0 || $travel === null || $travel < 0) {
            throw ValidationException::withMessages(['management' => __('Check the appointment duration and pricing before sending an offer.')]);
        }
        $this->scheduled($holds, $start, $minutes, $booking->job['address'], function (BookingRequest $current) use ($start, $deadline, $minutes, $labour, $travel, $admin, $approve): void {
            BookingManagement::offer($current, $start, $deadline, $minutes, $labour, $travel, $this->message);
            $current->recordActivity($approve ? __('Appointment offered') : __('Replacement time offered'), $admin,
                trim($this->message."\n".$start->format('j M Y, g:i a')." · $minutes min · labour $$labour · travel $$travel"));
        }, $deadline);
    }

    /** @return array<string, string> */
    private function rescheduleMethods(): array
    {
        return Arr::only(QuoteLifecycle::APPROVAL_METHODS, ['phone', 'person']);
    }

    private function confirmMove(BookingHolds $holds, CarbonImmutable $start, string $admin): void
    {
        $methods = $this->rescheduleMethods();
        $this->validate([
            'approvalMethod' => ['required', Rule::in(array_keys($methods))],
            'approvalNotes' => ['string', 'max:1000'],
            'approvalConfirmed' => ['accepted'],
        ], [
            'approvalMethod.required' => __('Choose how the customer approved the new time.'),
            'approvalConfirmed.accepted' => __('Confirm the customer agreed to the new time.'),
        ]);

        $booking = $this->booking;
        $this->scheduled($holds, $start, $booking->minutes, $booking->job['address'], function (BookingRequest $current) use ($start, $admin, $methods): void {
            $previous = ($current->starts_at ?? $current->released_start_at)->timezone('Australia/Melbourne')->format('j M Y, g:i a');
            if ($this->action === 'correctNoShow') {
                BookingManagement::correctNoShow($current, $admin, $this->reason, 'move', $start);
            } else {
                BookingManagement::confirmReplacement($current, $start);
            }
            $current->recordActivity(__('Customer approved new time'), $admin,
                trim(__($methods[$this->approvalMethod]).' · '.$previous.' to '.$start->format('j M Y, g:i a')."\n".$this->approvalNotes));
        });
    }

    private function scheduled(BookingHolds $holds, CarbonImmutable $start, int $minutes, string $address, Closure $change, ?CarbonImmutable $replyBy = null): void
    {
        $holds->schedule($this->booking, $start, $minutes, $address,
            fn () => BookingManagement::update($this->booking->id, $this->version, $change), $replyBy);
    }

    private function contactTime(): CarbonImmutable
    {
        $this->validate(['contactedAt' => ['required', 'date_format:Y-m-d\TH:i']], [
            'contactedAt.required' => __('Enter when the customer asked to cancel.'),
            'contactedAt.date_format' => __('Enter a valid date and time.'),
        ]);
        $contact = CarbonImmutable::parse($this->contactedAt, 'Australia/Melbourne');
        if ($contact->format('Y-m-d\TH:i') !== $this->contactedAt || $contact->isFuture()
            || $contact->lt($this->booking->created_at->startOfMinute()) || $contact->gte($this->booking->starts_at)) {
            throw ValidationException::withMessages(['contactedAt' => __('Choose a time since the booking was made, before the visit and no later than now.')]);
        }

        return $contact->utc();
    }

    private function cancelVisit(BookingRequest $booking): string
    {
        if ($booking->stage === BookingStage::RescheduleRequested) {
            BookingManagement::cancel($booking, $this->message);

            return $this->message."\n".__('Full deposit refund requested.');
        }
        if ($booking->stage !== BookingStage::CancellationRequested) {
            $this->validate(['cancellationBy' => ['required', 'in:customer,business']], [
                'cancellationBy.required' => __('Choose who requested the cancellation.'),
            ]);
            if ($this->cancellationBy === 'customer') {
                $booking->change_requested_at = $this->contactTime();
                $booking->stage = BookingStage::CancellationRequested;
            }
        }

        $customer = $booking->stage === BookingStage::CancellationRequested;
        $reason = '';
        if ($customer) {
            $this->validate(['refund' => ['required', 'integer', 'between:0,20']]);
            if ($this->refund !== $booking->suggestedRefund('customer')) {
                $this->validate(['reason' => ['required', 'string', 'max:1000']]);
                $reason = $this->reason;
            }
        }

        BookingManagement::cancel($booking, $this->message, $customer ? $this->refund : null, $reason);
        $notice = $customer
            ? __('Customer requested cancellation on :date Melbourne time.', [
                'date' => $booking->change_requested_at->timezone('Australia/Melbourne')->format('j M Y, g:i a'),
            ])
            : __('We Build It cancelled the visit.');

        return $notice."\n".trim($this->message."\n".$reason)."\n".__('Deposit refund $:amount', ['amount' => $booking->refund_amount]);
    }

    private function decide(string $admin): void
    {
        $action = $this->action;
        if (! in_array($action, ['refund', 'reopen'], true)) {
            $this->validate(['message' => ['required', 'string', 'max:2000']]);
        }
        if ($action === 'decline') {
            $this->validate(['reason' => ['required', Rule::in(array_keys(self::REASONS))]]);
        }

        BookingManagement::update($this->booking->id, $this->version, function (BookingRequest $current) use ($admin, $action): void {
            $event = BookingManagement::options($current)[$action];
            $note = $this->message;
            switch ($action) {
                case 'ask':
                    $current->stage = BookingStage::AwaitingCustomerResponse;
                    $current->approved_at = null;
                    $current->response_type = 'information';
                    $current->customer_message = $this->message;
                    $current->remind_at = now()->addDays(3);
                    $current->response_due_at = now()->addDays(7);
                    BookingDecision::send($current, __('We need a few more details'), $this->message);
                    break;
                case 'decline':
                    $current->stage = BookingStage::Declined;
                    $current->customer_message = $this->message;
                    $note = self::REASONS[$this->reason].' · '.$this->message;
                    BookingDecision::send($current, __('An update on your booking request'), $this->message);
                    break;
                case 'keep':
                    BookingManagement::confirmTime($current, $this->message);
                    break;
                case 'cancel':
                    $note = $this->cancelVisit($current);
                    break;
                case 'reopen':
                    $current->clearResponse();
                    $current->stage = BookingStage::AwaitingReview;
                    break;
                case 'refund':
                    BookingRefund::complete($current);
                    break;
            }
            $current->recordActivity($event, $admin, $note);
        });
    }

    private function editDetails(BookingHolds $holds, string $admin): void
    {
        $this->contact->email = trim($this->contact->email);
        $details = $this->contact->validate();
        $this->validate([
            'contact.email' => [Rule::requiredIf(! $this->booking->isAssisted())],
            'address' => ['required', 'string', 'max:500'], 'description' => ['required', 'string', 'max:5000'],
            'accessNotes' => ['string', 'max:5000'], 'services' => ['required', 'array', 'in:flatpack,setup'],
            'links' => ['string', 'max:10000'],
        ], ['contact.email.required' => __('Enter the customer’s email address.')]);
        $links = array_values(array_filter(array_map('trim', explode("\n", $this->links)), 'filled'));
        foreach ($links as $link) {
            if (! validator(['link' => $link], ['link' => 'url:http,https'])->passes()) {
                throw ValidationException::withMessages(['links' => __('Enter one complete product link per line.')]);
            }
        }
        $booking = $this->booking;
        $moved = $booking->job['address'] !== $this->address;
        if ($moved) {
            if (! $booking->canEditAddress()) {
                throw ValidationException::withMessages(['management' => __('The address is locked. A different address requires a new booking.')]);
            }
            if ($this->checkedAddress !== $this->address) {
                throw ValidationException::withMessages(['address' => __('Check travel for the new address before saving.')]);
            }
            $this->validate(['travel' => ['required', 'integer', 'between:0,65535']]);
            if ($this->travel !== $booking->travel_fee && ! $this->confirmPrice) {
                throw ValidationException::withMessages(['confirmPrice' => __('Confirm the new travel charge before saving.')]);
            }
        }
        $change = function (BookingRequest $current) use ($admin, $details, $links, $moved): void {
            $job = $current->job;
            if ($details['email'] !== ($current->details['email'] ?? '')) {
                $job['linkRevision'] = (string) Str::uuid();
            }
            if ($moved) {
                if ($this->travel === null || $this->travel < 0) {
                    throw ValidationException::withMessages(['travel' => __('Enter a travel charge.')]);
                }
                $job['simulated_travel'] = false;
                $current->travel_fee = $this->travel;
            }
            $changedFields = array_keys(array_diff_assoc($details, $current->details));
            $current->recordActivity(__('Booking details corrected'), $admin, implode(', ', [
                ...array_map(fn (string $field): string => Str::snake($field, ' '), $changedFields),
                ...array_keys(array_filter(['address' => $moved, 'description' => $this->description !== $job['description'],
                    'access notes' => $this->accessNotes !== ($job['accessNotes'] ?? ''), 'services' => $this->services !== $job['services'],
                    'product links' => $links !== ($job['productLinks'] ?? [])])),
            ]));
            $current->details = $details;
            $current->job = [...$job, 'address' => $this->address, 'description' => $this->description,
                'accessNotes' => $this->accessNotes, 'services' => $this->services, 'productLinks' => $links];
        };
        if ($moved && $booking->starts_at?->isFuture() && $booking->minutes) {
            $this->scheduled($holds, $booking->starts_at, $booking->minutes, $this->address, $change);
        } else {
            BookingManagement::update($booking->id, $this->version, $change);
        }
    }

    public function boot(): void
    {
        $user = auth()->user();
        abort_unless($user?->hasVerifiedEmail() && $user->can('access administration'), 403);
    }

    public function render(BookingDeposit $payments): View
    {
        $booking = $this->booking;
        $job = $booking->job;

        return view('livewire.administration-booking-details', [
            'bill' => BookingBill::for($booking),
            'stripeConfigured' => $payments->stripeConfigured(),
            'options' => BookingManagement::options($booking),
            'canRestore' => $booking->stage === BookingStage::NoShow && BookingManagement::restorationMinutes($booking) !== null,
            'rescheduleMethods' => $this->rescheduleMethods(),
            'elapsed' => BookingWork::elapsed($booking, CarbonImmutable::now()),
            'limit' => BookingWork::limit($booking),
            'reasons' => self::REASONS,
            'changeEnquiry' => $booking->change_requested_at ? Enquiry::where('pending_change_id', $booking->id)->first() : null,
            'job' => $job,
            'details' => $booking->details,
            'start' => $booking->starts_at?->setTimezone('Australia/Melbourne'),
            'total' => $booking->labour !== null && $booking->travel_fee !== null
                ? $booking->labour + $booking->travel_fee : null,
        ]);
    }
}
