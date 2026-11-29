import { Head, router } from '@inertiajs/react';
import axios from 'axios';
import { useState } from 'react';
import { QRCodeSVG } from 'qrcode.react';
import { ArrowLeft, BellRing, Smartphone, Trash2 } from 'lucide-react';
import { Button } from '@/Components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Input } from '@/Components/ui/input';

type TrustedDevice = {
    id: string;
    device_label: string | null;
    created_at: string;
    last_used_at: string | null;
};

type Props = {
    devices: TrustedDevice[];
    pushConfigured: boolean;
    emailAvailable: boolean;
};

export default function TrustedDevices({ devices, pushConfigured, emailAvailable, needsPin }: Props & { needsPin: boolean }) {
    const [pairingUrl, setPairingUrl] = useState('');
    const [pin, setPin] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    const createPairing = async () => {
        setBusy(true);
        setError('');
        try {
            const response = await axios.post('/session/trusted-devices/pair', { pin });
            setPairingUrl(response.data.url);
        } catch (reason) {
            const message = axios.isAxiosError(reason)
                ? reason.response?.data?.errors?.pin?.[0] || 'Could not create a pairing link. Please try again.'
                : 'Could not create a pairing link. Please try again.';
            setError(message);
        } finally {
            setBusy(false);
        }
    };

    return (
        <>
            <Head title="Trusted phone notifications" />
            <main className="mx-auto max-w-2xl space-y-5 px-4 py-8">
                <Button variant="ghost" asChild>
                    <a href="/"><ArrowLeft className="mr-2 h-4 w-4" />Back to Mission-Lokal</a>
                </Button>

                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2"><BellRing className="h-5 w-5" />Trusted phone notifications</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4 text-sm">
                        <p>Pair your phone to receive an operating-system notification when a new browser tries to sign in. Approve only sign-ins you recognize.</p>
                        {!pushConfigured && (
                            <p className="rounded-lg bg-amber-50 p-3 text-amber-900">
                                Phone notifications are not configured on this server yet. The administrator must set up Web Push keys. Email verification will be used until then.
                            </p>
                        )}
                        {!emailAvailable && (
                            <p className="rounded-lg bg-amber-50 p-3 text-amber-900">
                                This account has no email fallback. Add a current email address before relying on phone approval.
                            </p>
                        )}
                        {pushConfigured && (
                            <div className="space-y-3">
                                {needsPin ? (
                                    <p className="rounded-lg bg-amber-50 p-3 text-amber-900">Set up your six-digit session PIN before pairing a phone.</p>
                                ) : (
                                    <>
                                        <label htmlFor="pairing-pin" className="block text-xs font-medium">Confirm with your session PIN</label>
                                        <Input
                                            id="pairing-pin"
                                            type="password"
                                            inputMode="numeric"
                                            autoComplete="one-time-code"
                                            maxLength={6}
                                            value={pin}
                                            onChange={(event) => setPin(event.target.value.replace(/\D/g, '').slice(0, 6))}
                                            placeholder="6-digit PIN"
                                        />
                                        <Button onClick={createPairing} disabled={busy || pin.length !== 6}>
                                            <Smartphone className="mr-2 h-4 w-4" />
                                            {busy ? 'Creating link…' : 'Pair a phone'}
                                        </Button>
                                    </>
                                )}
                            </div>
                        )}
                        {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
                        {pairingUrl && (
                            <div className="space-y-3 rounded-xl border p-4 text-center">
                                <p>Scan this one-time QR code with your phone. It expires in 10 minutes.</p>
                                <div className="flex justify-center"><QRCodeSVG value={pairingUrl} size={220} /></div>
                                <a className="break-all text-xs underline" href={pairingUrl}>{pairingUrl}</a>
                                <p className="text-xs text-muted-foreground">
                                    Keep this code private. On iPhone, notifications require an installed Home Screen web app and an iOS version that supports Web Push.
                                </p>
                            </div>
                        )}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader><CardTitle className="text-base">Paired phones</CardTitle></CardHeader>
                    <CardContent className="space-y-3">
                        {devices.length === 0 && <p className="text-sm text-muted-foreground">No trusted phones are paired.</p>}
                        {devices.map((device) => (
                            <div key={device.id} className="flex items-center justify-between gap-3 rounded-lg border p-3">
                                <div>
                                    <p className="font-medium">{device.device_label || 'Trusted phone'}</p>
                                    <p className="text-xs text-muted-foreground">Paired {new Date(device.created_at).toLocaleString()}</p>
                                </div>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    aria-label={`Remove ${device.device_label || 'trusted phone'}`}
                                    onClick={() => router.delete(`/session/trusted-devices/${device.id}`, { preserveScroll: true })}
                                >
                                    <Trash2 className="h-4 w-4" />
                                </Button>
                            </div>
                        ))}
                    </CardContent>
                </Card>
            </main>
        </>
    );
}
