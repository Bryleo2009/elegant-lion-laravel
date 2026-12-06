<?php

namespace App\Http\Controllers;

use App\Services\StaffAccess;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class StaffLoginController
{
    public function loginPage(Request $request, StaffAccess $access): Response
    {
        $role = $access->role($request);
        return ($role ? redirect($access->destination($role)) : response()->view('app'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function adminPage(Request $request, StaffAccess $access): Response
    {
        return $this->panel($request, $access, 'admin');
    }

    public function barberPage(Request $request, StaffAccess $access): Response
    {
        return $this->panel($request, $access, 'barber');
    }

    private function panel(Request $request, StaffAccess $access, string $expected): Response
    {
        $role = $access->role($request);
        return ($role === $expected ? response()->view('app') : redirect($access->destination($role)))
            ->header('Cache-Control', 'private, no-store');
    }

    public function login(Request $request, StaffAccess $access): JsonResponse
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }
        $credentials = $request->validate([
            'email' => ['required', 'email', 'max:191'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        // One credential check; the server, not the form, decides which guard is allowed.
        $provider = Auth::guard('web')->getProvider();
        $user = (new Timebox)->call(function ($timebox) use ($provider, $credentials) {
            $candidate = $provider->retrieveByCredentials($credentials);
            return $candidate && $provider->validateCredentials($candidate, $credentials)
                ? $candidate : null;
        }, 200000);
        $role = $user && $user->is_admin ? 'admin'
            : ($user && $access->canAccessBarber($user) ? 'barber' : null);

        if (! $role) {
            throw ValidationException::withMessages(['email' => 'Credenciales incorrectas o acceso deshabilitado.']);
        }

        // Do not leave an administrative session active when another staff member signs in.
        Auth::guard('web')->logout();
        Auth::guard('barber')->logout();
        $request->session()->forget('barber_access_version');
        $provider->rehashPasswordIfRequired($user, $credentials);

        Auth::guard($role === 'admin' ? 'web' : 'barber')->login($user);
        if ($role === 'barber') {
            $request->session()->put('barber_access_version', $user->barber_access_version);
        }
        $request->session()->regenerate(true);

        return response()->json([
            'role' => $role,
            'redirect' => $access->destination($role),
            'csrf_token' => csrf_token(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        Auth::guard('barber')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return response()->json(['ok' => true, 'redirect' => '/login', 'csrf_token' => csrf_token()])
            ->header('Cache-Control', 'private, no-store');
    }
}
