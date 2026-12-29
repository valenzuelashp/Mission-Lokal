import { Head, router } from '@inertiajs/react';
import { Clock3, ShieldAlert } from 'lucide-react';

interface Props {
    status: string;
    rejection_reason?: string | null;
    full_name: string;
}

export default function VerificationWaiting({ status, rejection_reason, full_name }: Props) {
    const title = status === 'rejected'
        ? 'Registration needs updates'
        : status === 'in_progress'
            ? 'Your registration is being reviewed'
            : status === 'pending'
                ? 'Waiting for barangay verification'
                : 'Complete registration first';

    const body = status === 'rejected'
        ? 'The barangay asked you to correct your details before an account can be approved.'
        : status === 'unverified'
            ? 'Your name is in the barangay list, but you still need to submit a registration with your email, phone number, and government ID.'
            : 'An administrator will compare your details with barangay records. If approved, temporary login credentials will be emailed. You must verify your email at sign-in and change the temporary password before entering the portal.';

    const handleLogout = (e: React.FormEvent) => {
        e.preventDefault();
        router.post('/logout');
    };

    return (
        <>
            <Head title="Verification Pending | Mission-Lokal" />
            <div className="min-h-screen bg-slate-100 flex items-center justify-center p-4">
                <div className="max-w-md w-full bg-white rounded-xl shadow-lg p-8 text-center">
                    <div className="mx-auto mb-4 flex h-12 w-12 items-center justify-center rounded-full bg-amber-100">
                        {status === 'rejected' ? (
                            <ShieldAlert className="h-6 w-6 text-amber-700" />
                        ) : (
                            <Clock3 className="h-6 w-6 text-amber-700" />
                        )}
                    </div>
                    <p className="text-sm text-slate-500">{full_name}</p>
                    <h1 className="mt-2 text-2xl font-bold text-slate-900">{title}</h1>
                    <p className="mt-3 text-sm text-slate-600">{body}</p>

                    {status === 'rejected' && (
                        <p className="mt-4 rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-800">
                            {rejection_reason || 'Please correct your details and re-upload a valid government ID document.'}
                        </p>
                    )}

                    <div className="mt-8 pt-4 border-t border-slate-100">
                        <button
                            type="button"
                            onClick={handleLogout}
                            className="w-full rounded-md bg-slate-900 px-4 py-2.5 text-sm font-medium text-white hover:bg-slate-800 transition-colors cursor-pointer"
                        >
                            Log out
                        </button>
                    </div>
                </div>
            </div>
        </>
    );
}