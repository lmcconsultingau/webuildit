<?php

use App\Actions\PruneJobPhotos;
use App\Models\BookingRequest;
use App\Models\QuoteRequest;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;

uses(LazilyRefreshDatabase::class);

test('daily cleanup respects original file dates for older quotes and scheduled dates for bookings', function () {
    $this->travelTo(CarbonImmutable::parse('2027-05-10 04:00', 'Australia/Melbourne'));
    config(['filesystems.default' => 'photos']);
    $disk = Storage::fake('photos');
    $cutoff = CarbonImmutable::parse('2027-02-09 04:00', 'Australia/Melbourne')->utc();
    $older = $cutoff->subDay();
    $newer = $cutoff->addSecond();

    $expired = [
        QuoteRequest::factory()->make(['created_at' => $cutoff]),
        BookingRequest::factory()->make(['created_at' => $cutoff, 'starts_at' => null]),
        BookingRequest::factory()->make(['created_at' => $older, 'starts_at' => $cutoff, 'status' => 'paid']),
    ];
    $retained = [
        QuoteRequest::factory()->make(['created_at' => $older]),
        BookingRequest::factory()->make(['created_at' => $newer, 'starts_at' => $older]),
        BookingRequest::factory()->make(['created_at' => $older, 'starts_at' => $newer]),
        BookingRequest::factory()->make(['created_at' => $older, 'starts_at' => now()->addWeek()]),
    ];
    foreach ([...$expired, ...$retained] as $request) {
        $directory = ($request instanceof BookingRequest ? 'bookings/' : 'quotes/').$request->reference;
        $photos = [$directory.'/one.jpg', $directory.'/two.jpg'];
        foreach ($photos as $photo) {
            $disk->put($photo, 'photo');
            if ($request instanceof QuoteRequest) {
                touch($disk->path($photo), $request === $expired[0] ? $cutoff->timestamp : $newer->timestamp);
            }
        }
        $request->job = [...$request->job, 'photos' => $photos];
        $request->updated_at = $request->created_at;
        $request->save();
        $request->refresh();
    }

    $this->artisan('schedule:run')->assertSuccessful();

    foreach ($expired as $request) {
        $disk->assertMissing($request->job['photos']);
        $saved = $request->fresh();
        $expected = [...$request->job, 'photos' => []];
        if ($request instanceof BookingRequest) {
            $expected['photosExpired'] = true;
        }
        expect($saved->job)->toBe($expected);
        expect(Arr::except($saved->getAttributes(), 'job'))->toBe(Arr::except($request->getAttributes(), 'job'));
    }
    foreach ($retained as $request) {
        $disk->assertExists($request->job['photos']);
        expect($request->fresh()->job)->toBe($request->job);
    }
});

test('failed deletions remain eligible for retry and files from other requests are protected', function () {
    $disk = Storage::fake('local');
    $quote = QuoteRequest::factory()->make(['created_at' => now()->subDays(91)]);
    $removed = 'quotes/'.$quote->reference.'/one.jpg';
    $retry = 'quotes/'.$quote->reference.'/two.jpg';
    $other = 'quotes/another-request/one.jpg';
    $quote->job = [...$quote->job, 'photos' => [$removed, $retry, $other],
        'photoUploadedAt' => array_fill_keys(['one.jpg', 'two.jpg'], now()->subDays(91)->timestamp)];
    $quote->save();
    $disk->put($removed, 'photo');
    $disk->put($retry, 'photo');
    $disk->put($other, 'photo');
    $failure = Mockery::mock(FilesystemAdapter::class);
    $failure->shouldReceive('delete')->once()->with($retry)->andReturn(false);
    Storage::shouldReceive('disk')->times(3)->andReturn($disk, $failure, $disk);
    $cleanup = new PruneJobPhotos;

    $cleanup();
    $disk->assertMissing($removed);
    expect($quote->refresh()->job['photos'])->toBe([$retry, $other]);

    $cleanup();
    $disk->assertMissing($retry);
    $disk->assertExists($other);
    expect($quote->refresh()->job['photos'])->toBe([$other]);
});
