<?php

use Dom\HTMLDocument;
use Illuminate\Support\Facades\Process;

test('the production homepage follows the launch setting', function (string $setting, string $visible, string $hidden) {
    $result = Process::env([
        'APP_ENV' => 'production',
        'SITE_LIVE' => $setting,
        'SESSION_DRIVER' => 'array',
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/',
    ])->run([PHP_BINARY, public_path('index.php')])->throw();

    $page = HTMLDocument::createFromString($result->output());

    expect($page->querySelector('main')?->textContent)
        ->toContain($visible)
        ->not->toContain($hidden);
})->with([
    'before launch' => ['false', 'Coming soon to Geelong', 'Book now'],
    'after launch' => ['true', 'From $60 for the first hour.', 'Coming soon to Geelong'],
]);

test('production keeps only the coming soon page and health check available before launch', function (string $setting) {
    $result = Process::env(['APP_ENV' => 'production', 'SITE_LIVE' => $setting])
        ->run([PHP_BINARY, base_path('artisan'), 'route:list', '--json', '--no-interaction'])
        ->throw();

    $uris = array_column(json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR), 'uri');

    expect($uris)->toContain('/', 'up');

    foreach ([
        'pricing', 'privacy', 'terms', 'booking', 'quote', 'contact', 'enquiries/{reference}', 'enquiries/{reference}/access', 'job-photos/{path}', 'stripe/webhook', 'login', 'logout', 'register', 'forgot-password', 'reset-password/{token}', 'reset-password',
        'bookings/{reference}/access', 'bookings/{reference}', 'user/confirm-password', 'email/verify', 'two-factor-challenge', 'passkeys/login',
        '.well-known/passkey-endpoints', 'dashboard', 'administration', 'administration/bookings', 'administration/bookings/{booking}', 'settings', 'settings/profile', 'settings/profile/email/{id}/{token}', 'settings/security',
    ] as $uri) {
        expect($uris)->not->toContain($uri);
    }
})->with(['disabled' => 'false', 'mistyped' => 'flase']);

test('launch enables customer, account, administration and Stripe routes in production', function () {
    $result = Process::env(['APP_ENV' => 'production', 'SITE_LIVE' => 'true'])
        ->run([PHP_BINARY, base_path('artisan'), 'route:list', '--json', '--no-interaction'])
        ->throw();

    $uris = array_column(json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR), 'uri');

    expect($uris)->toContain(
        '/', 'up', 'pricing', 'booking', 'quote', 'contact', 'stripe/webhook',
        'login', 'register', 'forgot-password', 'dashboard', 'administration', 'settings/profile',
    );
});

test('visitors see the Geelong launch announcement without a follow button when the page URL is missing', function () {
    config(['services.facebook.page_url' => null]);

    $view = $this->view('welcome');

    $view->assertSeeText('Coming soon to Geelong')
        ->assertSeeText('Flatpack assembly and product setup at your place.')
        ->assertDontSeeText('Follow us on Facebook');
});

test('the follow button opens the configured Facebook page in a new tab', function () {
    config(['services.facebook.page_url' => 'https://www.facebook.com/example']);

    $view = $this->view('welcome');

    $view->assertSeeText('Follow us on Facebook');

    $page = HTMLDocument::createFromString((string) $view);
    $link = $page->querySelector('a[href="https://www.facebook.com/example"]');

    expect($link?->getAttribute('target'))->toBe('_blank');
    expect($link?->getAttribute('rel'))->toContain('noopener');
});

test('the developer credit links to LMC in a new tab even without a Facebook page', function () {
    config(['services.facebook.page_url' => null]);

    $view = $this->view('welcome');

    $page = HTMLDocument::createFromString((string) $view);
    $link = $page->querySelector('footer a[href="https://lmcconsulting.au/"]');

    expect($link?->textContent)->toContain('Website built by');
    expect($link?->querySelector('img')?->getAttribute('alt'))->toBe('LMC');
    expect($link?->getAttribute('target'))->toBe('_blank');
    expect($link?->getAttribute('rel'))->toContain('noopener');
});
