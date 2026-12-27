<?php

use App\Actions\BookingAccess;
use App\Actions\EnquiryAccess;
use App\Actions\QuoteAccess;
use App\Http\Controllers\JobPhotoController;
use App\Http\Controllers\StripeWebhookController;
use App\Livewire\Administration;
use App\Livewire\AdministrationBookingDetails;
use App\Livewire\AdministrationBookings;
use App\Livewire\AdministrationCalendar;
use App\Livewire\AdministrationCreate;
use App\Livewire\AdministrationEnquiries;
use App\Livewire\AdministrationEnquiryDetails;
use App\Livewire\AdministrationQuoteDetails;
use App\Livewire\AdministrationQuotes;
use App\Livewire\Booking;
use App\Livewire\Contact;
use App\Livewire\Dashboard;
use App\Livewire\ManageEnquiry;
use App\Livewire\ManageQuote;
use App\Livewire\Quote;
use Illuminate\Support\Facades\Route;

if (! config('app.site_live')) {
    Route::view('/', 'welcome')->name('home');

    return;
}

Route::view('/', 'home')->name('home');
Route::view('/pricing', 'pricing')->name('pricing');
Route::view('/privacy', 'privacy')->name('privacy');
Route::view('/terms', 'terms')->name('terms');
Route::livewire('/booking', Booking::class)->name('booking');
Route::get('/bookings/{reference}/access', BookingAccess::class)->whereUuid('reference')->name('bookings.access');
Route::livewire('/bookings/{reference}', Booking::class)->whereUuid('reference')->name('bookings.show');
Route::livewire('/quote', Quote::class)->name('quote');
Route::get('/quotes/{reference}/access', QuoteAccess::class)->whereUuid('reference')->name('quotes.access');
Route::livewire('/quotes/{reference}', ManageQuote::class)->whereUuid('reference')->name('quotes.show');
Route::livewire('/contact', Contact::class)->name('contact');
Route::get('/enquiries/{reference}/access', EnquiryAccess::class)->whereUuid('reference')->name('enquiries.access');
Route::livewire('/enquiries/{reference}', ManageEnquiry::class)->whereUuid('reference')->name('enquiries.show');
Route::get('/job-photos/{path}', JobPhotoController::class)
    ->where('path', '(?:bookings|quotes|enquiries|drafts)/[a-zA-Z0-9-]+/[a-zA-Z0-9]+\.[a-zA-Z0-9]+')
    ->middleware('signed')
    ->name('job-photos.show');
Route::post('/stripe/webhook', StripeWebhookController::class)
    ->withoutMiddleware('web')
    ->name('stripe.webhook');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('dashboard', Dashboard::class)->name('dashboard');
    Route::livewire('administration', Administration::class)->can('access administration')->name('administration');
    Route::livewire('administration/calendar', AdministrationCalendar::class)
        ->can('access administration')->name('administration.calendar');
    Route::livewire('administration/bookings', AdministrationBookings::class)
        ->can('access administration')->name('administration.bookings');
    Route::livewire('administration/bookings/create', AdministrationCreate::class)
        ->defaults('booking', true)->can('access administration')->name('administration.bookings.create');
    Route::livewire('administration/bookings/{booking}', AdministrationBookingDetails::class)
        ->whereNumber('booking')->can('access administration')->name('administration.bookings.show');
    Route::livewire('administration/quotes', AdministrationQuotes::class)
        ->can('access administration')->name('administration.quotes');
    Route::livewire('administration/quotes/create', AdministrationCreate::class)
        ->can('access administration')->name('administration.quotes.create');
    Route::livewire('administration/quotes/{quote}', AdministrationQuoteDetails::class)
        ->whereNumber('quote')->can('access administration')->name('administration.quotes.show');
    Route::livewire('administration/enquiries', AdministrationEnquiries::class)
        ->can('access administration')->name('administration.enquiries');
    Route::livewire('administration/enquiries/{enquiry}', AdministrationEnquiryDetails::class)
        ->whereNumber('enquiry')->can('access administration')->name('administration.enquiries.show');
});

require __DIR__.'/settings.php';
