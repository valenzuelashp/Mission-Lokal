<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EnsureResidentIsNotSuspended
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (! $user || ! $user->isSuspended()) {
            return $next($request);
        }

        $role = $user->role instanceof \UnitEnum ? $user->role->value : $user->role;
        if ($role !== UserRole::Resident->value) {
            return $next($request);
        }

        Auth::logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json([
                'code' => 'account_suspended',
                'message' => 'This account is suspended. Contact your barangay administrator.',
            ], 403);
        }

        return redirect()->route('login')->with('error', 'This account is suspended. Contact your barangay administrator.');
    }
}
