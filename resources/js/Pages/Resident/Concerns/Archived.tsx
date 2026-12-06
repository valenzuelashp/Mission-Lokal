import { Head, Link } from '@inertiajs/react';
import { Archive, ArrowLeft, FileText } from 'lucide-react';
import ResidentLayout, { useResidentTheme } from '@/Layouts/ResidentLayout';

type ArchivedConcern = {
    id: string;
    title: string;
    category: string;
    status: string;
    archived_at: string | null;
    archive_reason: string | null;
};

type Props = {
    concerns: {
        data: ArchivedConcern[];
        links: { url: string | null; label: string; active: boolean }[];
        total: number;
    };
};

export default function Archived({ concerns }: Props) {
    const theme = useResidentTheme();

    return (
        <ResidentLayout wide>
            <Head title="Archived Reports" />
            <div className="mx-auto w-full max-w-4xl space-y-6 py-6">
                <Link href="/blotters" className={`inline-flex items-center gap-2 text-sm font-bold ${theme.primaryText}`}>
                    <ArrowLeft className="h-4 w-4" />
                    My Concerns
                </Link>

                <header className="space-y-2">
                    <div className="flex items-center gap-3">
                        <Archive className={`h-6 w-6 ${theme.primaryText}`} />
                        <h1 className={`text-2xl font-black ${theme.textMain}`}>Archived Reports</h1>
                    </div>
                    <p className={`text-sm leading-relaxed ${theme.textMuted}`}>
                        Archived reports are hidden from the community feed, not permanently deleted. Barangay staff retain the record for history.
                    </p>
                </header>

                {concerns.data.length === 0 ? (
                    <div className={`rounded-2xl border border-dashed p-10 text-center ${theme.cardBorder} ${theme.cardBg}`}>
                        <FileText className={`mx-auto h-8 w-8 ${theme.textMuted}`} />
                        <p className={`mt-3 font-bold ${theme.textMain}`}>No archived reports</p>
                        <p className={`mt-1 text-sm ${theme.textMuted}`}>Reports you withdraw before staff handling begins will appear here.</p>
                    </div>
                ) : (
                    <div className="space-y-3">
                        {concerns.data.map((concern) => (
                            <article key={concern.id} className={`rounded-2xl border p-5 ${theme.cardBorder} ${theme.cardBg}`}>
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <p className={`text-xs font-bold uppercase tracking-wide ${theme.primaryText}`}>{concern.category}</p>
                                        <h2 className={`mt-1 break-words text-lg font-black ${theme.textMain}`}>{concern.title}</h2>
                                        <p className={`mt-2 text-xs ${theme.textMuted}`}>
                                            Status when archived: <span className="capitalize">{concern.status.replaceAll('_', ' ')}</span>
                                            {concern.archived_at ? ` · Archived ${concern.archived_at}` : ''}
                                        </p>
                                        {concern.archive_reason && <p className={`mt-2 text-sm ${theme.textMuted}`}>{concern.archive_reason}</p>}
                                    </div>
                                    <Link href={`/concerns/${concern.id}`} className={`shrink-0 rounded-xl border px-3 py-2 text-xs font-bold ${theme.cardBorder} ${theme.textMain}`}>
                                        View report
                                    </Link>
                                </div>
                            </article>
                        ))}
                        {concerns.links.length > 3 && (
                            <nav className="flex flex-wrap justify-center gap-2" aria-label="Archived report pages">
                                {concerns.links.map((link, index) => (
                                    <Link
                                        key={`${link.label}-${index}`}
                                        href={link.url ?? '#'}
                                        preserveScroll
                                        aria-current={link.active ? 'page' : undefined}
                                        aria-disabled={link.url === null}
                                        className={`rounded-xl border px-3 py-2 text-xs font-bold ${theme.cardBorder} ${link.active ? `${theme.primaryBg} text-white` : theme.textMain} ${link.url === null ? 'pointer-events-none opacity-50' : ''}`}
                                    >
                                        {link.label.replace(/&laquo;|&raquo;/g, (entity) => entity === '&laquo;' ? '«' : '»')}
                                    </Link>
                                ))}
                            </nav>
                        )}
                    </div>
                )}
            </div>
        </ResidentLayout>
    );
}
