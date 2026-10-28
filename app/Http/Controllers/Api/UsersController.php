<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\PasswordLinkMail;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UsersController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $users = User::with('roles');

        if ($request->has('search') && ! empty($request->search)) {
            $searchTerm = $request->search;
            $users->where(function ($query) use ($searchTerm) {
                $query->where('name', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('email', 'LIKE', "%{$searchTerm}%")
                    ->orWhere('phone', 'LIKE', "%{$searchTerm}%");
            });
        }

        if ($request->has('sort_by') && $request->has('sort_order')) {
            $sortBy = $request->sort_by;
            $sortOrder = $request->sort_order;

            $sortOrder = in_array($sortOrder, ['asc', 'desc']) ? $sortOrder : 'asc';

            switch ($sortBy) {
                case 'name':
                case 'email':
                case 'phone':
                case 'created_at':
                    $users->orderBy($sortBy, $sortOrder);
                    break;
                default:
                    $users->orderBy('created_at', 'desc');
                    break;
            }
        } else {
            $users->orderBy('created_at', 'desc');
        }

        $perPage = $request->get('per_page', env('PAGINATION_LIMIT', 10));
        $perPage = min($perPage, 100);

        $users = $users->paginate($perPage);
        sleep(1);

        return response()->json($users);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:30', Rule::unique('users', 'phone')],
            // Usually left out: the welcome email lets them choose their own.
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
            'roles' => ['sometimes', 'array'],
            'roles.*' => ['string', 'exists:roles,name'],
            'avatar' => ['nullable', 'image', 'mimes:jpeg,jpg,png,gif,webp', 'max:5120'], // 5MB max
        ]);

        $requestedRoles = $validated['roles'] ?? [];
        if (array_diff($requestedRoles, ['user']) !== []) {
            $this->ensureOwner('Only an owner can give someone a role.');
        }

        $user = DB::transaction(function () use ($validated, $request) {
            $user = new User;
            $user->name = $validated['name'];
            $user->email = $validated['email'];
            $user->phone = $validated['phone'] ?? null;
            $user->password = Hash::make($validated['password'] ?? Str::random(40));
            // Staff typed the address in, so there is nothing for the person to confirm.
            $user->email_verified_at = now();

            // Handle avatar upload
            if ($request->hasFile('avatar')) {
                $file = $request->file('avatar');
                $filename = Str::uuid().'.'.$file->getClientOriginalExtension();
                $path = $file->storeAs('users/avatars', $filename, 'public');
                $user->avatar_url = Storage::url($path);
            }

            $user->save();

            // Optional: assign/sync roles if provided as role IDs
            if (! empty($validated['roles'])) {
                $user->syncRoles($validated['roles']);
            }

            return $user;
        });

        $this->sendWelcomeEmail($user);

        return response()->json($user->load('roles'), 201);
    }

    /**
     * Sends the welcome email again with a fresh set-password link, e.g. when
     * the first one expired. The old link stops working.
     */
    public function resendWelcome(string $id)
    {
        $user = User::findOrFail($id);
        $this->sendWelcomeEmail($user);

        return response()->json(['message' => "We emailed {$user->email} a new link to set their password."]);
    }

    private function sendWelcomeEmail(User $user): void
    {
        $token = Password::broker('welcome')->createToken($user);
        Mail::to($user->email)->queue(new PasswordLinkMail($user, $token, PasswordLinkMail::WELCOME));
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $user = User::find($id)->load('roles');

        return response()->json($user);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        $user = User::find($id)->load('roles');

        return response()->json($user);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $user = User::findOrFail($id);

        if ($user->hasRole('owner')) {
            $this->ensureOwner("Only an owner can change an owner's account.");
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30', Rule::unique('users', 'phone')->ignore($user->id)],
            'password' => ['sometimes', 'nullable', 'string', 'min:8', 'confirmed'], // if provided, expects password_confirmation
            'roles' => ['sometimes', 'array'],
            'roles.*' => ['string', 'exists:roles,name'],
            'avatar' => ['nullable', 'image', 'mimes:jpeg,jpg,png,gif,webp', 'max:5120'], // 5MB max
        ]);

        // The form sends the user's roles on every save, changed or not, so
        // only an actual change needs an owner.
        $rolesChanged = false;
        if (array_key_exists('roles', $validated)) {
            $requestedRoles = collect($validated['roles'])->sort()->values()->all();
            $currentRoles = $user->getRoleNames()->sort()->values()->all();
            $rolesChanged = $requestedRoles !== $currentRoles;
        }

        if ($rolesChanged) {
            $this->ensureOwner("Only an owner can change someone's roles.");

            if ($user->hasRole('owner') && ! in_array('owner', $validated['roles'], true)) {
                $this->ensureNotLastOwner($user);
            }
        }

        return DB::transaction(function () use ($validated, $request, $user, $rolesChanged) {
            if (array_key_exists('name', $validated)) {
                $user->name = $validated['name'];
            }
            if (array_key_exists('email', $validated)) {
                $user->email = $validated['email'];
            }
            if (array_key_exists('phone', $validated)) {
                $user->phone = $validated['phone'];
            }
            if (! empty($validated['password'])) {
                $user->password = Hash::make($validated['password']);
            }

            // Handle avatar upload
            if ($request->hasFile('avatar')) {
                // Delete old avatar if exists
                if ($user->avatar_url) {
                    // avatar_url is stored as relative path like '/storage/users/avatars/filename.jpg'
                    $oldPath = str_replace('/storage/', '', $user->avatar_url);
                    if ($oldPath) {
                        Storage::disk('public')->delete($oldPath);
                    }
                }

                $file = $request->file('avatar');
                $filename = Str::uuid().'.'.$file->getClientOriginalExtension();
                $path = $file->storeAs('users/avatars', $filename, 'public');
                $user->avatar_url = Storage::url($path);
            }

            $user->save();

            if ($rolesChanged) {
                $user->syncRoles($validated['roles']);
            }

            return response()->json($user->load('roles'));
        });
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $user = User::findOrFail($id);

        if ($user->id === Auth::id()) {
            abort(422, 'You cannot delete your own account here.');
        }

        if ($user->hasRole('owner')) {
            $this->ensureOwner('Only an owner can delete an owner.');
            $this->ensureNotLastOwner($user);
        }

        try {
            $user->delete();

            return response()->json(['message' => 'User deleted successfully.'], 200);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Failed to delete user.', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * Granting roles decides who reaches the backoffice, so it is kept to
     * owners. Staff manage ordinary accounts.
     */
    private function ensureOwner(string $message): void
    {
        if (! Auth::user()?->hasRole('owner')) {
            abort(403, $message);
        }
    }

    /**
     * Someone always has to be able to grant roles.
     */
    private function ensureNotLastOwner(User $user): void
    {
        if (User::role('owner')->whereKeyNot($user->id)->doesntExist()) {
            abort(422, 'This is the only owner. Make someone else an owner first.');
        }
    }

    /**
     * Get logged in user information
     *
     * @return void
     */
    public function getAuthUser()
    {
        return response()->json(Auth::user()->load('roles'));
    }

    public function getHostsList()
    {
        $agents = User::role('host')->select('*')->get();

        return response()->json($agents);
    }
}
