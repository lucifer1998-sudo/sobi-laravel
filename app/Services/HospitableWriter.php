<?php

namespace App\Services;

use App\Http\Traits\HospitableTrait;
use App\Models\Property;
use Illuminate\Support\Facades\Log;

/**
 * The only way Sobi writes to Hospitable. Every write is refused unless
 * HOSPITABLE_WRITES_ENABLED is on and the property is listed in
 * HOSPITABLE_WRITE_PROPERTY_IDS (or that is "*"). When refused, the request is logged instead,
 * so a dry run shows exactly what would have been sent.
 *
 * The client's account is live: never add a property to the allowlist without
 * the user's explicit permission.
 */
class HospitableWriter
{
    use HospitableTrait;

    /**
     * Whether a write to this property would really be sent.
     */
    public function allowedFor(string $propertyId): bool
    {
        if (! config('services.hospitable.writes_enabled')) {
            return false;
        }

        $allowed = config('services.hospitable.write_property_ids', []);

        // "*" opens every listing, for production. Local setups name their test listings.
        return $allowed === ['*'] || in_array($propertyId, $allowed, true);
    }

    /**
     * Creates a manual reservation that holds the dates on every channel.
     *
     * Hospitable ignores minimum stay and blocked dates here for our token,
     * so callers must have checked App\Services\Availability first.
     */
    /**
     * Whether Sobi can change this listing's calendar (prices, minimum stay,
     * blocks). Hospitable refuses calendar writes for listings whose Airbnb
     * connection is limited ("calendar restricted").
     */
    public function canWriteCalendar(Property $property): bool
    {
        return $this->allowedFor($property->id) && ! $property->calendar_restricted;
    }

    public function createReservation(string $propertyId, array $reservation): array
    {
        return $this->send('POST', 'reservations', array_merge(['property_id' => $propertyId], $reservation), $propertyId);
    }

    public function cancelReservation(string $propertyId, string $reservationId, string $initiatedBy = 'host'): array
    {
        return $this->send('POST', "reservations/{$reservationId}/cancel", ['initiated_by' => $initiatedBy], $propertyId);
    }

    /**
     * Opens or closes nights on the property's calendar, e.g. an admin block.
     * $dates are Y-m-d strings. Hospitable applies this asynchronously.
     */
    public function setAvailability(string $propertyId, array $dates, bool $available, ?string $note = null): array
    {
        $days = [];
        foreach ($dates as $date) {
            $days[] = ['date' => $date, 'available' => $available];
        }

        return $this->send('PUT', "properties/{$propertyId}/calendar", ['note' => $note, 'dates' => $days], $propertyId);
    }

    /**
     * Sets the nightly price (in cents) and/or minimum stay on the property's
     * calendar for each of $dates. A null leaves that value as it is in
     * Hospitable, so only what the admin changed is sent.
     */
    public function setRates(string $propertyId, array $dates, ?int $priceCents, ?int $minStay): array
    {
        $days = [];
        foreach ($dates as $date) {
            $day = ['date' => $date];
            if ($priceCents !== null) {
                $day['price'] = ['amount' => $priceCents];
            }
            if ($minStay !== null) {
                $day['min_stay'] = $minStay;
            }
            $days[] = $day;
        }

        return $this->send('PUT', "properties/{$propertyId}/calendar", ['dates' => $days], $propertyId);
    }

    /**
     * Returns what happened, so callers can tell a dry run from a refusal:
     * ['sent' => bool, 'ok' => bool, 'status' => ?int, 'data' => ?array, 'error' => ?string]
     */
    private function send(string $method, string $endpoint, array $body, string $propertyId): array
    {
        if (! $this->allowedFor($propertyId)) {
            Log::info('Hospitable write not sent (writes off or property not allowlisted)', [
                'method' => $method,
                'endpoint' => $endpoint,
                'property_id' => $propertyId,
                'body' => $body,
            ]);

            return ['sent' => false, 'ok' => false, 'status' => null, 'data' => null, 'error' => null];
        }

        $response = $this->executeApiCallRaw($method, $endpoint, $body);

        if ($response === null) {
            return ['sent' => false, 'ok' => false, 'status' => null, 'data' => null, 'error' => 'Hospitable is not configured.'];
        }

        Log::info('Hospitable write sent', [
            'method' => $method,
            'endpoint' => $endpoint,
            'property_id' => $propertyId,
            'status' => $response->status(),
        ]);

        if ($response->successful()) {
            return ['sent' => true, 'ok' => true, 'status' => $response->status(), 'data' => $response->json(), 'error' => null];
        }

        $message = $response->json('message') ?? $response->json('reason_phrase') ?? $response->body();

        return ['sent' => true, 'ok' => false, 'status' => $response->status(), 'data' => $response->json(), 'error' => (string) $message];
    }
}
