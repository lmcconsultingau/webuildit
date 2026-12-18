<?php

use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

if (! app()->environment('local', 'testing')) {
    return;
}

Route::middleware(['auth', 'verified'])->group(function () {
    Route::view('dashboard', 'dashboard')->name('dashboard');
});

require __DIR__.'/settings.php';
