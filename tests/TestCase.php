<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;
use Stripe\Checkout\Session;
use Stripe\Service\Checkout\SessionService;

abstract class TestCase extends BaseTestCase
{
    protected function fakeStripeCheckout(): void
    {
        config(['services.stripe.key' => 'pk_test_example', 'services.stripe.secret' => 'sk_test_example']);
        $sessions = [];
        $stripe = $this->mock(SessionService::class);
        $stripe->shouldReceive('create')->andReturnUsing(function (array $data) use (&$sessions): Session {
            $id = 'cs_test_'.$data['client_reference_id'];
            $sessions[$id] = [
                'id' => $id, 'client_secret' => $id.'_secret', 'livemode' => false, 'mode' => 'payment',
                'client_reference_id' => $data['client_reference_id'], 'expires_at' => $data['expires_at'],
                'currency' => 'aud', 'amount_total' => 2000, 'status' => 'open', 'payment_status' => 'unpaid',
            ];

            return Session::constructFrom($sessions[$id]);
        });
        $stripe->shouldReceive('retrieve')->andReturnUsing(function (string $id) use (&$sessions): Session {
            $session = $sessions[$id];
            if ($session['expires_at'] <= now()->timestamp) {
                $session['status'] = 'expired';
            }

            return Session::constructFrom($session);
        });
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
