<?php

namespace App\Http\Controllers\Auth;

use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\LoginApprovalService;
use App\Services\SessionSecurity;
use App\Services\WebPushService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class LoginApprovalController extends Controller
{
    public function show(Request $request, LoginApprovalService $approvals)
    {
        return Inertia::render('Auth/LoginConfirmation', $approvals->details($request));
    }

    public function status(Request $request, LoginApprovalService $approvals)
    {
        return response()->json(['status' => $approvals->status($request)])->header('Cache-Control', 'no-store');
    }

    public function sendEmailCode(Request $request, LoginApprovalService $approvals)
    {
        $approvals->sendEmailCode($request);

        return response()->json(['sent' => true])->header('Cache-Control', 'no-store');
    }

    public function verifyEmailCode(Request $request, LoginApprovalService $approvals)
    {
        $validated = $request->validate(['code' => ['required', 'string', 'regex:/^\d{6}$/']]);
        $approvals->verifyEmailCode($request, $validated['code']);

        return response()->json(['verified' => true])->header('Cache-Control', 'no-store');
    }

    public function complete(Request $request, LoginApprovalService $approvals, SessionSecurity $sessions, WebPushService $webPush)
    {
        if ($approvals->status($request) !== 'approved') {
            throw ValidationException::withMessages(['code' => 'Approve this sign-in on your trusted phone or with the email code first.']);
        }

        $approval = $approvals->current($request);
        $user = DB::transaction(function () use ($request, $approval, $sessions) {
            $current = DB::table('login_approvals')->where('id', $approval->id)->lockForUpdate()->first();
            $nonce = $request->session()->get('pending_login_approval_nonce');
            abort_unless($current && $current->status === 'approved'
                && is_string($nonce)
                && hash_equals($current->session_nonce_hash, hash('sha256', $nonce))
                && now()->lessThanOrEqualTo(\Carbon\Carbon::parse($current->expires_at)), 410);

            $user = User::query()->lockForUpdate()->findOrFail($current->user_id);
            if ($user->isSuspended()) {
                DB::table('login_approvals')->where('id', $current->id)->update([
                    'status' => 'denied',
                    'approval_token_hash' => null,
                    'updated_at' => now(),
                ]);

                return null;
            }

            $role = $user->role instanceof \UnitEnum ? $user->role->value : $user->role;
            if ($role === 'resident' && ! $user->email_verified_at) {
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            $sessions->activate($request, $user, lockForPin: true);
            DB::table('login_approvals')->where('id', $current->id)->update([
                'status' => 'consumed',
                'updated_at' => now(),
            ]);

            return $user;
        });

        if (! $user) {
            throw ValidationException::withMessages([
                'code' => 'This account is suspended. Contact your barangay administrator.',
            ]);
        }

        $request->session()->forget(['pending_login_approval_id', 'pending_login_approval_nonce']);
        if ($webPush->configured()) {
            $request->session()->put('trusted_device_prompt_pending_until', now()->addMinutes(10)->timestamp);
        }

        return redirect($this->homeFor($user));
    }

    public function showPhoneApproval(string $token, LoginApprovalService $approvals)
    {
        $approval = $approvals->approvalForToken($token);
        abort_unless($approval, 410, 'This sign-in request has expired or was already handled.');

        return Inertia::render('Auth/PhoneLoginApproval', [
            'token' => $token,
            'browser' => $approval->browser,
            'device' => $approval->device,
            'ipAddress' => $approval->ip_address,
            'expiresAt' => $approval->expires_at,
        ]);
    }

    public function decidePhoneApproval(Request $request, string $token, LoginApprovalService $approvals)
    {
        $validated = $request->validate(['decision' => ['required', 'in:approve,deny']]);
        abort_unless($approvals->decide($token, $validated['decision']), 410, 'This sign-in request has expired or was already handled.');

        return response()->json(['status' => $validated['decision'] === 'approve' ? 'approved' : 'denied']);
    }

    private function homeFor(User $user): string
    {
        $role = $user->role instanceof \UnitEnum ? $user->role->value : $user->role;
        if ($role === 'super_admin') {
            return route('super_admin.barangays.index');
        }
        if ($role === 'admin') {
            return route('admin.dashboard');
        }
        if ($role === 'personnel') {
            return route('personnel.missions.index');
        }

        $user->loadMissing('residentProfile');
        $status = $user->residentProfile?->verification_status;
        $statusValue = $status instanceof VerificationStatus ? $status->value : ($status ?? 'unverified');

        return $statusValue === VerificationStatus::Approved->value ? route('feed') : route('verification.waiting');
    }
}
