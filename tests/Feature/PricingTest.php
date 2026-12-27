<?php

use Dom\HTMLDocument;

use function Pest\Laravel\get;

test('each pricing table identifies the headings for its rows and columns', function () {
    $page = HTMLDocument::createFromString(get(route('pricing'))->assertOk()->content());

    $tables = $page->querySelectorAll('main table');
    expect($tables)->toHaveCount(3);

    foreach ($tables as $table) {
        expect($table->querySelectorAll('thead th[scope="col"]'))->toHaveCount($table->querySelectorAll('thead tr:first-child > *')->length);
        expect($table->querySelectorAll('tbody tr > th[scope="row"]:first-child'))->toHaveCount($table->querySelectorAll('tbody tr')->length);
    }
});

test('visitors can compare total visit prices in both travel zones', function () {
    $response = get(route('pricing'))->assertOk()->assertViewIs('pricing');
    $page = HTMLDocument::createFromString($response->content());

    $rows = [];
    foreach ($page->querySelectorAll('table[aria-label="Total prices including travel"] tr') as $row) {
        $rows[] = array_map(fn ($cell) => trim($cell->textContent), iterator_to_array($row->querySelectorAll('th, td')));
    }

    expect($rows)->toBe([
        ['Time worked', 'Up to 10 km', 'Over 10 km to 20 km'],
        ['1 hour', '$60', '$75'],
        ['1 hour 30 minutes', '$85', '$100'],
        ['2 hours', '$110', '$125'],
        ['2 hours 30 minutes', '$135', '$150'],
        ['3 hours', '$160', '$175'],
        ['4 hours', '$210', '$225'],
    ]);
});

test('visitors can see how much of their $20 deposit is refunded on cancellation', function () {
    $response = get(route('pricing'))->assertOk()->assertSeeText('$20 deposit');
    $page = HTMLDocument::createFromString($response->content());

    $refunds = [];
    foreach ($page->querySelectorAll('table[aria-label="Deposit refunds"] tbody tr') as $row) {
        $refunds[trim($row->firstElementChild->textContent)] = trim($row->lastElementChild->textContent);
    }

    expect($refunds)->toBe([
        'More than 24 hours notice' => '$20',
        '4 to 24 hours notice' => '$10',
        'Less than 4 hours notice' => '$0',
        'We cancel your booking' => '$20',
    ]);
});

test('visitors can compare online deposit and balance payment methods', function () {
    $page = HTMLDocument::createFromString(get(route('pricing'))->assertOk()->content());

    $rows = [];
    foreach ($page->querySelectorAll('table[aria-label="Accepted payment methods"] tr') as $row) {
        $rows[] = array_map(fn ($cell) => trim($cell->textContent), iterator_to_array($row->querySelectorAll('th, td')));
    }

    expect($rows)->toBe([
        ['Method', 'Online deposit', 'Balance'],
        ['Card', 'Yes', 'Yes'],
        ['PayID', 'Yes', 'Yes'],
        ['Apple Pay', 'Yes', 'Yes'],
        ['Google Pay', 'Yes', 'Yes'],
        ['Cash', 'No', 'Yes'],
    ]);
});

test('visitors can open the service area map without leaving pricing', function () {
    $response = get(route('pricing'))->assertOk();
    $page = HTMLDocument::createFromString($response->content());

    $trigger = $page->querySelector('main button[aria-haspopup="dialog"]');
    expect($trigger?->textContent)->toContain('View the service area map');
    expect($page->querySelector('main a[href="'.route('home').'#service-area"]'))->toBeNull();
    expect($page->querySelector('dialog:has(#service-area-map) button[aria-label="Close map"]'))->not->toBeNull();
});

test('desktop and mobile navigation identify only pricing as the current page', function () {
    $page = HTMLDocument::createFromString(get(route('pricing'))->assertOk()->content());

    $menus = $page->querySelectorAll('header nav');
    expect($menus)->toHaveCount(2);

    foreach ($menus as $menu) {
        $current = $menu->querySelectorAll('a[aria-current="page"]');
        expect($current)->toHaveCount(1);
        expect($current->item(0)->getAttribute('href'))->toBe(route('pricing'));
    }
});

test('pricing links to the homepage services and its own questions', function () {
    $response = get(route('pricing'))->assertOk();
    $page = HTMLDocument::createFromString($response->content());

    expect($page->querySelector('nav a[href="'.route('home').'#services"]'))->not->toBeNull();
    expect($page->querySelector('nav a[href="#faqs"]'))->not->toBeNull();
    expect($page->getElementById('faqs'))->not->toBeNull();
});
