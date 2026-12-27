<?php

namespace App\Actions;

use App\Livewire\Forms\ContactDetails;
use App\Models\AssistedDraft;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class IssueAssistedQuote
{
    public const METHODS = [
        'email' => 'Email a private link',
        'print' => 'Prepare a printed copy',
        'verbal' => 'Given verbally',
    ];

    public function __construct(private CustomerSearch $customers, private QuoteLifecycle $lifecycle) {}

    public function __invoke(string $draftId, int $revision, ?int $accountId, string $delivery): QuoteRequest
    {
        $administrator = auth()->user();
        abort_unless($administrator?->hasVerifiedEmail() && $administrator->can('access administration'), 403);
        abort_unless(isset(self::METHODS[$delivery]), 422);

        $reference = (string) Str::uuid();

        return DB::transaction(function () use ($administrator, $draftId, $revision, $accountId, $delivery, $reference): QuoteRequest {
            $draft = AssistedDraft::activeFor($administrator->id, false)->lockForUpdate()->find($draftId);
            if (! $draft || $draft->revision !== $revision || $draft->payload['step'] !== 'review') {
                throw ValidationException::withMessages(['submission' => __('This draft has changed, expired or already been used. Check My drafts before continuing.')]);
            }

            $payload = $draft->payload;
            abort_unless(isset($payload['quote']), 422);
            $job = $payload['quote'];
            $estimate = $job['estimate'];
            abort_unless($estimate && filled($job['pricedAddress']), 422);
            $details = $payload['details'];
            if ($delivery === 'email' && blank($details['email'])) {
                throw ValidationException::withMessages(['delivery' => __('Add a customer email address first.')]);
            }

            $account = $this->customers->verifiedAccount($details);
            if ($account?->id !== $accountId) {
                throw ValidationException::withMessages(['submission' => __('The customer’s account has changed. Review their details before continuing.')]);
            }
            $details['mobile'] = ContactDetails::normaliseMobile($details['mobile']);

            $quote = new QuoteRequest([
                'reference' => $reference,
                'user_id' => $account?->id,
                'details' => $details,
                'job' => [
                    'services' => $job['services'],
                    'description' => $job['description'],
                    'productLinks' => array_values(array_filter($job['productLinks'], 'filled')),
                    'photos' => $this->transferPhotos($draft, $reference),
                    'photoUploadedAt' => $draft->quotePhotoUploadTimes($payload['photos'] ?? []),
                    'address' => $job['pricedAddress'],
                    'metres' => $job['metres'],
                ],
            ]);
            $quote->stage = QuoteStage::Review;
            $quote->email_lookup = filled($details['email']) ? User::emailLookup($details['email']) : null;
            $quote->verified_at = $account ? now() : null;
            $quote->saveOrFail();
            $this->lifecycle->provide($quote, $estimate['minutes'], $estimate['travel'], $job['message'],
                $estimate['labour'], email: $delivery === 'email');
            $quote->recordAssistance($administrator, 'created', $delivery);
            $quote->saveOrFail();
            $draft->deleteOrFail();

            return $quote;
        });
    }

    /**
     * @return list<string>
     */
    private function transferPhotos(AssistedDraft $draft, string $reference): array
    {
        if (empty($draft->payload['photos'])) {
            return [];
        }

        $disk = Storage::disk();
        $directory = 'quotes/'.$reference;
        DB::afterRollBack(fn () => rescue(fn () => $disk->deleteDirectory($directory)));

        $copies = $draft->copyPhotosTo($directory);
        DB::afterCommit(fn () => rescue(fn () => $disk->deleteDirectory('drafts/'.$draft->id)));

        return $copies;
    }
}
