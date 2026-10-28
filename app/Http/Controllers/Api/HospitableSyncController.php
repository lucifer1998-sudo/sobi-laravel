<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Property;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;

class HospitableSyncController extends Controller
{
    /**
     * The admin "Sync from Hospitable" button. Imports properties Sobi doesn't
     * have yet (hidden) and flags ones Hospitable no longer has. Listings Sobi
     * already has are never overwritten. Read only towards Hospitable.
     */
    public function properties(): JsonResponse
    {
        $user = Auth::user();

        if (! $user || ! $user->hasAnyRole(['owner', 'staff'])) {
            abort(403, 'You do not have access to the Hospitable sync.');
        }

        $before = Property::pluck('hospitable_status', 'id');

        $exitCode = Artisan::call('hospitable:sync-properties', ['--all' => true]);

        $after = Property::pluck('hospitable_status', 'id');
        $created = $after->keys()->diff($before->keys())->count();
        $removed = 0;
        foreach ($after as $id => $status) {
            if ($status === 'removed' && ($before[$id] ?? null) !== 'removed') {
                $removed++;
            }
        }

        if ($exitCode !== 0) {
            return response()->json([
                'message' => 'Hospitable did not answer, or some properties could not be imported. Try again in a minute.',
                'created' => $created,
                'removed' => $removed,
            ], 502);
        }

        return response()->json(['created' => $created, 'removed' => $removed]);
    }
}
