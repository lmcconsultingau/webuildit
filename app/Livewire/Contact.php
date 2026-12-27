<?php

namespace App\Livewire;

use App\Actions\BookingAccess;
use App\Actions\EnquiryAccess;
use App\Actions\VerifyTurnstile;
use App\Concerns\HandlesAttachments;
use App\Concerns\HandlesRequestSubmission;
use App\Livewire\Forms\ContactDetails;
use App\Models\BookingRequest;
use App\Models\Enquiry;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use Livewire\WithFileUploads;

#[Title('Contact | We Build It')]
class Contact extends Component
{
    use HandlesAttachments, HandlesRequestSubmission, WithFileUploads;

    public ContactDetails $details;

    public string $relatedReference = '';

    public string $subject = '';

    public string $message = '';

    #[Locked]
    public ?string $bookingReference = null;

    #[Locked]
    public ?string $change = null;

    #[Locked]
    public ?int $visitTime = null;

    #[Locked]
    public string $reference;

    #[Locked]
    public ?Enquiry $submitted = null;

    public function mount(): void
    {
        $reference = request()->query('reference');
        if (is_string($reference) && Str::isUuid($reference) && session()->has('contact.result.'.$reference)) {
            $this->reference = $reference;
            $this->submitted = Enquiry::where('reference', $reference)->firstOrFail();

            return;
        }

        $this->reference = (string) Str::uuid();
        $booking = request()->query('booking');
        if (! request()->has('draft') && is_string($booking) && Str::isUuid($booking)) {
            $visit = BookingRequest::where('reference', $booking)->firstOrFail();
            abort_unless(BookingAccess::allowed($visit), 404);
            if ($visit->user_id === null) {
                $this->details->fill($visit->details);
            } else {
                $this->initialiseRequestForm('contact.resume', fresh: true);
            }
            $this->relatedReference = $visit->customerReference();
            $change = request()->query('change');
            if ($change !== null) {
                abort_unless(is_string($change) && $visit->canRequest($change), 404);
                $this->bookingReference = $visit->reference;
                $this->visitTime = $visit->starts_at->getTimestamp();
                $this->change = $change;
                $this->subject = $this->changeSubject();
            }

            return;
        }

        $this->initialiseRequestForm('contact.resume');
    }

    private function restoreDraft(string $draftId, bool $afterLogin): void
    {
        $saved = session()->cache()->get('contact.draft.'.$draftId);
        if (! $saved) {
            return;
        }

        $draft = decrypt($saved);
        if (isset($draft['enquiry']['change'])) {
            $booking = BookingRequest::where('reference', $draft['enquiry']['bookingReference'])->firstOrFail();
            abort_unless(BookingAccess::allowed($booking), 404);
        }
        $this->reference = $draftId;
        $this->fill($draft['enquiry']);
        if (isset($draft['photos'])) {
            $this->photos = array_values(array_filter(
                TemporaryUploadedFile::unserializeFromLivewireRequest($draft['photos']),
                fn (TemporaryUploadedFile $file): bool => $file->exists(),
            ));
        }
        $this->details->fill($afterLogin && ! $this->change
            ? ['mobile' => $draft['details']['mobile'] ?: $this->details->mobile]
            : $draft['details']);
    }

    public function dehydrate(): void
    {
        $key = 'contact.draft.'.$this->reference;
        if ($this->submitted || session()->has('contact.result.'.$this->reference)) {
            session()->cache()->forget($key);

            return;
        }

        if (Livewire::isLivewireRequest() || filled($this->relatedReference) || session()->cache()->has($key)) {
            session()->cache()->put($key, encrypt([
                'photos' => TemporaryUploadedFile::serializeMultipleForLivewireResponse($this->photos),
                'enquiry' => $this->only(['productLinks', 'relatedReference', 'subject', 'message', 'bookingReference', 'change', 'visitTime']),
                'details' => $this->details->all(),
            ]), now()->addMinutes(config('session.lifetime')));
        }
    }

    public function loginForEnquiry(): void
    {
        if (auth()->check() || $this->submitted) {
            return;
        }

        session()->put('contact.resume', $this->reference);
        redirect()->setIntendedUrl(route('contact'));
        $this->redirectRoute('login');
    }

    public function updating(): void
    {
        abort_if($this->submitted !== null, 403);
    }

    protected function canEditJob(): bool
    {
        return ! $this->submitted;
    }

    public function render(): View
    {
        return view('livewire.contact');
    }

    /** @return array<string, list<string>> */
    protected function rules(): array
    {
        return [
            'relatedReference' => ['nullable', 'string', 'max:100'],
            'subject' => ['required', 'string', 'max:150'],
            'message' => ['required', 'string', 'max:5000'],
        ] + $this->attachmentRules();
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return [
            'relatedReference.max' => __('Please keep the booking or quote reference to 100 characters or less.'),
            'subject.required' => __('Enter a subject for your enquiry.'),
            'message.required' => __('Enter your message.'),
        ] + $this->attachmentMessages();
    }

    private function changeSubject(): string
    {
        return $this->change === 'reschedule' ? __('Request a reschedule') : __('Request a cancellation');
    }

    private function submitChange(string $email): BookingRequest
    {
        $booking = BookingRequest::where('reference', $this->bookingReference)->lockForUpdate()->first();
        if (! $booking || ! BookingAccess::allowed($booking) || $booking->starts_at?->getTimestamp() !== $this->visitTime
            || $booking->customerReference() !== $this->relatedReference || $this->subject !== $this->changeSubject()) {
            throw ValidationException::withMessages(['submission' => __('Please reopen your booking and start your request again.')]);
        }

        $verifiedEmail = $booking->user_id === null ? $booking->details['email'] : auth()->user()->email;
        if (strcasecmp(trim($email), $verifiedEmail) !== 0) {
            throw ValidationException::withMessages(['details.email' => __('Use the verified email address for this booking.')]);
        }

        $booking->requestChange($this->change);

        return $booking;
    }

    public function submit(VerifyTurnstile $verify, ?string $token = null): void
    {
        if ($this->submitted) {
            return;
        }

        $validated = $this->validate();

        $this->submitOnce('contact', $this->reference, $token, function () use ($verify, $token, $validated): void {
            $this->submitted = Enquiry::where('reference', $this->reference)->first();
            if ($this->submitted) {
                return;
            }

            $verify($token, 'contact');

            EnquiryAccess::throttle('submit', $validated['email']);
            $this->withJobPhotos('enquiries/'.$this->reference, function (array $paths) use ($validated): void {
                $this->submitted = DB::transaction(function () use ($validated, $paths): Enquiry {
                    $enquiry = new Enquiry([
                        'reference' => $this->reference,
                        'details' => Arr::only($validated, ['firstName', 'lastName', 'email', 'mobile']),
                        'related_reference' => filled($this->relatedReference) ? trim($this->relatedReference) : null,
                        'subject' => trim($this->subject),
                        'message' => trim($this->message),
                    ]);
                    if ($this->change !== null) {
                        $enquiry->pendingChange()->associate($this->submitChange($validated['email']));
                    }
                    $enquiry->appendMessage('customer', $enquiry->message, array_values($this->productLinks), $paths);
                    EnquiryAccess::register($enquiry);

                    return $enquiry;
                });
            });
        });
    }
}
