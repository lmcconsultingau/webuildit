<?php

namespace App\Notifications\Channels;

use App\Notifications\BookingUpdate;
use App\Notifications\QuoteReceived;
use Aws\PinpointSMSVoiceV2\PinpointSMSVoiceV2Client;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class AmazonSms
{
    public static function ownerMobile(): ?string
    {
        if (app()->isProduction() && blank(config('services.sms.identity'))) {
            return null;
        }

        $mobile = config('app.owner.mobile');
        if (app()->isProduction() && blank($mobile)) {
            Log::warning('Set OWNER_MOBILE to receive SMS alerts.');
        }

        return $mobile;
    }

    public function send(AnonymousNotifiable $notifiable, BookingUpdate|QuoteReceived $notification): void
    {
        if (! app()->isProduction()) {
            Log::info('Owner SMS preview', ['message' => $notification->toSms()]);

            return;
        }

        $identity = config('services.sms.identity');
        if (blank($identity)) {
            return;
        }

        $mobile = str_replace([' ', '-', '(', ')'], '', trim($notifiable->routeNotificationFor(self::class)));
        if (str_starts_with($mobile, '04')) {
            $mobile = '+61'.substr($mobile, 1);
        }

        if (! preg_match('/^\+614[0-9]{8}$/D', $mobile)) {
            throw new InvalidArgumentException('Set OWNER_MOBILE to an Australian mobile number.');
        }

        app(PinpointSMSVoiceV2Client::class)->sendTextMessage([
            'DestinationPhoneNumber' => $mobile,
            'OriginationIdentity' => $identity,
            'MessageType' => 'TRANSACTIONAL',
            'MessageBody' => $notification->toSms(),
        ]);
    }
}
