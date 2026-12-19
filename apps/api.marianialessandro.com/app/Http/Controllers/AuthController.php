<?php

namespace App\Http\Controllers;

use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * Authenticate an administrator and start a browser session.
     */
    public function login(Request $request)
    {
        return $this->authenticate($request, fn (User $user) => $user->is_admin);
    }

    public function appsLogin(Request $request)
    {
        return $this->authenticate($request, fn (User $user) => $user->is_admin || $user->can_access_capodanno);
    }

    private function authenticate(Request $request, callable $hasAccess)
    {
        $request->merge([
            'email' => Str::lower(trim((string) $request->input('email'))),
        ]);

        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $user = User::where('email', $credentials['email'])->first();

        if (
            ! $user
            || ! Hash::check($credentials['password'], $user->password)
            || ! $hasAccess($user)
        ) {
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json([
            'user' => new UserResource($user),
        ]);
    }

    /**
     * End the current browser session.
     */
    public function logout(Request $request)
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(null, 204);
    }

    /**
     * Return the authenticated user.
     */
    public function appsMe(Request $request)
    {
        $user = $request->user();
        abort_unless($user->is_admin || $user->can_access_capodanno, 403);

        return (new UserResource($user))->additional(['can_access_capodanno' => $user->can_access_capodanno]);
    }

    public function me(Request $request)
    {
        return new UserResource($request->user());
    }
}
