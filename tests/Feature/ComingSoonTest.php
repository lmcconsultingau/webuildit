<?php

use Dom\HTMLDocument;
use Illuminate\Support\Facades\Process;

use function Pest\Laravel\get;

test('production keeps the coming soon page and health check available without account routes', function () {
    $result = Process::env(['APP_ENV' => 'production'])
        ->run([PHP_BINARY, base_path('artisan'), 'route:list', '--json', '--no-interaction'])
        ->throw();

    $uris = array_column(json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR), 'uri');

    expect($uris)->toContain('/', 'up');

    foreach ([
        'login', 'logout', 'register', 'forgot-password', 'reset-password/{token}', 'reset-password',
        'user/confirm-password', 'email/verify', 'two-factor-challenge', 'passkeys/login',
        '.well-known/passkey-endpoints', 'dashboard', 'settings', 'settings/profile', 'settings/security',
    ] as $uri) {
        expect($uris)->not->toContain($uri);
    }
});

test('visitors see the Geelong launch announcement without a follow button when the page URL is missing', function () {
    config(['services.facebook.page_url' => null]);

    $response = get(route('home'));

    $response->assertOk()
        ->assertSeeText('Coming soon to Geelong')
        ->assertSeeText('Flat-pack assembly and product setup at your place.')
        ->assertDontSeeText('Follow us on Facebook');
});

test('the follow button opens the configured Facebook page in a new tab', function () {
    config(['services.facebook.page_url' => 'https://www.facebook.com/example']);

    $response = get(route('home'));

    $response->assertOk()->assertSeeText('Follow us on Facebook');

    $page = HTMLDocument::createFromString($response->getContent());
    $link = $page->querySelector('a[href="https://www.facebook.com/example"]');

    expect($link?->getAttribute('target'))->toBe('_blank');
    expect($link?->getAttribute('rel'))->toContain('noopener');
});

test('the developer credit links to LMC in a new tab even without a Facebook page', function () {
    config(['services.facebook.page_url' => null]);

    $response = get(route('home'));

    $response->assertOk();

    $page = HTMLDocument::createFromString($response->getContent());
    $link = $page->querySelector('footer a[href="https://lmcconsulting.au/"]');

    expect($link?->textContent)->toContain('Website built by');
    expect($link?->querySelector('img')?->getAttribute('alt'))->toBe('LMC');
    expect($link?->getAttribute('target'))->toBe('_blank');
    expect($link?->getAttribute('rel'))->toContain('noopener');
});
