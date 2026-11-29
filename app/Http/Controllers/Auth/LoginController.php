<?php

namespace App\Http\Controllers\Auth;

use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\LocalIdentifier;
use App\Services\LoginApprovalService;
use App\Services\SessionSecurity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LoginController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'account_id' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        // Resolve Account ID strictly
        $resolvedId = LocalIdentifier::resolveAccountId($credentials['account_id']);

        $user = User::where('account_id', $resolvedId)->first();
        if (! $user || ! $user->password || ! Hash::check($credentials['password'], $user->password)) {
            throw ValidationException::withMessages([
                'account_id' => 'Invalid Account ID or password.',
            ]);
        }

        $role = $user->role instanceof \UnitEnum ? $user->role->value : $user->role;

        // Block staff from resident portal
        if ($role === 'admin' || $role === 'personnel' || $role === 'super_admin' || $role === UserRole::Admin || $role === UserRole::Personnel || $role === UserRole::SuperAdmin) {
            throw ValidationException::withMessages([
                'account_id' => 'Staff and administrative accounts must log in through the admin & personnel portal.',
            ]);
        }

        if ($user->isSuspended()) {
            throw ValidationException::withMessages([
                'account_id' => 'This account is suspended. Contact your barangay administrator.',
            ]);
        }

        if ($user->active_session_token) {
            app(LoginApprovalService::class)->begin($request, $user);

            return redirect()->route('login.confirmation');
        }

        app(SessionSecurity::class)->activate($request, $user);

        $request->session()->forget('password_prompt_dismissed');

        return redirect($this->homeFor($user));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $roleValue = null;
        if ($user) {
            $role = $user->role;
            $roleValue = $role instanceof \UnitEnum ? $role->value : $role;
        }

        $normalizedRole = strtolower(is_string($roleValue) ? $roleValue : '');

        if ($user) {
            DB::transaction(function () use ($request, $user) {
                $current = User::whereKey($user->id)->lockForUpdate()->first();
                if ($current && app(SessionSecurity::class)->matches($request, $current)) {
                    $current->forceFill(['active_session_token' => null, 'session_locked_at' => null, 'session_away_at' => null, 'remember_token' => null])->save();
                }
            });
        }
        Auth::logoutCurrentDevice();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if (in_array($normalizedRole, ['admin', 'personnel', 'super_admin', 'superadmin'])) {
            return redirect()->route('admin-personnel.login');
        }

        return redirect()->route('login');
    }

    private function homeFor($user): string
    {
        $user->loadMissing('residentProfile');
        $status = $user->residentProfile?->verification_status;
        $statusValue = $status instanceof VerificationStatus ? $status->value : ($status ?? 'unverified');

        if ($statusValue !== VerificationStatus::Approved->value) {
            return route('verification.waiting');
        }

        return route('feed');
    }
}
