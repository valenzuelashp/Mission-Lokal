import { FormEvent, useState } from 'react';
import { Button } from '@/Components/ui/button';
import { useResidentTheme } from '@/Layouts/ResidentLayout';

type Props = {
    open: boolean;
    requiresReview: boolean;
    onClose: () => void;
    onSubmit: (reason: string) => void;
};

export default function WithdrawalRequestDialog({ open, requiresReview, onClose, onSubmit }: Props) {
    const theme = useResidentTheme();
    const [reason, setReason] = useState('');
    const [error, setError] = useState('');

    if (!open) {
        return null;
    }

    const submit = (event: FormEvent) => {
        event.preventDefault();
        const trimmed = reason.trim();
        if (trimmed.length < 10) {
            setError('Please provide a reason with at least 10 characters.');
            return;
        }

        onSubmit(trimmed);
        setReason('');
        setError('');
    };

    const close = () => {
        setReason('');
        setError('');
        onClose();
    };

    return (
        <div
            className="fixed inset-0 z-[80] flex items-center justify-center bg-slate-950/70 p-4 backdrop-blur-xs"
            onClick={close}
        >
            <form
                role="dialog"
                aria-modal="true"
                aria-labelledby="withdrawal-dialog-title"
                className={`w-full max-w-md space-y-4 rounded-3xl border p-5 shadow-2xl ${theme.cardBorder} ${theme.cardBg}`}
                onClick={(event) => event.stopPropagation()}
                onSubmit={submit}
            >
                <div>
                    <h2 id="withdrawal-dialog-title" className={`text-base font-black ${theme.textMain}`}>
                        {requiresReview ? 'Request withdrawal' : 'Archive report'}
                    </h2>
                    <p className={`mt-2 text-sm font-medium leading-6 ${theme.textMuted}`}>
                        {requiresReview
                            ? 'Barangay staff will review this request. The report and any active mission stay in place until they decide.'
                            : 'This report will be hidden from the community feed. You can still find it in Archived Reports.'}
                    </p>
                </div>
                <label className={`block text-xs font-black ${theme.textMain}`} htmlFor="withdrawal-reason">
                    Reason
                </label>
                <textarea
                    id="withdrawal-reason"
                    value={reason}
                    onChange={(event) => {
                        setReason(event.target.value);
                        if (error) setError('');
                    }}
                    rows={4}
                    className={`w-full rounded-2xl border px-3 py-2 text-sm ${theme.inputBorder} ${theme.inputBg} ${theme.inputText}`}
                    placeholder="Explain why you want to withdraw or archive this concern."
                />
                {error && <p className="text-sm font-semibold text-rose-600">{error}</p>}
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="outline" onClick={close}>Cancel</Button>
                    <Button type="submit">{requiresReview ? 'Send request' : 'Archive'}</Button>
                </div>
            </form>
        </div>
    );
}
