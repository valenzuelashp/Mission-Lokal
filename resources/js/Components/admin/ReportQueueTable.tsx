import { Link } from '@inertiajs/react';
import ReportQueueCard from '@/Components/admin/ReportQueueCard';
import PriorityBar from '@/Components/admin/PriorityBar';
import SeverityBar from '@/Components/admin/SeverityBar';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { rowNavProps, stopRowNav } from '@/Lib/tableRow';
import type { AdminReport } from '@/Types';
import { cn } from '@/Lib/utils';
import { ChevronRight, GitMerge, ShieldAlert } from 'lucide-react';

const queueLabel: Record<AdminReport['queue_status'], string> = {
    ai_pending: 'AI-assisted triage pending',
    ai_processed: 'AI-assisted triage complete',
    analysis_missing: 'Triage unavailable',
    under_review: 'Staff review',
    active: 'Work assigned',
    rejected: 'Rejected',
    spam: 'Spam',
};

const queueStyle: Record<AdminReport['queue_status'], string> = {
    ai_pending: 'bg-amber-50 text-amber-700 border-amber-200',
    ai_processed: 'bg-blue-50 text-blue-700 border-blue-200',
    analysis_missing: 'bg-rose-50 text-rose-700 border-rose-200',
    under_review: 'bg-amber-50 text-amber-700 border-amber-200',
    active: 'bg-emerald-50 text-emerald-700 border-emerald-200 font-bold',
    rejected: 'bg-rose-50 text-rose-700 border-rose-200',
    spam: 'bg-slate-100 text-slate-600 border-slate-200',
};

type Props = {
    reports: (AdminReport & { rank?: number })[];
    scoreDisplay: 'severity' | 'priority';
    maxUpvotes: number;
};

export default function ReportQueueTable({ reports, scoreDisplay, maxUpvotes }: Props) {
    if (reports.length === 0) {
        return (
            <div className="py-20 text-center rounded-3xl border border-dashed border-slate-300 bg-slate-50/50">
                <p className="text-sm font-semibold text-muted-foreground">No Concerns found.</p>
            </div>
        );
    }

    return (
        <>
            <div className="space-y-4 md:hidden">
                {reports.map((report) => (
                    <ReportQueueCard
                        key={report.concern_id ?? report.id}
                        report={report}
                        scoreDisplay={scoreDisplay}
                        maxUpvotes={maxUpvotes}
                    />
                ))}
            </div>

            <div className="hidden overflow-x-auto rounded-3xl border border-slate-200/80 bg-card shadow-2xs md:block">
                <table className="w-full min-w-[1020px] text-sm text-left">
                    <thead>
                        <tr className="border-b border-slate-100 bg-slate-50/80 text-xs font-black uppercase tracking-wider text-slate-400">
                            <th className="px-6 py-4 w-20">Rank</th>
                            <th className="px-6 py-4 w-28">ID</th>
                            <th className="px-6 py-4">Concern</th>
                            <th className="px-6 py-4">Location</th>
                            <th className="px-6 py-4">Suggested category</th>
                            <th className="px-6 py-4">{scoreDisplay === 'severity' ? 'AI-suggested severity' : 'Community support'}</th>
                            <th className="px-6 py-4">Possible match / status</th>
                            <th className="px-6 py-4 text-right w-36">Action</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 text-xs">
                        {reports.map((row) => {
                            const href = `/admin/reports/${row.concern_id}`;
                            return (
                                <tr
                                    key={row.concern_id ?? row.id}
                                    className="cursor-pointer border-b border-slate-100 last:border-0 hover:bg-slate-50/70 transition-colors group"
                                    {...rowNavProps(href)}
                                >
                                    <td className="px-6 py-4">
                                        {row.rank ? (
                                            <span className="inline-flex items-center justify-center bg-blue-600 text-white rounded-xl h-8 w-8 text-xs font-black shadow-2xs">
                                                #{row.rank}
                                            </span>
                                        ) : (
                                            <span className="text-xs text-slate-400">—</span>
                                        )}
                                    </td>
                                    <td className="px-6 py-4 font-mono text-xs font-black text-blue-700">
                                        {row.id}
                                    </td>
                                    <td className="px-6 py-4">
                                        <div className="flex items-center gap-4">
                                            {row.images && row.images.length > 0 ? (
                                                <img 
                                                    src={row.images[0]} 
                                                    alt="Thumb" 
                                                    className="h-11 w-11 shrink-0 rounded-xl object-cover border border-slate-200 shadow-2xs"
                                                />
                                            ) : (
                                                <div className="h-11 w-11 shrink-0 rounded-xl bg-slate-100 border border-slate-200 flex items-center justify-center text-slate-400 font-bold text-xs">
                                                    IMG
                                                </div>
                                            )}
                                            <div className="space-y-1">
                                                <div className="font-extrabold text-slate-900 group-hover:text-blue-700 transition-colors text-xs">
                                                    {row.incident_type}
                                                </div>
                                                <div className="text-[11px] text-slate-400 font-semibold flex items-center gap-2">
                                                    <span>{row.submitted_at}</span>
                                                    {row.visibility === 'private' && (
                                                        <span className="text-purple-700 font-bold bg-purple-50 px-2 py-0.5 rounded-md text-[10px] border border-purple-100">
                                                            Private
                                                        </span>
                                                    )}
                                                    {row.intake_channel && row.intake_channel !== 'resident_portal' && (
                                                        <span className="rounded-md border border-cyan-100 bg-cyan-50 px-2 py-0.5 text-[10px] font-bold text-cyan-800">
                                                            {row.intake_channel === 'walk_in' ? 'Walk-in' : 'Phone'}
                                                        </span>
                                                    )}
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                    <td className="max-w-[160px] truncate px-6 py-4 text-slate-600 font-medium" title={row.location}>
                                        {row.location}
                                    </td>
                                    <td className="px-6 py-4 text-slate-700 font-bold">
                                        {row.ai_category}
                                        {row.routed_department && <span className="mt-1 block text-[10px] text-slate-500">{row.routed_department}</span>}
                                        {row.category_realignment_reason && <span className="mt-1 block text-[10px] text-blue-700" title={row.category_realignment_reason}>Category realigned</span>}
                                    </td>
                                    <td className="min-w-[160px] px-6 py-4">
                                        <div className="space-y-1.5">
                                            {scoreDisplay === 'severity' ? (
                                                row.ai_severity === null ? (
                                                    <span className="text-xs font-semibold text-slate-500">AI-assisted triage pending</span>
                                                ) : <SeverityBar score={row.ai_severity} />
                                            ) : (
                                                <PriorityBar score={row.upvotes_count ?? 0} maxScore={maxUpvotes} />
                                            )}
                                        </div>
                                    </td>
                                    <td className="px-6 py-4">
                                        <div className="flex flex-col gap-1.5 items-start">
                                            <Badge variant="outline" className={cn("text-[10px] capitalize px-2.5 py-0.5 font-bold", queueStyle[row.queue_status])}>
                                                {queueLabel[row.queue_status]}
                                            </Badge>
                                            {row.archived_at && <Badge variant="outline" className="border-slate-300 bg-slate-100 text-[10px] text-slate-600">Archived</Badge>}
                                            {row.has_pending_withdrawal_request && <Badge variant="outline" className="border-amber-300 bg-amber-50 text-[10px] text-amber-900">Withdrawal requested</Badge>}

                                            {row.has_duplicate_candidate && !row.is_duplicate && (
                                                <Badge className="bg-amber-100 text-amber-950 border-amber-300 font-extrabold text-[10px] gap-1 px-2 py-0.5">
                                                    <ShieldAlert className="h-3 w-3 text-amber-600" />
                                                    Possible match: {row.duplicate_similarity ? `${Math.round(row.duplicate_similarity * 100)}%` : 'Review'}
                                                </Badge>
                                            )}

                                            {(row.clarification_status || row.report_quality === 'needs_clarification') && (
                                                <Badge variant="outline" className="border-amber-200 bg-amber-50 text-[10px] text-amber-900">
                                                    {row.clarification_status === 'awaiting_reply' ? 'Awaiting resident reply'
                                                        : row.clarification_status === 'answered' ? 'Resident replied' : 'Needs clarification'}
                                                </Badge>
                                            )}

                                            {row.is_duplicate && (
                                                <Badge className="bg-purple-100 text-purple-950 border-purple-300 font-extrabold text-[10px] gap-1 px-2 py-0.5">
                                                    <GitMerge className="h-3 w-3 text-purple-600" />
                                                    Duplicate Concern
                                                </Badge>
                                            )}

                                            {row.is_merged_master && (
                                                <Badge className="bg-blue-100 text-blue-950 border-blue-300 font-extrabold text-[10px] gap-1 px-2 py-0.5">
                                                    <GitMerge className="h-3 w-3 text-blue-600" />
                                                    Main Concern ({row.merged_duplicates_count} related)
                                                </Badge>
                                            )}
                                        </div>
                                    </td>
                                    <td className="px-6 py-4 text-right">
                                        <Button size="sm" variant="outline" className="h-9 px-4 text-xs font-bold bg-white text-blue-700 hover:bg-blue-50 border-slate-200 shadow-2xs rounded-xl" asChild>
                                            <Link href={href} onClick={stopRowNav}>
                                                Review
                                                <ChevronRight className="ml-1 h-3.5 w-3.5" />
                                            </Link>
                                        </Button>
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>
        </>
    );
}
