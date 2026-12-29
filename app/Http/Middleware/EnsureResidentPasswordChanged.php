<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

class EnsureResidentPasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }

        $role = $user->role instanceof \BackedEnum ? $user->role->value : $user->role;
        if ($role !== UserRole::Resident->value) {
            return $next($request);
        }

        if (array_key_exists('is_active', $user->getAttributes()) && ! $user->is_active) {
            return $this->returnToLogin($request, 'This account is not enabled for sign-in. Contact your barangay administrator.');
        }

        if (array_key_exists('email_verified_at', $user->getAttributes())) {
            if (! filled($user->email) || str_ends_with(strtolower((string) $user->email), '@system.local')) {
                return $this->returnToLogin($request, 'A verified email address is required before this account can sign in. Contact your barangay administrator.');
            }
            if (! $user->email_verified_at) {
                return $this->returnToLogin($request, 'Verify your email with a one-time sign-in code before using the resident portal.');
            }
        }

        if ($request->session()->get('legacy_password_checked_for') !== $user->id) {
            $request->session()->put('legacy_password_checked_for', $user->id);
            $usesLegacyDefault = $user->usesLegacyResidentPassword()
                || ! $user->password
                || Hash::check('password', $user->password);
            if ($user->exists
                && ! $user->must_change_password
                && $usesLegacyDefault
                && Schema::hasColumn('users', 'must_change_password')) {
                $user->forceFill([
                    'must_change_password' => true,
                    'password_prompt_snoozed_on' => null,
                ])->save();
            }
        }

        if (! $user->must_change_password) {
            return $next($request);
        }

        if ($request->routeIs('password.custom.edit', 'password.custom.store', 'logout', 'session.*')) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'code' => 'password_change_required',
                'message' => 'Change your temporary password before using the resident portal.',
            ], 403);
        }

        return redirect()->route('password.custom.edit');
    }

    private function returnToLogin(Request $request, string $message): Response
    {
        Auth::logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('error', $message);
    }
}
