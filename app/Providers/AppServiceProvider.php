<?php

namespace App\Providers;

use App\Actions\EnquiryAccess;
use App\Actions\QuoteAccess;
use App\Models\User;
use App\Notifications\AccountSecurityChanged;
use Aws\PinpointSMSVoiceV2\PinpointSMSVoiceV2Client;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\DevCommands;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Stripe\Service\Checkout\SessionService;
use Stripe\Service\RefundService;
use Stripe\StripeClient;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(SessionService::class, fn (): SessionService => new SessionService(
            new StripeClient(config('services.stripe.secret'))
        ));
        $this->app->singleton(RefundService::class, fn (): RefundService => new RefundService(
            new StripeClient(config('services.stripe.secret'))
        ));

        $this->app->singleton(PinpointSMSVoiceV2Client::class, function (): PinpointSMSVoiceV2Client {
            $options = [
                'region' => config('services.sms.region'),
                'version' => '2022-03-31',
                'http' => ['connect_timeout' => 3, 'timeout' => 8],
                'retries' => 0,
            ];

            if (filled(config('services.sms.key'))) {
                $options['credentials'] = [
                    'key' => config('services.sms.key'),
                    'secret' => config('services.sms.secret'),
                    'token' => config('services.sms.token'),
                ];
            }

            return new PinpointSMSVoiceV2Client($options);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        Event::listen(function (PasswordReset|PasskeyRegistered|PasskeyDeleted $event): void {
            if ($event->user instanceof User) {
                $event->user->notify(new AccountSecurityChanged(match (true) {
                    $event instanceof PasskeyRegistered => 'passkey-added',
                    $event instanceof PasskeyDeleted => 'passkey-removed',
                    default => 'password',
                }));
            }
        });

        Event::listen(Verified::class, function (Verified $event): void {
            if ($event->user instanceof User && Route::has('quotes.show')) {
                QuoteAccess::linkAccount($event->user);
            }
            if ($event->user instanceof User && Route::has('enquiries.show')) {
                EnquiryAccess::linkAccount($event->user);
            }
        });

        if ($this->app->isLocal()) {
            DevCommands::artisan('schedule:work', 'scheduler');
        }
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        // Livewire cannot upload multiple files directly to an S3-compatible disk.
        if (blank(config('livewire.temporary_file_upload.disk'))) {
            config(['livewire.temporary_file_upload.disk' => 'local']);
        }

        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
