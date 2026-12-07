<?php

namespace App\Services;

use App\Models\Barber;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class StaffAccess
{
    public function canAccessBarber(User $user): bool
    {
        return ! $user->is_admin && $user->barber_id && $user->barber_access_enabled
            && Barber::whereKey($user->barber_id)->where('active', true)->exists();
    }

    public function barberAccount(Request $request): ?User
    {
        $user = Auth::guard('barber')->user();
        return $user && $this->canAccessBarber($user)
            && $request->session()->get('barber_access_version') === $user->barber_access_version
            ? $user : null;
    }

    public function role(Request $request): ?string
    {
        if (Auth::guard('web')->user()?->is_admin) return 'admin';
        return $this->barberAccount($request) ? 'barber' : null;
    }

    public function destination(?string $role): string
    {
        return match ($role) {
            'admin' => '/admin',
            'barber' => '/barbero',
            default => '/login',
        };
    }
}
