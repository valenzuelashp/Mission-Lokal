import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { FormEvent } from 'react';
import { Button } from '@/Components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/ui/card';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';

interface Props {
    concernId: string;
}

interface PageProps {
    flash?: { success?: string; error?: string };
}

export default function ReportAppeal({ concernId }: Props) {
    const { flash } = usePage<PageProps>().props;
    const { data, setData, post, processing, errors } = useForm({
        account_id: '',
        concern_id: concernId,
        contact: '',
        reason: '',
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        post('/report-appeal');
    };

    return (
        <>
            <Head title="Appeal a False/Spam Decision" />
            <main className="flex min-h-screen items-center justify-center bg-slate-50 px-4 py-8">
                <Card className="w-full max-w-xl">
                    <CardHeader>
                        <CardTitle>Appeal a false/spam decision</CardTitle>
                        <CardDescription>
                            Provide the report reference and the registered email or mobile number on the account.
                            An administrator will review your appeal. This form does not reveal whether an account or
                            report reference exists.
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        {flash?.success && (
                            <p role="status" className="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-900">
                                {flash.success}
                            </p>
                        )}
                        {flash?.error && (
                            <p role="alert" className="mb-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-900">
                                {flash.error}
                            </p>
                        )}
                        <form onSubmit={submit} className="space-y-4">
                            <div className="space-y-2">
                                <Label htmlFor="appeal-account-id">Resident account ID</Label>
                                <Input id="appeal-account-id" autoComplete="username" value={data.account_id} onChange={(event) => setData('account_id', event.target.value)} required maxLength={64} />
                                {errors.account_id && <p role="alert" className="text-sm text-red-700">{errors.account_id}</p>}
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="appeal-concern-id">Concern reference</Label>
                                <Input id="appeal-concern-id" value={data.concern_id} onChange={(event) => setData('concern_id', event.target.value)} required maxLength={36} />
                                {errors.concern_id && <p role="alert" className="text-sm text-red-700">{errors.concern_id}</p>}
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="appeal-contact">Registered email or mobile number</Label>
                                <Input id="appeal-contact" autoComplete="email" value={data.contact} onChange={(event) => setData('contact', event.target.value)} required maxLength={255} />
                                {errors.contact && <p role="alert" className="text-sm text-red-700">{errors.contact}</p>}
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="appeal-reason">Why do you believe the decision was incorrect?</Label>
                                <Textarea id="appeal-reason" value={data.reason} onChange={(event) => setData('reason', event.target.value)} required minLength={20} maxLength={2000} rows={5} />
                                {errors.reason && <p role="alert" className="text-sm text-red-700">{errors.reason}</p>}
                            </div>
                            <Button type="submit" className="w-full" disabled={processing}>
                                {processing ? 'Submitting appeal…' : 'Submit appeal'}
                            </Button>
                            <p className="text-center text-sm text-slate-600">
                                <Link href="/login" className="font-semibold text-blue-700 underline">Return to sign in</Link>
                            </p>
                        </form>
                    </CardContent>
                </Card>
            </main>
        </>
    );
}
