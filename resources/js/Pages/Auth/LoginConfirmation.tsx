import { Head, router } from '@inertiajs/react';
import axios from 'axios';
import { FormEvent, useEffect, useRef, useState } from 'react';
import { BellRing, MailCheck, ShieldCheck } from 'lucide-react';
import OtpInput from '@/Components/shared/OtpInput';
import { Button } from '@/Components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';

type Props = {
    status: string;
    browser: string;
    device: string;
    email: string | null;
    emailAvailable: boolean;
    emailSent: boolean;
    pushSent: boolean;
    expiresAt: string;
    loginUrl: string;
};

export default function LoginConfirmation(props: Props) {
    const [status, setStatus] = useState(props.status);
    const [code, setCode] = useState('');
    const [emailSent, setEmailSent] = useState(props.emailSent);
    const [emailNotice, setEmailNotice] = useState('');
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);
    const completing = useRef(false);

    useEffect(() => {
        const check = async () => {
            try {
                const response = await axios.get('/login/confirmation/status');
                setStatus(response.data.status);
            } catch {
                setError('Could not check approval status. Refresh this page to try again.');
            }
        };
        void check();
        const timer = window.setInterval(() => void check(), 2500);

        return () => window.clearInterval(timer);
    }, []);

    useEffect(() => {
        if (status === 'approved' && !completing.current) {
            completing.current = true;
            router.post('/login/confirmation/complete', {}, {
                onError: () => {
                    completing.current = false;
                    setError('The approval could not be completed. Please try signing in again.');
                },
            });
        }
    }, [status]);

    const sendEmailCode = async () => {
        setBusy(true);
        setError('');
        setEmailNotice('');
        try {
            await axios.post('/login/confirmation/email-code');
            setEmailSent(true);
            setCode('');
            setEmailNotice('A new code was sent. Any previously sent code is no longer valid.');
        } catch (reason) {
            const message = axios.isAxiosError<{ errors?: { code?: string[] }; message?: string }>(reason)
                ? reason.response?.data?.errors?.code?.[0] || reason.response?.data?.message || 'Could not send the email code. Please try again.'
                : 'Could not send the email code. Please try again.';
            setError(message);
        } finally {
            setBusy(false);
        }
    };

    const verifyEmailCode = async (event: FormEvent) => {
        event.preventDefault();
        setBusy(true);
        setError('');
        try {
            await axios.post('/login/confirmation/verify-email', { code });
            setStatus('approved');
        } catch (reason) {
            const message = axios.isAxiosError<{ errors?: { code?: string[] } }>(reason)
                ? reason.response?.data?.errors?.code?.[0] || 'The code is invalid or expired.'
                : 'The code is invalid or expired.';
            setError(message);
        } finally {
            setBusy(false);
        }
    };

    return (
        <>
            <Head title="Confirm sign-in" />
            <main className="mx-auto flex min-h-screen max-w-lg items-center px-4 py-10">
                <Card className="w-full">
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2"><ShieldCheck className="h-5 w-5" />Confirm this sign-in</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <p className="text-sm">A new sign-in was requested from <strong>{props.browser}</strong> on <strong>{props.device}</strong>.</p>
                        {props.pushSent && <p className="rounded-lg bg-sky-50 p-3 text-sm text-sky-900"><BellRing className="mr-2 inline h-4 w-4" />Check your trusted phone and approve this request. This browser will not take over until you approve.</p>}
                        {emailSent && <p className="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-900"><MailCheck className="mr-2 inline h-4 w-4" />A code was sent to {props.email || 'your account email'}.</p>}
                        {emailNotice && <p role="status" className="text-sm text-emerald-700">{emailNotice}</p>}
                        {props.emailAvailable && !emailSent && (
                            <Button type="button" variant="outline" disabled={busy} onClick={sendEmailCode}>
                                Send a code to {props.email || 'your email'}
                            </Button>
                        )}
                        {emailSent && (
                            <form onSubmit={verifyEmailCode} className="space-y-3">
                                <OtpInput value={code} onChange={setCode} label="6-digit email code" />
                                <Button className="w-full" type="submit" disabled={busy || code.length !== 6}>
                                    {busy ? 'Verifying…' : 'Verify code'}
                                </Button>
                                {props.emailAvailable && status === 'pending' && (
                                    <Button className="w-full" type="button" variant="outline" disabled={busy} onClick={sendEmailCode}>
                                        Resend code
                                    </Button>
                                )}
                            </form>
                        )}
                        {status === 'denied' && <p role="alert" className="text-sm text-destructive">The request was denied. Your current session remains active.</p>}
                        {status === 'expired' && <p role="alert" className="text-sm text-destructive">This sign-in request expired. Start again.</p>}
                        {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
                        <p className="text-xs text-muted-foreground">The request expires at {new Date(props.expiresAt).toLocaleTimeString()}. If you did not start it, deny it on your phone. Your current browser remains signed in unless this request is approved.</p>
                        <a className="block text-center text-sm underline" href={props.loginUrl}>Cancel and return to sign in</a>
                    </CardContent>
                </Card>
            </main>
        </>
    );
}
