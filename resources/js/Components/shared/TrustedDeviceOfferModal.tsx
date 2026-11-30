import axios from 'axios';
import { useState } from 'react';
import { BellRing, Smartphone } from 'lucide-react';
import { subscribeToPush } from '@/Lib/trustedDevicePush';
import { Button } from '@/Components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';

type Props = {
    publicKey: string;
    onComplete: () => void;
    onSkip: () => void;
};

export default function TrustedDeviceOfferModal({ publicKey, onComplete, onSkip }: Props) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    const enableNotifications = async () => {
        setBusy(true);
        setError('');
        try {
            const subscription = await subscribeToPush(publicKey);
            await axios.post('/session/trusted-devices/current', {
                ...subscription.toJSON(),
                device_label: 'This device',
            });
            onComplete();
        } catch (reason) {
            const responseMessage = axios.isAxiosError<{ message?: string; errors?: Record<string, string[]> }>(reason)
                ? reason.response?.data?.errors?.endpoint?.[0] || reason.response?.data?.message
                : null;
            setError(responseMessage || (reason instanceof Error ? reason.message : 'Could not enable notifications. Please try again.'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <div className="fixed inset-0 z-[100001] flex items-center justify-center bg-slate-950/50 p-4" role="presentation">
            <Card className="w-full max-w-md" role="dialog" aria-modal="true" aria-labelledby="trusted-device-offer-title">
                <CardHeader>
                    <CardTitle id="trusted-device-offer-title" className="flex items-center gap-2">
                        <BellRing className="h-5 w-5" />
                        Trust this device?
                    </CardTitle>
                </CardHeader>
                <CardContent className="space-y-4">
                    <p className="text-sm text-muted-foreground">
                        This device can receive sign-in approval notifications. Your existing trusted devices will stay paired.
                    </p>
                    {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
                    <div className="flex flex-col gap-2 sm:flex-row">
                        <Button type="button" className="flex-1" disabled={busy} onClick={enableNotifications}>
                            <Smartphone className="mr-2 h-4 w-4" />
                            {busy ? 'Enabling…' : 'Enable notifications'}
                        </Button>
                        <Button type="button" variant="outline" className="flex-1" disabled={busy} onClick={onSkip}>
                            Not now
                        </Button>
                    </div>
                </CardContent>
            </Card>
        </div>
    );
}
