<?php

use App\Actions\BookingDeposit;
use App\Actions\MaintainBookings;
use App\Actions\MaintainEnquiries;
use App\Actions\MaintainQuotes;
use App\Actions\PruneJobPhotos;
use App\Models\AssistedDraft;
use App\Models\BookingRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(function (BookingDeposit $deposits): void {
    BookingRequest::where('status', 'pending')
        ->where(function (Builder $query): void {
            $query->where('payment_due_at', '<=', now())
                ->orWhere(fn (Builder $pending) => $pending->whereNull('alerted_at')->where('payment_due_at', '<=', now()->addMinutes(15)));
        })
        ->orWhere('deposit_check_pending', true)
        ->eachById(fn (BookingRequest $booking) => $deposits->check($booking));
})->name('booking-deposits')
    ->everyMinute()
    ->environments(['local', 'testing', 'production'])
    ->when(fn (): bool => Route::has('booking'))
    ->withoutOverlapping();

Schedule::call(new MaintainBookings)
    ->name('booking-deadlines')
    ->everyMinute()
    ->when(fn (): bool => Route::has('administration.bookings.show'))
    ->withoutOverlapping()
    ->onOneServer();

Schedule::call(new MaintainQuotes)
    ->name('quote-deadlines')
    ->everyMinute()
    ->when(fn (): bool => Route::has('quotes.show'))
    ->withoutOverlapping()
    ->onOneServer();

Schedule::call(new MaintainEnquiries)
    ->name('enquiry-deadlines')
    ->everyMinute()
    ->when(fn (): bool => Route::has('enquiries.show'))
    ->withoutOverlapping()
    ->onOneServer();

Schedule::call(new PruneJobPhotos)
    ->name('prune-job-photos')
    ->timezone('Australia/Melbourne')
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::call(fn (): int => (new AssistedDraft)->pruneAll())
    ->name('prune-assisted-drafts')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();
