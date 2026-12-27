<?php

namespace App\Actions;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

#[Scoped]
class BookingTravelDistance
{
    /** @var array<string, array<string, int|null>> Driving seconds by origin and destination for this request only. */
    private array $seconds = [];

    /** Return the shortest suggested driving distance in metres, or null for manual review. */
    public function __invoke(string $address): ?int
    {
        $base = config('services.google.booking_base');
        $limit = 'booking-route:'.request()->ip();

        if (blank(config('services.google.routes_key')) || blank($base) || RateLimiter::tooManyAttempts($limit, 10)) {
            return null;
        }

        RateLimiter::hit($limit);
        try {
            $response = $this->route(Http::acceptJson(), $base, $address, distance: true);
        } catch (ConnectionException) {
            $response = null;
        }

        if (! $response instanceof Response || ! $this->verified($response)) {
            // The manual address form adds the country when the lookup fails.
            $this->seconds[$base][$address] = null;
            $this->seconds[$base][Str::finish($address, ', Australia')] = null;

            return null;
        }

        $this->seconds[$base][$address] = $this->duration($response);

        return $response->collect('routes')->pluck('distanceMeters')
            ->filter(fn (mixed $metres): bool => is_int($metres) && $metres > 0)
            ->min();
    }

    /**
     * @param  list<array{string, string}>  $journeys
     * @return array<string, array<string, int|null>>
     */
    public function drivingTimes(array $journeys): array
    {
        $pending = [];
        $limit = 'booking-drive:'.request()->ip();

        foreach ($journeys as [$from, $to]) {
            if (array_key_exists($to, $this->seconds[$from] ?? [])) {
                continue;
            }

            $this->seconds[$from][$to] = null;

            if (blank($from) || blank($to)) {
                continue;
            }

            if (mb_strtolower(trim($from)) === mb_strtolower(trim($to))) {
                $this->seconds[$from][$to] = 0;
            } elseif (filled(config('services.google.routes_key')) && ! RateLimiter::tooManyAttempts($limit, 60)) {
                RateLimiter::hit($limit);
                $pending[] = [$from, $to];
            }
        }

        if ($pending) {
            $responses = Http::pool(function (Pool $pool) use ($pending): void {
                foreach ($pending as $index => [$from, $to]) {
                    $this->route($pool->as((string) $index), $from, $to);
                }
            });

            foreach ($responses as $index => $response) {
                if (! $response instanceof Response || ! $this->verified($response)) {
                    continue;
                }

                [$from, $to] = $pending[$index];
                $this->seconds[$from][$to] = $this->duration($response);
            }
        }

        return $this->seconds;
    }

    private function duration(Response $response): ?int
    {
        $duration = $response->json('routes.0.duration');

        return is_string($duration) && preg_match('/^\d+(?:\.\d{1,9})?s$/D', $duration) ? (int) ceil((float) $duration) : null;
    }

    private function route(PendingRequest $request, string $from, string $to, bool $distance = false): Response|PromiseInterface
    {
        return $request->connectTimeout(2)->timeout(5)->withHeaders([
            'X-Goog-Api-Key' => config('services.google.routes_key'),
            'X-Goog-FieldMask' => $distance ? 'routes.distanceMeters,routes.duration,geocodingResults' : 'routes.duration,geocodingResults',
        ])->post('https://routes.googleapis.com/directions/v2:computeRoutes', [
            'origin' => ['address' => $from],
            'destination' => ['address' => $to],
            'regionCode' => 'AU',
            'travelMode' => 'DRIVE',
            'routingPreference' => 'TRAFFIC_UNAWARE',
            'computeAlternativeRoutes' => $distance,
        ]);
    }

    private function verified(Response $response): bool
    {
        if (! $response->successful()) {
            return false;
        }

        foreach (['origin', 'destination'] as $point) {
            $match = $response->json('geocodingResults.'.$point);
            $types = $match['type'] ?? [];

            if (($match['partialMatch'] ?? false) || ! is_array($types) || ! array_intersect(['street_address', 'premise', 'subpremise'], $types)) {
                return false;
            }
        }

        return true;
    }
}
