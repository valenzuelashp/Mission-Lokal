<?php

namespace App\Services;

use App\Mail\LoginVerificationMail;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginApprovalService
{
    public function __construct(private WebPushService $webPush) {}

    public function begin(Request $request, User $user): array
    {
        $role = $user->role instanceof \BackedEnum ? $user->role->value : $user->role;
        $requiresEmailVerification = $role === 'resident' && ! $user->email_verified_at;
        $canPush = ! $requiresEmailVerification
            && $this->webPush->configured()
            && $this->webPush->subscriptionsExist($user);
        $canEmail = filled($user->email);
        if (! $canPush && ! $canEmail) {
            throw ValidationException::withMessages([
                'account_id' => 'This account needs a trusted phone or email address before a new browser can sign in. Your current session is unchanged.',
            ]);
        }

        $request->session()->regenerate();
        $id = (string) Str::uuid();
        $sessionNonce = Str::random(64);
        $approvalToken = $canPush ? Str::random(64) : null;
        $agent = mb_substr((string) $request->userAgent(), 0, 2048);
        $browser = $this->browser($agent);
        $device = $this->device($agent);
        $expiresAt = now()->addMinutes((int) config('push.approval_minutes', 10));

        DB::table('login_approvals')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'session_id' => $request->session()->getId(),
            'session_nonce_hash' => hash('sha256', $sessionNonce),
            'approval_token_hash' => $approvalToken ? hash('sha256', $approvalToken) : null,
            'status' => 'pending',
            'ip_address' => $request->ip(),
            'user_agent' => $agent,
            'browser' => $browser,
            'device' => $device,
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $request->session()->put('pending_login_approval_id', $id);
        $request->session()->put('pending_login_approval_nonce', $sessionNonce);

        $sentPush = 0;
        if ($approvalToken) {
            try {
                $sentPush = $this->webPush->send($user, [
                    'title' => 'Approve Mission-Lokal sign-in?',
                    'body' => "A sign-in was requested from {$browser} on {$device}. Tap to review.",
                    'url' => route('login.approval.show', ['token' => $approvalToken], false),
                ]);
            } catch (\Throwable $exception) {
                Log::warning('Trusted-device notification failed; falling back to email verification.', [
                    'approval_id' => $id,
                    'exception' => $exception::class,
                ]);
            }
        }

        if ($sentPush > 0) {
            DB::table('login_approvals')->where('id', $id)->update(['push_sent' => true, 'updated_at' => now()]);
        }

        $emailSent = false;
        if ($sentPush === 0 && $canEmail) {
            $this->sendEmailCode($request);
            $emailSent = true;
        }
        if ($sentPush === 0 && ! $canEmail) {
            DB::table('login_approvals')->where('id', $id)->delete();
            $request->session()->forget('pending_login_approval_id');

            throw ValidationException::withMessages([
                'account_id' => 'The trusted phone could not be reached and this account has no email fallback. Your current session is unchanged.',
            ]);
        }

        return [
            'id' => $id,
            'browser' => $browser,
            'device' => $device,
            'email' => $user->email,
            'push_sent' => $sentPush > 0,
            'email_sent' => $emailSent,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    public function current(Request $request): object
    {
        $id = $request->session()->get('pending_login_approval_id');
        $nonce = $request->session()->get('pending_login_approval_nonce');
        abort_unless(is_string($id) && is_string($nonce), 404);

        $approval = DB::table('login_approvals')
            ->where('id', $id)
            ->where('session_nonce_hash', hash('sha256', $nonce))
            ->first();

        abort_unless($approval, 404);

        return $approval;
    }

    public function details(Request $request): array
    {
        $approval = $this->current($request);
        $user = User::findOrFail($approval->user_id);
        $role = $user->role instanceof \UnitEnum ? $user->role->value : $user->role;

        return [
            'status' => $this->status($request),
            'browser' => $approval->browser,
            'device' => $approval->device,
            'email' => $this->maskedEmail($user->email),
            'emailAvailable' => filled($user->email),
            'emailSent' => $approval->email_code_sent_at !== null,
            'pushSent' => (bool) $approval->push_sent,
            'expiresAt' => $approval->expires_at,
            'loginUrl' => in_array($role, ['admin', 'personnel', 'super_admin'], true) ? route('admin-personnel.login') : route('login'),
        ];
    }

    public function sendEmailCode(Request $request): void
    {
        $approval = $this->current($request);
        $user = User::findOrFail($approval->user_id);
        if (! filled($user->email)) {
            throw ValidationException::withMessages(['code' => 'This account has no email address for verification.']);
        }

        $code = (string) random_int(100000, 999999);
        DB::transaction(function () use ($approval, $code) {
            $current = DB::table('login_approvals')->where('id', $approval->id)->lockForUpdate()->first();
            abort_unless($current && $current->status === 'pending' && Carbon::parse($current->expires_at)->isFuture(), 410);

            if ((int) $current->email_code_sends >= 3
                || ($current->email_code_sent_at && Carbon::parse($current->email_code_sent_at)->addMinute()->isFuture())) {
                throw ValidationException::withMessages(['code' => 'Please wait before requesting another email code.']);
            }

            DB::table('login_approvals')->where('id', $current->id)->update([
                'email_code_hash' => Hash::make($code),
                'email_code_sent_at' => now(),
                'email_code_sends' => (int) $current->email_code_sends + 1,
                'updated_at' => now(),
            ]);
        });

        Mail::to($user->email)->send(new LoginVerificationMail(
            $code,
            $approval->browser ?: 'Unknown browser',
            $approval->device ?: 'Unknown device',
            $approval->ip_address ?: 'Unknown',
        ));
    }

    public function verifyEmailCode(Request $request, string $code): void
    {
        $approval = $this->current($request);
        $valid = DB::transaction(function () use ($approval, $code): bool {
            $current = DB::table('login_approvals')->where('id', $approval->id)->lockForUpdate()->first();
            if (! $current || $current->status !== 'pending' || Carbon::parse($current->expires_at)->isPast()
                || ! $current->email_code_hash || (int) $current->email_code_attempts >= 5) {
                return false;
            }

            DB::table('login_approvals')->where('id', $current->id)->increment('email_code_attempts');
            if (! Hash::check($code, $current->email_code_hash)) {
                return false;
            }

            DB::table('login_approvals')->where('id', $current->id)->update([
                'status' => 'approved',
                'approved_at' => now(),
                'approval_token_hash' => null,
                'updated_at' => now(),
            ]);

            return true;
        });

        if (! $valid) {
            throw ValidationException::withMessages(['code' => 'The code is invalid, expired, or has reached its attempt limit.']);
        }
    }

    public function approvalForToken(string $token): ?object
    {
        return DB::table('login_approvals')
            ->where('approval_token_hash', hash('sha256', $token))
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->first();
    }

    public function decide(string $token, string $decision): bool
    {
        return DB::transaction(function () use ($token, $decision): bool {
            $approval = DB::table('login_approvals')
                ->where('approval_token_hash', hash('sha256', $token))
                ->where('status', 'pending')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if (! $approval) {
                return false;
            }

            DB::table('login_approvals')->where('id', $approval->id)->update([
                'status' => $decision === 'approve' ? 'approved' : 'denied',
                'approved_at' => $decision === 'approve' ? now() : null,
                'approval_token_hash' => null,
                'updated_at' => now(),
            ]);

            return true;
        });
    }

    public function status(Request $request): string
    {
        $approval = $this->current($request);
        if ($approval->status === 'pending' && Carbon::parse($approval->expires_at)->isPast()) {
            DB::table('login_approvals')->where('id', $approval->id)->where('status', 'pending')->update([
                'status' => 'expired',
                'approval_token_hash' => null,
                'updated_at' => now(),
            ]);

            return 'expired';
        }

        return $approval->status;
    }

    private function browser(string $agent): string
    {
        foreach (['Edg/' => 'Edge', 'OPR/' => 'Opera', 'Firefox/' => 'Firefox', 'Chrome/' => 'Chrome', 'Safari/' => 'Safari'] as $needle => $name) {
            if (str_contains($agent, $needle)) {
                return $name;
            }
        }

        return 'Unknown browser';
    }

    private function device(string $agent): string
    {
        foreach (['Android' => 'Android', 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Windows' => 'Windows', 'Macintosh' => 'macOS', 'Linux' => 'Linux'] as $needle => $name) {
            if (str_contains($agent, $needle)) {
                return $name;
            }
        }

        return 'Unknown device';
    }

    private function maskedEmail(?string $email): ?string
    {
        if (! $email) {
            return null;
        }

        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return substr($name, 0, 1).str_repeat('*', max(1, strlen($name) - 1)).'@'.$domain;
    }
}
