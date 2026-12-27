<?php

use Dom\HTMLDocument;

use function Pest\Laravel\get;

test('guests can open the terms from the footer and find the same cancellation refunds as on pricing', function () {
    $pricing = HTMLDocument::createFromString(get(route('pricing'))->assertOk()->content());
    $link = $pricing->querySelector('footer a[href="'.route('terms').'"]');
    expect(trim($link->textContent))->toBe('Terms');

    $terms = HTMLDocument::createFromString(get($link->getAttribute('href'))->assertOk()->content());
    $refunds = 'table[aria-label="Deposit refunds"] tbody';
    expect($terms->querySelector($refunds)->textContent)->toBe($pricing->querySelector($refunds)->textContent)
        ->and($terms->querySelector('main a[href="'.route('contact').'"]'))->not->toBeNull()
        ->and($terms->querySelector('main a[href="'.route('privacy').'"]'))->not->toBeNull();
});
