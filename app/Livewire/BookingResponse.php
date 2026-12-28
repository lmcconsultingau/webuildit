<?php

namespace App\Livewire;

use App\Actions\BookingAccess;
use App\Actions\BookingHolds;
use App\Actions\BookingManagement;
use App\Concerns\HandlesAttachments;
use App\Models\BookingRequest;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class BookingResponse extends Component
{
    use HandlesAttachments, WithFileUploads;

    #[Locked]
    public BookingRequest $booking;

    #[Locked]
    public string $version;

    public string $message = '';

    private bool $submitted = false;

    public function mount(BookingRequest $booking): void
    {
        abort_unless(BookingAccess::allowed($booking), 403);
        $this->booking = $booking;
        $this->version = $booking->managementVersion();
    }

    public function hydrate(): void
    {
        abort_unless(BookingAccess::allowed($this->booking), 403);
    }

    protected function canEditJob(): bool
    {
        return $this->booking->response_type === 'information' && $this->booking->response_due_at?->isFuture();
    }

    /** @return array<string, list<string>> */
    protected function rules(): array
    {
        return ['message' => ['required', 'string', 'max:5000']] + $this->attachmentRules();
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return ['message.required' => __('Enter your reply.')] + $this->attachmentMessages();
    }

    public function reply(): void
    {
        abort_unless($this->canEditJob(), 403);
        $this->validate();
        BookingAccess::throttle('reply', $this->booking->details['email']);
        try {
            $this->withJobPhotos('bookings/'.$this->booking->reference, function (array $paths): void {
                BookingManagement::respond($this->booking->id, $this->version, 'reply', trim($this->message),
                    array_values(array_filter($this->productLinks, 'filled')), $paths);
                $this->submitted = true;
            });
        } catch (ValidationException|HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            report($error);
            $this->addError('submission', __('We couldn’t save your reply. Please try again.'));

            return;
        }
        $this->finish(__('Thanks. We’ve received your reply.'));
    }

    public function respond(string $decision, BookingHolds $holds): void
    {
        abort_unless(in_array($decision, ['accept', 'decline', 'another', 'cancel'], true), 403);
        if ($decision === 'accept') {
            if (! BookingManagement::acceptReplacement($this->booking, $this->version, $holds)) {
                $this->finish(null);

                return;
            }
        } else {
            BookingManagement::respond($this->booking->id, $this->version, $decision);
        }
        $this->finish(__('Thanks. We’ve updated your booking.'));
    }

    private function finish(?string $message): void
    {
        if ($message !== null) {
            session()->flash('booking.reply', $message);
        }
        if ($this->booking->user_id) {
            $this->redirectRoute('booking', ['reference' => $this->booking->reference]);
        } else {
            $this->redirectRoute('bookings.show', $this->booking->reference);
        }
    }

    public function render(): View
    {
        return view('livewire.booking-response');
    }
}
