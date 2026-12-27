<?php

namespace App\Actions;

use App\Models\BookingRequest;
use App\Models\BookingStage;
use App\Models\Enquiry;
use App\Models\EnquiryStage;
use App\Models\QuoteRequest;
use App\Models\QuoteStage;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * @phpstan-type Contact array{firstName:string,lastName:string,email:string,mobile:string}
 * @phpstan-type MatchResult array{details:Contact,verified:bool,bookings:list<int>,quotes:list<int>}
 */
class CustomerSearch
{
    public function requiresBookingReview(?int $accountId, string $email, string $mobile): bool
    {
        $email = Str::lower(trim($email));
        $mobile = $this->digits($mobile);
        $visits = BookingRequest::where('stage', BookingStage::NoShow)
            ->whereBetween('starts_at', [now(BookingSchedule::ZONE)->subMonthsNoOverflow(12)->utc(), now()])
            ->select(['id', 'user_id', 'details'])->lazyById(100);

        $missed = 0;
        foreach ($visits as $visit) {
            $sameAccount = $accountId !== null && $visit->user_id === $accountId;
            $contact = $visit->details;
            $sameContact = $email !== '' && $mobile !== ''
                && Str::lower(trim($contact['email'] ?? '')) === $email
                && $this->digits($contact['mobile'] ?? '') === $mobile;
            if (($sameAccount || $sameContact) && ++$missed >= 2) {
                return true;
            }
        }

        return false;
    }

    /** @return list<MatchResult> */
    public function search(string $term): array
    {
        $term = Str::squish($term);
        if ($term === '') {
            return [];
        }

        $phone = preg_match('/^[+\d ()-]+$/', $term) ? $this->digits($term) : '';
        $customers = [];
        $matched = [];
        $latest = [];
        $latestMobile = [];

        foreach ($this->records() as $record) {
            $details = $record['details'];
            $key = $this->identity($details) ?? $record['source'].$record['id'];
            $name = Str::squish($details['firstName'].' '.$details['lastName']);
            if (Str::contains($name, $term, true) || Str::contains($details['email'], $term, true)
                || ($phone !== '' && str_contains($this->digits($details['mobile']), $phone))) {
                $matched[$key] = true;
            } elseif ($phone === '') {
                continue;
            }

            $customers[$key] ??= ['details' => $details, 'verified' => false, 'bookings' => [], 'quotes' => []];
            if ($record['source'] === 'bookings' || $record['source'] === 'quotes') {
                $customers[$key][$record['source']][] = $record['id'];
            }
            if ($record['verified']) {
                $customers[$key]['verified'] = true;
            }

            // A recent enquiry may have no mobile. Keep the last number the customer supplied.
            if ($record['time'] >= ($latest[$key] ?? 0)) {
                $latest[$key] = $record['time'];
                $details['mobile'] = $customers[$key]['details']['mobile'];
                $customers[$key]['details'] = $details;
            }
            if ($record['details']['mobile'] !== '' && $record['time'] >= ($latestMobile[$key] ?? 0)) {
                $latestMobile[$key] = $record['time'];
                $customers[$key]['details']['mobile'] = $record['details']['mobile'];
            }
        }

        $results = array_intersect_key($customers, $matched);
        uksort($results, static fn ($a, $b): int => $latest[$b] <=> $latest[$a]);

        return array_values($results);
    }

    /**
     * @param  MatchResult  $customer
     * @return list<string>
     */
    public function addresses(array $customer): array
    {
        $addresses = [];
        $identity = $this->identity($customer['details']);
        foreach (['bookings' => BookingRequest::class, 'quotes' => QuoteRequest::class] as $source => $model) {
            if (! $customer[$source]) {
                continue;
            }
            $query = $model::whereKey($customer[$source])->select(['id', 'details', 'job', 'created_at']);
            if ($source === 'quotes') {
                $query->where('stage', '!=', QuoteStage::Spam);
            }

            foreach ($query->lazyById(100) as $request) {
                $address = Str::squish($request->job['address'] ?? '');
                if ($address !== '' && $this->identity($this->contact($request->details)) === $identity) {
                    $key = Str::lower($address);
                    $time = $request->created_at->getTimestamp();
                    if (! isset($addresses[$key]) || $time > $addresses[$key]['time']) {
                        $addresses[$key] = ['address' => $address, 'time' => $time];
                    }
                }
            }
        }

        usort($addresses, static fn (array $a, array $b): int => $b['time'] <=> $a['time']);

        return array_column($addresses, 'address');
    }

    /** @param array{firstName:string,lastName:string,email?:string|null} $details */
    public function verifiedAccount(array $details): ?User
    {
        if (blank($details['email'] ?? null)) {
            return null;
        }

        $account = User::whereNotNull('email_verified_at')
            ->whereRaw('LOWER(email) = ?', [Str::lower(trim($details['email']))])->first();

        return $account && $this->identity($this->profile($account)) === $this->identity($details) ? $account : null;
    }

    /** @param array{firstName:string,lastName:string,email?:string|null} $details */
    private function identity(array $details): ?string
    {
        $email = trim($details['email'] ?? '');

        return $email === '' ? null : json_encode([
            Str::lower(Str::squish($details['firstName'])),
            Str::lower(Str::squish($details['lastName'])),
            Str::lower($email),
        ], JSON_THROW_ON_ERROR);
    }

    private function digits(string $number): string
    {
        return Str::of($number)->replaceMatches('/\D/', '')->replaceStart('614', '04')->toString();
    }

    /**
     * @param  array<string, mixed>  $details
     * @return Contact
     */
    private function contact(array $details): array
    {
        return [
            'firstName' => Str::squish($details['firstName']),
            'lastName' => Str::squish($details['lastName']),
            'email' => trim($details['email'] ?? ''),
            'mobile' => trim($details['mobile'] ?? ''),
        ];
    }

    /** @return Contact */
    private function profile(User $user): array
    {
        $names = $user->profileNames();

        return ['firstName' => $names['first_name'], 'lastName' => $names['last_name'], 'email' => $user->email, 'mobile' => $user->mobile ?? ''];
    }

    /** @return \Generator<int, array{source:string,id:int,details:Contact,verified:bool,time:int}> */
    private function records(): \Generator
    {
        $users = User::select(['id', 'name', 'first_name', 'last_name', 'email', 'mobile', 'email_verified_at', 'updated_at']);
        foreach ($users->lazyById(100) as $user) {
            yield ['source' => 'users', 'id' => $user->id, 'details' => $this->profile($user),
                'verified' => $user->hasVerifiedEmail(), 'time' => $user->updated_at->getTimestamp()];
        }

        foreach ([
            'bookings' => BookingRequest::query(),
            'quotes' => QuoteRequest::where('stage', '!=', QuoteStage::Spam),
            'enquiries' => Enquiry::where('stage', '!=', EnquiryStage::Spam),
        ] as $source => $query) {
            foreach ($query->select(['id', 'details', 'created_at'])->lazyById(100) as $record) {
                yield ['source' => $source, 'id' => $record->id, 'verified' => false, 'time' => $record->created_at->getTimestamp(),
                    'details' => $this->contact($record->details)];
            }
        }
    }
}
