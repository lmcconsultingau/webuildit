<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property string $name
 * @property string|null $first_name
 * @property string|null $last_name
 * @property string|null $mobile
 * @property array{email:string,token:string,expires:int}|null $pending_email_change
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'first_name', 'last_name', 'email', 'password'])]
#[Hidden(['mobile', 'pending_email_change', 'password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    public static function emailLookup(string $email): string
    {
        return hash_hmac('sha256', Str::lower(trim($email)), config('app.key'));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'mobile' => 'encrypted',
            'pending_email_change' => 'encrypted:array',
        ];
    }

    public function pendingEmail(): ?string
    {
        $change = $this->pending_email_change;

        return $change && $change['expires'] > now()->timestamp ? $change['email'] : null;
    }

    /** @return HasMany<BookingRequest, $this> */
    public function unsettledVisits(): HasMany
    {
        return $this->bookingRequests()
            ->where(fn (Builder $query) => $query
                ->whereNotIn('stage', BookingStage::HISTORY)
                ->orWhere('status', 'pending')
                ->orWhere('deposit_check_pending', true)
                ->orWhereIn('refund_status', ['pending', 'processing', 'review', 'failed']));
    }

    /** @return array{first_name:string,last_name:string} */
    public function profileNames(): array
    {
        if ($this->first_name !== null && $this->last_name !== null) {
            return ['first_name' => $this->first_name, 'last_name' => $this->last_name];
        }
        [$first, $last] = array_pad(explode(' ', trim($this->name), 2), 2, '');

        return ['first_name' => $first, 'last_name' => $last];
    }

    /** @return HasMany<BookingRequest, $this> */
    public function bookingRequests(): HasMany
    {
        return $this->hasMany(BookingRequest::class);
    }

    /** @return HasMany<QuoteRequest, $this> */
    public function quoteRequests(): HasMany
    {
        return $this->hasMany(QuoteRequest::class);
    }

    /** @return HasMany<Enquiry, $this> */
    public function enquiries(): HasMany
    {
        return $this->hasMany(Enquiry::class);
    }
}
