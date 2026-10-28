<?php

namespace App\Http\Controllers\Api\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessHospitableEvent;
use App\Models\WebhookEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class HospitableWebhookController extends Controller
{
    /**
     * Hospitable retries anything that isn't a quick 200 (up to 5 times, over
     * about 7 hours), so this only checks the signature, stores the event and
     * hands it to the queue.
     */
    public function store(Request $request): JsonResponse
    {
        $rawBody = $request->getContent();
        $secret = (string) config('services.hospitable.webhook_secret');
        $signatureChecked = false;

        if ($secret !== '') {
            $expected = hash_hmac('sha256', $rawBody, $secret);

            if (! hash_equals($expected, (string) $request->header('Signature'))) {
                Log::warning('Hospitable webhook with a bad signature was refused');

                return response()->json(['message' => 'Invalid signature.'], 401);
            }

            $signatureChecked = true;
        } elseif (! app()->environment('local')) {
            // Outside local development an unsigned event is never trusted.
            Log::error('HOSPITABLE_WEBHOOK_SECRET is not set; webhook refused');

            return response()->json(['message' => 'Webhook secret not configured.'], 503);
        }

        $payload = json_decode($rawBody, true);

        if (! is_array($payload) || empty($payload['id'])) {
            return response()->json(['message' => 'Unreadable payload.'], 422);
        }

        $event = WebhookEvent::firstOrCreate(
            ['source' => 'hospitable', 'event_id' => (string) $payload['id']],
            [
                'action' => $payload['action'] ?? null,
                'triggers' => $payload['triggers'] ?? null,
                'payload' => $payload,
                'signature_checked' => $signatureChecked,
            ]
        );

        // A retry of an event we already have is acknowledged and not queued again.
        if ($event->wasRecentlyCreated) {
            ProcessHospitableEvent::dispatch($event->id);
        }

        return response()->json(['received' => true]);
    }
}
