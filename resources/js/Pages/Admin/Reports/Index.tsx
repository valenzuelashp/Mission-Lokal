import { Head, Link, router, usePage } from '@inertiajs/react';
import { Archive, ClipboardPlus, Search } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import ReportQueueTable from '@/Components/admin/ReportQueueTable';
import { Input } from '@/Components/ui/input';
import { Button } from '@/Components/ui/button';
import AdminLayout from '@/Layouts/AdminLayout';
import { cn } from '@/Lib/utils';
import type { AdminReportQueuePageProps } from '@/Types';

type FilterKey = 'all' | 'ai_pending' | 'ai_processed' | 'analysis_missing' | 'under_review' | 'active' | 'candidates' | 'merged' | 'rejected' | 'withdrawal_requests';
type ScoreDisplay = 'severity' | 'priority';

const tabs: { key: FilterKey; label: string }[] = [
    { key: 'all', label: 'All Concerns' },
    { key: 'ai_pending', label: 'AI-assisted triage pending' },
    { key: 'ai_processed', label: 'AI-assisted triage complete' },
    { key: 'analysis_missing', label: 'Triage unavailable' },
    { key: 'under_review', label: 'Staff review' },
    { key: 'active', label: 'Mission assigned' },
    { key: 'candidates', label: 'Possible matches' },
    { key: 'merged', label: 'Duplicates' },
    { key: 'rejected', label: 'Rejected or spam' },
    { key: 'withdrawal_requests', label: 'Withdrawal Requests' },
];

export default function Index(props: Partial<AdminReportQueuePageProps & { counts?: Record<string, number> }>) {
    const rawReports = props.reports ?? [];
    const archivedView = Boolean(props.archived_view);
    const initialFilters = (props as any).filters ?? {};
    const pagination = (props as any).pagination as { current_page: number; last_page: number; per_page: number; total: number } | undefined;
    const { url } = usePage();
    const queryParams = new URLSearchParams(url.split('?')[1] ?? '');
    const requestedFilter = queryParams.get('filter');
    
    const reports = useMemo(() => {
        return rawReports.map((r, idx) => ({
            ...r,
            rank: r.rank ?? (idx + 1),
        }));
    }, [rawReports]);

    const counts: Record<string, number> = props.counts ?? {
        all: reports.length,
        ai_pending: reports.filter((r: any) => r.queue_status === 'ai_pending').length,
        ai_processed: reports.filter((r: any) => r.queue_status === 'ai_processed').length,
        analysis_missing: reports.filter((r: any) => r.queue_status === 'analysis_missing').length,
        under_review: reports.filter((r: any) => r.queue_status === 'under_review').length,
        active: reports.filter((r: any) => r.queue_status === 'active').length,
        candidates: reports.filter((r: any) => Boolean(r.has_duplicate_candidate && !r.is_duplicate)).length,
        merged: reports.filter((r: any) => Boolean(r.is_duplicate)).length,
        rejected: reports.filter((r: any) => r.queue_status === 'rejected').length,
        withdrawal_requests: reports.filter((r: any) => r.has_pending_withdrawal_request).length,
    };

    const [filter, setFilter] = useState<FilterKey>(tabs.some(tab => tab.key === requestedFilter) ? requestedFilter as FilterKey : 'all');
    const [search, setSearch] = useState(initialFilters.search ?? '');
    const [scoreDisplay, setScoreDisplay] = useState<ScoreDisplay>(initialFilters.sort === 'community' ? 'priority' : 'severity');
    const maxUpvotes = reports.reduce(
        (maxCount, report) => Math.max(maxCount, report.upvotes_count ?? 0),
        0,
    );

    useEffect(() => {
        const timer = window.setTimeout(() => {
            const params = new URLSearchParams(url.split('?')[1] ?? '');
            if (search) params.set('search', search); else params.delete('search');
            params.delete('page');
            router.replace({ url: `/admin/reports${params.size ? `?${params.toString()}` : ''}`, preserveState: true, preserveScroll: true });
        }, 350);
        return () => window.clearTimeout(timer);
    }, [search]);

    const setServerFilter = (next: FilterKey) => {
        setFilter(next);
        const params = new URLSearchParams(url.split('?')[1] ?? '');
        if (next !== 'all') params.set('filter', next); else params.delete('filter');
        params.delete('page');
        router.replace({ url: `/admin/reports${params.size ? `?${params.toString()}` : ''}`, preserveState: true, preserveScroll: true });
    };

    const visitPage = (page: number) => {
        const params = new URLSearchParams(url.split('?')[1] ?? '');
        if (page > 1) params.set('page', String(page)); else params.delete('page');
        router.replace({ url: `/admin/reports${params.size ? `?${params.toString()}` : ''}`, preserveState: true, preserveScroll: true });
    };

    const setScoreDisplayServer = (next: ScoreDisplay) => {
        setScoreDisplay(next);
        const params = new URLSearchParams(url.split('?')[1] ?? '');
        if (next === 'priority') params.set('sort', 'community');
        else params.delete('sort');
        params.delete('page');
        router.replace({ url: `/admin/reports${params.size ? `?${params.toString()}` : ''}`, preserveState: true, preserveScroll: true });
    };

    return (
        <AdminLayout title={`Mission-Lokal Admin: ${archivedView ? 'Archived Concerns' : 'Concern triage'}`}>
            <Head title={archivedView ? 'Archived Concerns' : 'Concern triage'} />

            <div className="w-full space-y-6 pb-12">
                {/* Header Section */}
                <div className="flex flex-col gap-3 border-b border-slate-200/60 pb-5 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h2 className="text-2xl font-black tracking-tight text-slate-900 sm:text-3xl">{archivedView ? 'Archived Concerns' : 'Concerns to review'}</h2>
                        <p className="mt-1 text-sm font-medium text-slate-500 max-w-3xl">
                            {archivedView
                                ? 'Archived Concerns stay available for history, but can no longer be updated.'
                                : 'Concerns are sorted by severity and wait time. Review AI-assisted triage suggestions and possible matches before deciding what to do.'}
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button asChild variant="outline" className="shrink-0">
                            <Link href={archivedView ? '/admin/reports' : '/admin/reports?archived=1'}>
                                <Archive className="mr-2 h-4 w-4" />{archivedView ? 'Current Concerns' : 'Archived Concerns'}
                            </Link>
                        </Button>
                        {!archivedView && (
                            <Button asChild className="shrink-0 bg-cyan-800 text-white hover:bg-cyan-900">
                                <Link href="/admin/reports/intake"><ClipboardPlus className="mr-2 h-4 w-4" />Record a phone or walk-in Concern</Link>
                            </Button>
                        )}
                    </div>
                </div>

                {/* Filter and Search Controls */}
                <div className="space-y-4 pt-1">
                    {!archivedView && <div className="-mx-3 overflow-x-auto px-3 sm:mx-0 sm:overflow-visible sm:px-0">
                        <div className="flex w-max gap-2 pb-1 sm:w-auto sm:flex-wrap">
                            {tabs.map((tab) => (
                                <button
                                    key={tab.key}
                                    type="button"
                                    onClick={() => setServerFilter(tab.key)}
                                    className={cn(
                                        'rounded-xl px-4 py-2.5 text-xs font-bold transition-all cursor-pointer flex items-center gap-1.5 whitespace-nowrap shadow-2xs',
                                        filter === tab.key
                                            ? 'bg-blue-600 text-white shadow-md shadow-blue-600/20 ring-2 ring-blue-600/20'
                                            : 'bg-white text-slate-600 hover:bg-slate-100 hover:text-slate-900 border border-slate-200/80',
                                    )}
                                >
                                    <span>{tab.label}</span>
                                    <span className={cn(
                                        'rounded-md px-1.5 py-0.5 text-[10px] font-black',
                                        filter === tab.key ? 'bg-blue-700/60 text-white' : 'bg-slate-200/70 text-slate-700'
                                    )}>
                                        {counts[tab.key] ?? 0}
                                    </span>
                                </button>
                            ))}
                        </div>
                    </div>}

                    <div className="flex flex-col gap-3 sm:flex-row">
                        <div className="relative flex-1">
                            <Search className="absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
                            <Input
                                className="pl-10 bg-white text-xs h-11 border-slate-200 focus:bg-white transition-colors rounded-xl shadow-none focus-visible:ring-1 focus-visible:ring-blue-500"
                                placeholder="Search by Concern ID, title, location, or category…"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                            />
                        </div>
                        <label className="flex h-11 shrink-0 items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-600 shadow-none">
                            <span>Show</span>
                            <select
                                aria-label="Score to display"
                                className="h-full bg-transparent text-xs font-bold text-slate-900 outline-none"
                                value={scoreDisplay}
                                onChange={(e) => setScoreDisplayServer(e.target.value as ScoreDisplay)}
                            >
                                <option value="severity">AI-suggested severity</option>
                                <option value="priority">Community support</option>
                            </select>
                        </label>
                    </div>
                </div>

                {/* Main Data Table Section */}
                <section className="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-xs sm:p-6 space-y-4">
                    <div className="flex items-center justify-between border-b border-slate-100 pb-3 text-xs font-bold text-slate-500 uppercase tracking-wider">
                        <span>Showing <strong className="text-slate-900">{reports.length}</strong> on page {pagination?.current_page ?? 1} of <strong className="text-slate-900">{pagination?.total ?? reports.length}</strong> {archivedView ? 'archived Concerns' : 'incoming Concerns'}</span>
                        <span className="text-[11px] text-slate-400 font-normal normal-case">Updates automatically</span>
                    </div>
                    <div className="overflow-x-auto">
                        <ReportQueueTable
                            reports={reports}
                            scoreDisplay={scoreDisplay}
                            maxUpvotes={maxUpvotes}
                        />
                    </div>
                    {pagination && pagination.last_page > 1 && (
                        <nav className="flex items-center justify-between pt-2" aria-label="Report pages">
                            <span className="text-xs font-bold text-slate-500">Page {pagination.current_page} of {pagination.last_page}</span>
                            <div className="flex gap-2">
                                <Button type="button" variant="outline" size="sm" disabled={pagination.current_page <= 1} onClick={() => visitPage(pagination.current_page - 1)}>Previous</Button>
                                <Button type="button" variant="outline" size="sm" disabled={pagination.current_page >= pagination.last_page} onClick={() => visitPage(pagination.current_page + 1)}>Next</Button>
                            </div>
                        </nav>
                    )}
                </section>
            </div>
        </AdminLayout>
    );
}