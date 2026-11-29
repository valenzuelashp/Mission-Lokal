<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

class WebPushService
{
    public function configured(): bool
    {
        return filled(config('push.public_key'))
            && filled(config('push.private_key'))
            && filled(config('push.subject'));
    }

    public function subscriptionsExist(User $user): bool
    {
        return DB::table('trusted_push_subscriptions')->where('user_id', $user->id)->exists();
    }

    public function send(User $user, array $payload): int
    {
        if (! $this->configured()) {
            return 0;
        }

        $subscriptions = DB::table('trusted_push_subscriptions')->where('user_id', $user->id)->get();
        if ($subscriptions->isEmpty()) {
            return 0;
        }

        $webPush = new WebPush([
            'VAPID' => [
                'subject' => config('push.subject'),
                'publicKey' => config('push.public_key'),
                'privateKey' => config('push.private_key'),
            ],
        ], ['TTL' => 600, 'urgency' => 'high'], 8, ['allow_redirects' => false, 'connect_timeout' => 3]);

        $sent = 0;
        foreach ($subscriptions as $row) {
            $subscription = Subscription::create([
                'endpoint' => Crypt::decryptString($row->endpoint),
                'publicKey' => Crypt::decryptString($row->public_key),
                'authToken' => Crypt::decryptString($row->auth_token),
                'contentEncoding' => $row->content_encoding,
            ]);
            $report = $webPush->sendOneNotification(
                $subscription,
                json_encode($payload, JSON_THROW_ON_ERROR),
            );

            if ($report->isSubscriptionExpired()) {
                DB::table('trusted_push_subscriptions')->where('id', $row->id)->delete();

                continue;
            }

            if ($report->isSuccess()) {
                DB::table('trusted_push_subscriptions')->where('id', $row->id)->update(['last_used_at' => now()]);
                $sent++;

                continue;
            }

            Log::warning('A trusted-device push notification could not be delivered.', [
                'subscription_id' => $row->id,
                'reason' => $report->getReason(),
            ]);
        }

        return $sent;
    }
}
