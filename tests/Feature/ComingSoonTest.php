<?php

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

    $response->assertOk()
        ->assertSeeText('Follow us on Facebook')
        ->assertSee('href="https://www.facebook.com/example"', false)
        ->assertSee('target="_blank"', false)
        ->assertSee('rel="noopener"', false);
});
