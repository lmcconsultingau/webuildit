<?php

use App\Models\User;
use Dom\HTMLDocument;

use function Pest\Laravel\get;

test('public pages remain indexable with distinct descriptions and canonical URLs without tracking parameters', function () {
    $descriptions = [];

    foreach (['home', 'pricing', 'booking', 'quote', 'contact', 'privacy', 'terms'] as $route) {
        $page = HTMLDocument::createFromString(get(route($route, ['utm_source' => 'facebook']))->assertOk()->content());
        expect($page->querySelector('head meta[name="robots"][content*="noindex"]'))->toBeNull();
        $canonical = $page->querySelectorAll('head link[rel="canonical"]');
        expect($canonical)->toHaveCount(1);
        expect($canonical->item(0)->getAttribute('href'))->toBe(route($route));

        $tags = $page->querySelectorAll('head meta[name="description"]');

        expect($tags)->toHaveCount(1);
        $description = trim($tags->item(0)->getAttribute('content'));
        expect($description)->not->toBeEmpty();
        expect($descriptions)->not->toContain($description);
        $descriptions[] = $description;
    }
});

test('draft links stay out of search and point to the public form as canonical', function (string $route) {
    $url = route($route, ['draft' => 'da2418bc-e826-402b-b831-020c33997afe']);
    $page = HTMLDocument::createFromString(get($url)->assertOk()->content());

    expect($page->querySelector('head meta[name="robots"]')?->getAttribute('content'))->toBe('noindex');
    expect($page->querySelector('head link[rel="canonical"]')?->getAttribute('href'))->toBe(route($route));
})->with(['booking', 'quote', 'contact']);

test('account access pages stay out of search results', function (string $route) {
    $page = HTMLDocument::createFromString(get(route($route))->assertOk()->content());

    expect($page->querySelector('head meta[name="robots"]')?->getAttribute('content'))->toBe('noindex');
    expect($page->querySelector('meta[name="description"]'))->toBeNull();
    expect($page->querySelector('link[rel="canonical"]'))->toBeNull();
})->with(['login', 'register', 'password.request']);

test('the header, mobile menu and footer link to the right account page', function (bool $signedIn) {
    if ($signedIn) {
        $this->actingAs(User::factory()->make());
    }

    $page = HTMLDocument::createFromString(get(route('home'))->assertOk()->content());
    $destination = route($signedIn ? 'dashboard' : 'login');
    $label = $signedIn ? 'My account' : 'Log in';
    $other = route($signedIn ? 'login' : 'dashboard');

    $menus = $page->querySelectorAll('header nav, footer nav');
    expect($menus)->toHaveCount(3);
    foreach ($menus as $menu) {
        $links = $menu->querySelectorAll('a[href="'.$destination.'"]');
        expect($links)->toHaveCount(1)
            ->and(trim($links->item(0)->textContent))->toBe($label)
            ->and($menu->querySelector('a[href="'.$other.'"]'))->toBeNull()
            ->and($menu->querySelector('a[href="'.route('register').'"]'))->toBeNull();
    }
})->with(['guest' => false, 'customer' => true]);

test('the development homepage links to pricing and the service, travel and FAQ sections', function () {
    $response = get(route('home'));

    $response->assertOk()
        ->assertViewIs('home')
        ->assertSeeText('Flatpack assembly')
        ->assertSeeText('Product setup')
        ->assertSeeText('From $60 for the first hour.')
        ->assertSeeText('$15 per visit')
        ->assertDontSeeText('Coming soon to Geelong');

    $page = HTMLDocument::createFromString($response->content());

    expect($page->querySelector('nav a[href="'.route('pricing').'"]'))->not->toBeNull();
    expect($page->querySelector('header nav a[aria-current="page"]'))->toBeNull();
    expect($page->querySelector('#pricing a[href="'.route('pricing').'"]'))->not->toBeNull();

    foreach (['services', 'service-area', 'faqs'] as $section) {
        expect($page->getElementById($section))->not->toBeNull();
        expect($page->querySelector('nav a[href="#'.$section.'"]'))->not->toBeNull();
    }
});

test('visitors can expand the service area map and access its controls', function () {
    $response = get(route('home'))->assertOk();
    $page = HTMLDocument::createFromString($response->content());

    $trigger = $page->querySelector('#service-area button[aria-haspopup="dialog"]');
    expect($trigger?->textContent)->toContain('Expand map');
    expect($trigger?->querySelector('img'))->not->toBeNull();
    expect($page->querySelector('#service-area figcaption button'))->toBeNull();

    $viewer = $page->querySelector('dialog:has(#service-area-map)');
    expect($viewer?->querySelector('button[aria-label="Zoom in"]'))->not->toBeNull();
    expect($viewer?->querySelector('button[aria-label="Zoom out"]'))->not->toBeNull();
    expect($viewer?->textContent)->toContain('Reset');
    expect($viewer?->querySelector('button[aria-label="Close map"][autofocus]'))->not->toBeNull();
});
