<?php

use Dom\HTMLDocument;

use function Pest\Laravel\get;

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
