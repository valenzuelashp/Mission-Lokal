<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SessionSecurity;
use App\Services\WebPushService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class TrustedDeviceController extends Controller
{
    public function index(Request $request, WebPushService $webPush)
    {
        $devices = DB::table('trusted_push_subscriptions')
            ->where('user_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->get(['id', 'device_label', 'created_at', 'last_used_at']);

        return Inertia::render('Auth/TrustedDevices', [
            'devices' => $devices,
            'pushConfigured' => $webPush->configured(),
            'emailAvailable' => filled($request->user()->email),
            'needsPin' => ! $request->user()->session_pin_hash,
        ]);
    }

    public function createPairing(Request $request, WebPushService $webPush)
    {
        abort_unless($webPush->configured(), 503, 'Phone notifications are not configured on this server.');
        $validated = $request->validate(['pin' => ['required', 'string', 'regex:/^\d{6}$/']]);
        $user = $request->user();
        $rateKey = 'trusted-phone-pair:'.$user->id;
        if (RateLimiter::tooManyAttempts($rateKey, 5)) {
            throw ValidationException::withMessages(['pin' => 'Too many attempts. Try again in '.RateLimiter::availableIn($rateKey).' seconds.']);
        }
        RateLimiter::hit($rateKey, 300);
        if (! $user->session_pin_hash || ! Hash::check($validated['pin'], $user->session_pin_hash)) {
            throw ValidationException::withMessages(['pin' => 'The PIN is incorrect or has not been set up.']);
        }
        RateLimiter::clear($rateKey);

        $token = Str::random(64);
        $expiresAt = now()->addMinutes((int) config('push.pairing_minutes', 10));
        DB::table('trusted_device_pairings')->where('user_id', $user->id)->whereNull('consumed_at')->delete();
        DB::table('trusted_device_pairings')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json([
            'url' => route('trusted-device.pair.show', ['token' => $token]),
            'expires_at' => $expiresAt->toIso8601String(),
        ]);
    }

    public function showPairing(string $token, WebPushService $webPush)
    {
        $pairing = $this->pairing($token);
        abort_unless($pairing, 404);

        return Inertia::render('Auth/TrustedPhonePair', [
            'token' => $token,
            'publicKey' => $webPush->configured() ? config('push.public_key') : null,
        ]);
    }

    public function register(Request $request, string $token, WebPushService $webPush)
    {
        abort_unless($webPush->configured(), 503, 'Phone notifications are not configured on this server.');
        $validated = $this->validatedSubscription($request);

        DB::transaction(function () use ($request, $token, $validated) {
            $pairing = DB::table('trusted_device_pairings')
                ->where('token_hash', hash('sha256', $token))
                ->where('expires_at', '>', now())
                ->whereNull('consumed_at')
                ->lockForUpdate()
                ->first();
            abort_unless($pairing, 410, 'This pairing link has expired or was already used.');

            $this->storeSubscription($request, $pairing->user_id, $validated);
            DB::table('trusted_device_pairings')->where('id', $pairing->id)->update([
                'consumed_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return response()->json(['registered' => true]);
    }

    public function registerCurrent(Request $request, WebPushService $webPush, SessionSecurity $sessions)
    {
        abort_unless($webPush->configured(), 503, 'Phone notifications are not configured on this server.');
        $expiresAt = $request->session()->get('trusted_device_enrollment_until');
        abort_unless(is_numeric($expiresAt) && (int) $expiresAt >= now()->timestamp, 403, 'This device enrollment offer has expired.');
        abort_unless($sessions->matches($request, $request->user()), 401, 'Session revoked.');

        $validated = $this->validatedSubscription($request);
        DB::transaction(fn () => $this->storeSubscription($request, $request->user()->id, $validated));
        $request->session()->forget('trusted_device_enrollment_until');

        return response()->json(['registered' => true]);
    }

    public function destroy(Request $request, string $id)
    {
        DB::table('trusted_push_subscriptions')
            ->where('id', $id)
            ->where('user_id', $request->user()->id)
            ->delete();

        return back()->with('success', 'Trusted phone removed.');
    }

    private function pairing(string $token): ?object
    {
        return DB::table('trusted_device_pairings')
            ->where('token_hash', hash('sha256', $token))
            ->where('expires_at', '>', now())
            ->whereNull('consumed_at')
            ->first();
    }

    private function validatedSubscription(Request $request): array
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'string', 'url', 'max:2048'],
            'keys.p256dh' => ['required', 'string', 'max:512'],
            'keys.auth' => ['required', 'string', 'max:256'],
            'contentEncoding' => ['nullable', 'in:aes128gcm,aesgcm'],
            'device_label' => ['nullable', 'string', 'max:100'],
        ]);
        $endpoint = parse_url($validated['endpoint']);
        $host = strtolower($endpoint['host'] ?? '');
        $allowedPushHosts = $host === 'fcm.googleapis.com'
            || $host === 'web.push.apple.com'
            || $host === 'push.services.mozilla.com'
            || str_ends_with($host, '.push.services.mozilla.com')
            || str_ends_with($host, '.notify.windows.com');
        abort_unless(
            ($endpoint['scheme'] ?? null) === 'https'
                && (! isset($endpoint['port']) || $endpoint['port'] === 443)
                && $allowedPushHosts,
            422,
            'This is not a supported secure browser push endpoint.',
        );

        return $validated;
    }

    private function storeSubscription(Request $request, string $userId, array $validated): void
    {
        DB::table('trusted_push_subscriptions')->updateOrInsert(
            ['endpoint_hash' => hash('sha256', $validated['endpoint'])],
            [
                'id' => (string) Str::uuid(),
                'user_id' => $userId,
                'endpoint' => Crypt::encryptString($validated['endpoint']),
                'public_key' => Crypt::encryptString($validated['keys']['p256dh']),
                'auth_token' => Crypt::encryptString($validated['keys']['auth']),
                'content_encoding' => $validated['contentEncoding'] ?? 'aes128gcm',
                'device_label' => $validated['device_label'] ?? 'Trusted phone',
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 2048),
                'last_used_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }
}
