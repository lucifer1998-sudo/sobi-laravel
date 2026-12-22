<?php

namespace App\Jobs;

use App\Models\BlockedDate;
use App\Services\HospitableWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

/**
 * Closes (or, when a block is removed, reopens) an admin block's nights on
 * the Hospitable calendar so other channels can't sell them. Properties that
 * are calendar restricted in Hospitable refuse this; the block still holds on
 * Sobi and shows as not synced.
 */
class PushBlockToHospitable implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * $blockId is null when the block was deleted: the nights are reopened.
     */
    public function __construct(
        public string $propertyId,
        public string $startDate,
        public string $endDate,
        public bool $available,
        public ?int $blockId = null,
        public ?string $note = null,
    ) {}

    public function handle(HospitableWriter $writer): void
    {
        $dates = [];
        for ($night = Carbon::parse($this->startDate); $night->lt(Carbon::parse($this->endDate)); $night->addDay()) {
            $dates[] = $night->toDateString();
        }

        if (count($dates) === 0) {
            return;
        }

        $result = $writer->setAvailability($this->propertyId, $dates, $this->available, $this->note);

        if ($result['ok']) {
            RefreshHospitableCalendar::afterChange($this->propertyId, $this->startDate, $this->endDate);
        }
        // Tried again whether the nights are being closed or reopened. A refusal
        // (4xx) stays a refusal, e.g. a listing restricted in Hospitable.
        if ($result['sent'] && ! $result['ok'] && ($result['status'] >= 500 || $result['status'] === 429)) {
            $this->release(120);
        }

        $block = $this->blockId ? BlockedDate::find($this->blockId) : null;

        if (! $block) {
            return;
        }

        if (! $result['sent']) {
            $block->update(['hospitable_sync_status' => 'not_sent', 'hospitable_sync_error' => $result['error']]);

            return;
        }

        if (! $result['ok']) {
            $block->update(['hospitable_sync_status' => 'failed', 'hospitable_sync_error' => $result['error']]);

            return;
        }

        $block->update([
            'hospitable_sync_status' => 'synced',
            'hospitable_synced_at' => now(),
            'hospitable_sync_error' => null,
        ]);
    }
}
