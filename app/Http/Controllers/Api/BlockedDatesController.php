<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\PushBlockToHospitable;
use App\Jobs\RefreshHospitableCalendar;
use App\Models\BlockedDate;
use App\Models\Booking;
use App\Models\CalendarDay;
use App\Models\Property;
use App\Services\HospitableWriter;
use App\Support\QueueNow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Changes staff make to one listing's nights from the bookings calendar (on
 * the Calendar page or in the listing editor): their own blocks for
 * maintenance or owner use, and the nightly price and minimum stay where Sobi
 * can write to Hospitable. The calendar itself is BookingsController::calendar.
 * Owners and staff only.
 */
class BlockedDatesController extends Controller
{
    /**
     * The admin picks the first and the last night to block. Stored with an
     * exclusive end date, like a booking's check-out.
     */
    public function store(Request $request, string $id): JsonResponse
    {
        $this->authorizeStaff();

        $property = Property::findOrFail($id);

        $validated = $request->validate([
            'first_night' => 'required|date_format:Y-m-d|after_or_equal:today',
            'last_night' => 'required|date_format:Y-m-d|after_or_equal:first_night',
            'reason' => 'required|in:maintenance,owner,other',
            'note' => 'nullable|string|max:512',
        ]);

        $start = Carbon::parse($validated['first_night']);
        $end = Carbon::parse($validated['last_night'])->addDay();

        if ($start->diffInDays($end) > 366) {
            throw ValidationException::withMessages(['last_night' => ['Block at most a year at a time.']]);
        }

        $range = [$start->toDateString(), $end->toDateString()];

        if (Booking::where('property_id', $property->id)->holdingNightsBetween(...$range)->exists()) {
            throw ValidationException::withMessages(['first_night' => ['A guest is staying on some of those nights. Cancel or move the stay first.']]);
        }

        if (BlockedDate::where('property_id', $property->id)->coveringNightsBetween(...$range)->exists()) {
            throw ValidationException::withMessages(['first_night' => ['Some of those nights are already blocked.']]);
        }

        $block = BlockedDate::create([
            'property_id' => $property->id,
            'start_date' => $range[0],
            'end_date' => $range[1],
            'reason' => $validated['reason'],
            'note' => $validated['note'] ?? null,
            'created_by' => Auth::id(),
            'hospitable_sync_status' => 'pending',
        ]);

        QueueNow::dispatch(new PushBlockToHospitable($property->id, $range[0], $range[1], false, $block->id, $this->hospitableNote($block)));

        return response()->json($this->blockRow($block->fresh()), 201);
    }

    /**
     * Changes the nightly price and/or minimum stay for a run of nights. The
     * prices live in Hospitable, so this writes there and only copies the new
     * values into Sobi once Hospitable has accepted them. Listings that can't
     * be written to (writes off, not on the allowlist, or calendar restricted)
     * are refused, since Sobi has nowhere else to keep a price.
     */
    public function updateRates(Request $request, string $id, HospitableWriter $writer): JsonResponse
    {
        $this->authorizeStaff();

        $property = Property::findOrFail($id);

        $validated = $request->validate([
            'first_night' => 'required|date_format:Y-m-d|after_or_equal:today',
            'last_night' => 'required|date_format:Y-m-d|after_or_equal:first_night|before:'.today()->addDays(1095)->toDateString(),
            'price' => 'nullable|integer|min:100|max:10000000|required_without:min_stay',
            'min_stay' => 'nullable|integer|min:1|max:365',
        ]);

        if (! $writer->canWriteCalendar($property)) {
            abort(422, 'Prices for this listing can only be changed in Hospitable.');
        }

        $dates = [];
        for ($night = Carbon::parse($validated['first_night']); $night->lte(Carbon::parse($validated['last_night'])); $night->addDay()) {
            $dates[] = $night->toDateString();
        }

        if (count($dates) > 366) {
            throw ValidationException::withMessages(['last_night' => ['Change at most a year of nights at a time.']]);
        }

        $price = $validated['price'] ?? null;
        $minStay = $validated['min_stay'] ?? null;
        $result = $writer->setRates($property->id, $dates, $price, $minStay);

        if (! $result['ok']) {
            abort(422, 'Hospitable did not accept the change: '.($result['error'] ?: 'no reason given'));
        }

        Log::info('Nightly rates changed in Hospitable from Sobi', [
            'property_id' => $property->id,
            'first_night' => $dates[0],
            'last_night' => end($dates),
            'price' => $price,
            'min_stay' => $minStay,
            'user_id' => Auth::id(),
        ]);

        // Hospitable applies the change a few seconds later. Sobi's copy is
        // updated now so the calendar shows it, and the next sync confirms it.
        $changes = [];
        if ($price !== null) {
            $changes['price'] = $price;
        }
        if ($minStay !== null) {
            $changes['min_stay'] = $minStay;
        }
        CalendarDay::where('property_id', $property->id)->whereIn('date', $dates)->update($changes);
        RefreshHospitableCalendar::afterChange($property->id, $dates[0], end($dates));

        return response()->json(['updated' => count($dates)]);
    }

    public function destroy(string $id, int $blockId): JsonResponse
    {
        $this->authorizeStaff();

        $block = BlockedDate::where('property_id', $id)->findOrFail($blockId);
        $startDate = $block->start_date->toDateString();
        $endDate = $block->end_date->toDateString();
        $wasSynced = $block->hospitable_sync_status === 'synced';

        $block->delete();

        // Only reopen nights on Hospitable that this block closed there.
        if ($wasSynced) {
            QueueNow::dispatch(new PushBlockToHospitable($id, $startDate, $endDate, true));
        }

        return response()->json(['deleted' => true]);
    }

    private function blockRow(BlockedDate $block): array
    {
        return [
            'id' => $block->id,
            'first_night' => $block->start_date->toDateString(),
            'last_night' => $block->end_date->copy()->subDay()->toDateString(),
            'start_date' => $block->start_date->toDateString(),
            'end_date' => $block->end_date->toDateString(),
            'reason' => $block->reason,
            'note' => $block->note,
            'hospitable_sync_status' => $block->hospitable_sync_status,
            'hospitable_sync_error' => $block->hospitable_sync_error,
        ];
    }

    private function hospitableNote(BlockedDate $block): string
    {
        $label = match ($block->reason) {
            'maintenance' => 'Blocked for maintenance',
            'owner' => 'Blocked for owner use',
            default => 'Blocked in Sobi',
        };

        return $block->note ? "{$label}: {$block->note}" : $label;
    }

    private function authorizeStaff(): void
    {
        $user = Auth::user();

        if (! $user || ! $user->hasAnyRole(['owner', 'staff'])) {
            abort(403, 'You do not have access to the calendar.');
        }
    }
}
