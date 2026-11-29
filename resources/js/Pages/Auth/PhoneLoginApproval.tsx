import { Head } from '@inertiajs/react';
import axios from 'axios';
import { useState } from 'react';
import { ShieldAlert, ShieldCheck } from 'lucide-react';
import { Button } from '@/Components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';

type Props = {
    token: string;
    browser: string;
    device: string;
    ipAddress: string | null;
    expiresAt: string;
};

export default function PhoneLoginApproval(props: Props) {
    const [status, setStatus] = useState('pending');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    const decide = async (decision: 'approve' | 'deny') => {
        setBusy(true);
        setError('');
        try {
            const response = await axios.post(`/login-approval/${props.token}`, { decision });
            setStatus(response.data.status);
        } catch {
            setError('This request has expired or was already handled.');
        } finally {
            setBusy(false);
        }
    };

    return (
        <>
            <Head title="Review sign-in request" />
            <main className="mx-auto flex min-h-screen max-w-lg items-center px-4 py-10">
                <Card className="w-full">
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2"><ShieldAlert className="h-5 w-5" />New sign-in request</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <p className="text-sm">A browser is trying to sign in to your Mission-Lokal account.</p>
                        <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-2 rounded-lg bg-muted p-3 text-sm">
                            <dt className="font-medium">Browser</dt><dd>{props.browser}</dd>
                            <dt className="font-medium">Device</dt><dd>{props.device}</dd>
                            <dt className="font-medium">IP address</dt><dd>{props.ipAddress || 'Unknown'}</dd>
                            <dt className="font-medium">Expires</dt><dd>{new Date(props.expiresAt).toLocaleTimeString()}</dd>
                        </dl>
                        {status === 'pending' ? (
                            <div className="grid grid-cols-2 gap-3">
                                <Button variant="outline" disabled={busy} onClick={() => decide('deny')}>Deny</Button>
                                <Button disabled={busy} onClick={() => decide('approve')}><ShieldCheck className="mr-2 h-4 w-4" />Approve</Button>
                            </div>
                        ) : (
                            <p role="status" className="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-900">
                                {status === 'approved' ? 'Approved. The new browser can now finish signing in.' : 'Denied. Your existing session remains active.'}
                            </p>
                        )}
                        {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
                        <p className="text-xs text-muted-foreground">Only approve this request if you just tried to sign in. Your current session stays active until approval.</p>
                    </CardContent>
                </Card>
            </main>
        </>
    );
}
