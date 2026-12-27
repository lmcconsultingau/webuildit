<?php

use Dom\HTMLDocument;

use function Pest\Laravel\get;

test('guests can open the privacy policy from the footer and contact the owner about their records', function () {
    $home = HTMLDocument::createFromString(get(route('home'))->assertOk()->content());
    $link = $home->querySelector('footer a[href="'.route('privacy').'"]');
    expect(trim($link->textContent))->toBe('Privacy');

    $policy = HTMLDocument::createFromString(get($link->getAttribute('href'))->assertOk()->content());
    expect($policy->querySelector('main a[href="'.route('contact').'"]'))->not->toBeNull()
        ->and($policy->querySelector('nav a[href="'.route('home').'#faqs"]'))->not->toBeNull();
});
