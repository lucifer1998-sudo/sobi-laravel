<?php

namespace App\Jobs;

use App\Models\WebhookEvent;
use App\Services\HospitablePropertyImport;
use App\Services\HospitableReservations;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class ProcessHospitableEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $webhookEventId) {}

    public function handle(HospitableReservations $reservations, HospitablePropertyImport $properties): void
    {
        $event = WebhookEvent::find($this->webhookEventId);

        if (! $event || $event->processed_at) {
            return;
        }

        $action = (string) $event->action;
        $data = $event->payload['data'] ?? [];

        try {
            if (in_array('test', $event->triggers ?? [], true)) {
                // Hospitable's "send test webhook": nothing to act on.
            } elseif ($action === 'reservation.created' || $action === 'reservation.changed') {
                $reservations->upsert($data);
            } elseif ($action === 'property.deleted') {
                $properties->flag($data['id'] ?? '', 'removed');
            } elseif ($action === 'property.merged') {
                $properties->flag($data['id'] ?? '', 'merged');
            } elseif (str_starts_with($action, 'property.')) {
                $properties->import($data);
            } else {
                // Messages, reviews and owner statements aren't used yet.
                Log::info('Ignored Hospitable webhook', ['action' => $action]);
            }

            $event->update(['processed_at' => now(), 'error' => null]);
        } catch (\Throwable $e) {
            $event->update(['error' => $e->getMessage()]);

            throw $e;
        }
    }
}
