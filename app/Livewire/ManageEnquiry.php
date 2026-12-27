<?php

namespace App\Livewire;

use App\Actions\EnquiryAccess;
use App\Actions\EnquiryLifecycle;
use App\Concerns\HandlesAttachments;
use App\Models\Enquiry;
use App\Models\EnquiryStage;
use App\Notifications\EnquiryReceived;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

#[Title('Your enquiry | We Build It')]
class ManageEnquiry extends Component
{
    use HandlesAttachments, WithFileUploads;

    #[Locked]
    public string $reference;

    #[Locked]
    public int $version = 0;

    #[Locked]
    public bool $sent = false;

    public string $message = '';

    private bool $submitted = false;

    public function mount(string $reference): void
    {
        $this->reference = $reference;
        $enquiry = $this->accessibleEnquiry();
        if ($enquiry) {
            $this->version = count($enquiry->conversation ?? []);
            if ($enquiry->unread) {
                Enquiry::withoutTimestamps(fn () => Enquiry::whereKey($enquiry->id)
                    ->where('updated_at', $enquiry->updated_at)->update(['unread' => false]));
            }
        }
    }

    private function accessibleEnquiry(): ?Enquiry
    {
        $enquiry = Enquiry::where('reference', $this->reference)->first();

        return $enquiry && EnquiryAccess::allowed($enquiry) ? $enquiry : null;
    }

    public function resend(): void
    {
        EnquiryAccess::throttle('link', $this->reference);
        $enquiry = Enquiry::where('reference', $this->reference)->first();
        if ($enquiry && EnquiryAccess::available($enquiry)) {
            EnquiryAccess::throttle('recipient', $enquiry->details['email']);
            EnquiryReceived::link($enquiry);
        }
        $this->sent = true;
    }

    public function verifyEmail(): void
    {
        EnquiryAccess::verify($this->reference);
        $this->redirectRoute('enquiries.show', $this->reference);
    }

    protected function canEditJob(): bool
    {
        return $this->accessibleEnquiry()?->canReply() ?? false;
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
        $this->respond(false);
    }

    public function resolve(): void
    {
        $this->respond(true);
    }

    private function respond(bool $resolve): void
    {
        try {
            if ($resolve) {
                EnquiryLifecycle::customer($this->reference, $this->version, null);
            } else {
                $this->withJobPhotos('enquiries/'.$this->reference, function (array $paths): void {
                    EnquiryLifecycle::customer($this->reference, $this->version, $this->message, array_values($this->productLinks), $paths);
                    $this->submitted = true;
                });
            }
        } catch (ValidationException|HttpExceptionInterface $error) {
            throw $error;
        } catch (Throwable $error) {
            report($error);
            $this->addError('submission', __('We couldn’t update your enquiry. Please try again.'));

            return;
        }
        session()->flash('enquiry.updated', $resolve ? __('Enquiry resolved.') : __('Thanks. We’ve received your reply.'));
        $this->redirectRoute('enquiries.show', $this->reference);
    }

    public function render(): View
    {
        $enquiry = $this->accessibleEnquiry();

        return view('livewire.manage-enquiry', [
            'enquiry' => $enquiry,
            'relatedUrl' => $enquiry && $enquiry->stage !== EnquiryStage::Verification ? $enquiry->relatedUrl() : null,
        ]);
    }
}
