import axios from 'axios';
import { usePage } from '@inertiajs/react';
import { ChevronDown, Globe2 } from 'lucide-react';
import { useEffect, useId, useState } from 'react';
import type { PageProps } from '@/Types';
import { setAppLocale, type AppLocale } from '@/Lib/i18n';

export default function LanguageSwitcher({ compact = false }: { compact?: boolean }) {
    const { locale = 'fil' } = usePage<PageProps & { locale?: 'en' | 'fil' }>().props;
    const [selectedLocale, setSelectedLocale] = useState<AppLocale>(locale);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const selectId = useId();

    useEffect(() => {
        setSelectedLocale(locale);
    }, [locale]);

    const changeLanguage = async (nextLocale: AppLocale) => {
        if (nextLocale === selectedLocale || saving) return;

        setSaving(true);
        setError(null);
        setSelectedLocale(nextLocale);
        setAppLocale(nextLocale);

        try {
            await axios.post('/language', { locale: nextLocale }, {
                headers: { Accept: 'application/json' },
            });
        } catch (requestError) {
            console.error('Could not save the language preference.', requestError);
            const validationError = axios.isAxiosError<{ errors?: { locale?: string[] } }>(requestError)
                ? requestError.response?.data?.errors?.locale?.[0]
                : undefined;
            setError(validationError || 'Could not save your language preference.');
            setSelectedLocale(locale);
            setAppLocale(locale);
        } finally {
            setSaving(false);
        }
    };

    return (
        <div className={compact ? 'flex items-center' : 'flex w-full items-center justify-between gap-3'}>
            <label
                htmlFor={selectId}
                className={compact ? 'sr-only' : 'flex items-center gap-2 text-xs font-black text-slate-600'}
            >
                <span className="flex h-9 w-9 items-center justify-center rounded-xl border border-slate-200 bg-slate-50 text-slate-500">
                    <Globe2 className="h-4 w-4" aria-hidden="true" />
                </span>
                <span>Language / Wika</span>
            </label>
            <div className="relative">
                {!compact && (
                    <Globe2
                        className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-500"
                        aria-hidden="true"
                    />
                )}
                <select
                    id={selectId}
                    value={selectedLocale}
                    disabled={saving}
                    onChange={(event) => {
                        const nextLocale = event.target.value;
                        if (nextLocale === 'en' || nextLocale === 'fil') {
                            void changeLanguage(nextLocale);
                        }
                    }}
                    aria-label="Select language / Pumili ng wika"
                    className={compact
                        ? 'h-9 w-[3.75rem] appearance-none rounded-xl border border-slate-200/90 bg-white/95 py-0 pl-2.5 pr-6 text-[11px] font-black text-slate-700 shadow-sm outline-none transition-all hover:border-slate-300 hover:bg-white focus:border-blue-500 focus:ring-2 focus:ring-blue-500/15 disabled:cursor-wait disabled:opacity-60'
                        : 'h-11 w-[10.5rem] appearance-none rounded-2xl border border-slate-200 bg-slate-50 py-0 pl-9 pr-9 text-xs font-black text-slate-700 shadow-sm outline-none transition-all hover:border-slate-300 hover:bg-white focus:border-blue-500 focus:ring-2 focus:ring-blue-500/15 disabled:cursor-wait disabled:opacity-60'}
                >
                    <option value="fil">{compact ? 'FIL' : 'Filipino'}</option>
                    <option value="en">{compact ? 'ENG' : 'English'}</option>
                </select>
                <ChevronDown
                    className="pointer-events-none absolute right-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400"
                    aria-hidden="true"
                />
            </div>
            {error && <span role="alert" className="sr-only">{error}</span>}
        </div>
    );
}
