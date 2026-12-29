import { Head, useForm } from '@inertiajs/react';
import { CheckCircle2, Lock } from 'lucide-react';
import { FormEvent } from 'react';
import { PasswordInput } from '@/Components/ui/password-input';

declare const route: (name: string, params?: Record<string, unknown>) => string;

export default function PasswordChangeRequired() {
    const { data, setData, post, processing, errors } = useForm({
        password: '',
        password_confirmation: '',
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        post(route('password.custom.store'));
    };

    return (
        <>
            <Head title="Change temporary password" />
            <main className="flex min-h-screen items-center justify-center bg-slate-100 p-4">
                <section className="w-full max-w-md rounded-xl bg-white p-8 shadow-lg">
                    <div className="mb-6 text-center">
                        <div className="mx-auto mb-3 flex h-12 w-12 items-center justify-center rounded-full bg-blue-100">
                            <Lock className="h-6 w-6 text-blue-600" />
                        </div>
                        <h1 className="text-2xl font-bold text-slate-900">Set a new password</h1>
                        <p className="mt-2 text-sm text-slate-600">
                            You must replace your temporary password before using the resident portal. Use at least 8 characters, including a number and a symbol.
                        </p>
                    </div>

                    <form onSubmit={submit} className="space-y-4">
                        <div>
                            <label className="mb-1 block text-sm font-medium text-slate-700">New password</label>
                            <PasswordInput
                                value={data.password}
                                onChange={(event) => setData('password', event.target.value)}
                                autoComplete="new-password"
                                required
                            />
                            {errors.password && <p className="mt-1 text-xs text-red-500">{errors.password}</p>}
                        </div>
                        <div>
                            <label className="mb-1 block text-sm font-medium text-slate-700">Confirm new password</label>
                            <PasswordInput
                                value={data.password_confirmation}
                                onChange={(event) => setData('password_confirmation', event.target.value)}
                                autoComplete="new-password"
                                required
                            />
                        </div>
                        <button
                            type="submit"
                            disabled={processing}
                            className="flex w-full items-center justify-center gap-2 rounded-md bg-blue-600 px-4 py-2.5 text-sm font-medium text-white hover:bg-blue-700 disabled:opacity-60"
                        >
                            <CheckCircle2 className="h-4 w-4" />
                            Save new password
                        </button>
                    </form>
                </section>
            </main>
        </>
    );
}
