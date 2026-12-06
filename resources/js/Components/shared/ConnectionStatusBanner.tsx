import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { AlertTriangle, WifiOff, X } from 'lucide-react';
import { translate } from '@/Lib/i18n';

export default function ConnectionStatusBanner() {
    const [isOnline, setIsOnline] = useState(() => typeof navigator === 'undefined' || navigator.onLine);
    const [writeFailure, setWriteFailure] = useState('');
    const [dismissed, setDismissed] = useState(false);
    const activeWrite = useRef(false);

    useEffect(() => {
        const handleOffline = () => {
            setIsOnline(false);
            setDismissed(false);
        };
        const handleOnline = () => {
            setIsOnline(true);
            setDismissed(false);
        };
        const stopStart = router.on('start', (event) => {
            activeWrite.current = event.detail.visit.method !== 'get';
        });
        const stopException = router.on('exception', () => {
            if (!activeWrite.current) return;
            setWriteFailure('The server could not confirm this change. It may have been saved; check the current record before retrying.');
            setDismissed(false);
        });
        const stopInvalid = router.on('invalid', (event) => {
            if (!activeWrite.current || event.detail.response.status < 500) return;
            setWriteFailure(`The server returned an error (HTTP ${event.detail.response.status}) and could not confirm this change. Check the current record before retrying.`);
            setDismissed(false);
        });
        const stopSuccess = router.on('success', () => {
            if (!activeWrite.current) return;
            setWriteFailure('');
        });
        const stopFinish = router.on('finish', (event) => {
            if (event.detail.visit.method === 'get') return;
            activeWrite.current = false;
        });

        window.addEventListener('offline', handleOffline);
        window.addEventListener('online', handleOnline);

        return () => {
            stopStart();
            stopException();
            stopInvalid();
            stopSuccess();
            stopFinish();
            window.removeEventListener('offline', handleOffline);
            window.removeEventListener('online', handleOnline);
        };
    }, []);

    if ((!writeFailure && isOnline) || dismissed) return null;

    const message = !isOnline
        ? 'No internet connection. Missions and record changes are not queued for later; personnel proof drafts are saved separately. If a save was in progress, check the record after reconnecting before retrying.'
        : writeFailure;

    return (
        <div
            role={writeFailure && isOnline ? 'alert' : 'status'}
            aria-live={writeFailure && isOnline ? 'assertive' : 'polite'}
            className="fixed inset-x-3 bottom-3 z-[100] mx-auto flex max-w-2xl items-start gap-3 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-950 shadow-lg sm:inset-x-6"
        >
            {!isOnline ? <WifiOff className="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" /> : <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />}
            <p className="flex-1">{translate(message)}</p>
            <button
                type="button"
                aria-label="Dismiss connection message"
                onClick={() => setDismissed(true)}
                className="rounded-md p-1 text-amber-900 hover:bg-amber-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-700"
            >
                <X className="h-4 w-4" aria-hidden="true" />
            </button>
        </div>
    );
}
