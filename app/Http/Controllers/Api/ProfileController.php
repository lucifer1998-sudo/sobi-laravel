<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;

/**
 * The signed-in user's own profile: name, email, phone and photo. Fortify's
 * own update action does the name, email and phone, so changing the email
 * still asks for it to be verified again. The photo is handled here because
 * Fortify's route only takes JSON.
 */
class ProfileController extends Controller
{
    public function update(Request $request, UpdatesUserProfileInformation $updater): JsonResponse
    {
        $user = $request->user();

        $request->validate([
            'avatar' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
            'remove_avatar' => ['nullable', 'boolean'],
        ]);

        $previousEmail = $user->email;
        $updater->update($user, $request->only(['name', 'email', 'phone']));

        if ($request->hasFile('avatar')) {
            $file = $request->file('avatar');
            $path = $file->storeAs('users/avatars', Str::uuid().'.'.$file->getClientOriginalExtension(), 'public');
            $user->forceFill(['avatar_url' => Storage::url($path)])->save();
        } elseif ($request->boolean('remove_avatar')) {
            $user->forceFill(['avatar_url' => null])->save();
        }

        return response()->json([
            'user' => $user->fresh()->load('roles'),
            // A new email has to be verified before the account works again.
            'email_changed' => $user->email !== $previousEmail,
        ]);
    }
}
