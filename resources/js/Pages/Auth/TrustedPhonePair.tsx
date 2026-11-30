import { Head } from '@inertiajs/react';
import axios from 'axios';
import { useState } from 'react';
import { BellRing } from 'lucide-react';
import { Button } from '@/Components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';

type Props = {
    token: string;
    publicKey: string | null;
};

function decodeVapidKey(value: string): Uint8Array<ArrayBuffer> {
    const padding = '='.repeat((4 - value.length % 4) % 4);
    const base64 = (value + padding).replace(/-/g, '+').replace(/_/g, '/');

    return Uint8Array.from(window.atob(base64), (character) => character.charCodeAt(0));
}

export default function TrustedPhonePair({ token, publicKey }: Props) {
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');
    const [error, setError] = useState('');

    const registerPhone = async () => {
        setBusy(true);
        setMessage('');
        setError('');
        try {
            if (!publicKey || !('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
                throw new Error('This browser cannot receive web push notifications. Open this pairing link in a supported browser or installed web app.');
            }
            const permission = await Notification.requestPermission();
            if (permission !== 'granted') {
                throw new Error('Notification permission was not granted. Enable notifications in your browser settings and try again.');
            }

            const registration = await navigator.serviceWorker.register('/sw.js', { scope: '/' });
            const ready = await navigator.serviceWorker.ready;
            const subscription = await ready.pushManager.getSubscription()
                ?? await registration.pushManager.subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: decodeVapidKey(publicKey),
                });
            await axios.post(`/trusted-device/pair/${token}`, {
                ...subscription.toJSON(),
                device_label: 'Trusted phone',
            });
            setMessage('This phone is paired. Sign-in approval notifications are enabled.');
        } catch (reason) {
            setError(reason instanceof Error ? reason.message : 'Phone pairing failed. Please try again.');
        } finally {
            setBusy(false);
        }
    };

    return (
        <>
            <Head title="Pair trusted phone" />
            <main className="mx-auto flex min-h-screen max-w-lg items-center px-4 py-10">
                <Card className="w-full">
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2"><BellRing className="h-5 w-5" />Pair this phone</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <p className="text-sm text-muted-foreground">Allow notifications so this phone can approve or deny sign-in attempts to your Mission-Lokal account.</p>
                        {!publicKey && <p role="alert" className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">Web Push is not configured on this server yet.</p>}
                        <Button className="w-full" disabled={busy || !publicKey} onClick={registerPhone}>
                            {busy ? 'Pairing…' : 'Enable phone notifications'}
                        </Button>
                        {message && <p role="status" className="text-sm text-emerald-700">{message}</p>}
                        {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
                        <p className="text-xs text-muted-foreground">For iPhone, open this page from the installed Home Screen web app. Pairing links expire after 10 minutes and can be used once.</p>
                    </CardContent>
                </Card>
            </main>
        </>
    );
}
