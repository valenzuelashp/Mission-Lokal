import { Head, Link, usePage } from '@inertiajs/react';
import { lazy, Suspense, useState } from 'react';
import { AlertCircle, Archive, FileText, TrendingUp } from 'lucide-react';
import AnnouncementCard from '@/Components/resident/AnnouncementCard';
import CommunityResolutionCarousel from '@/Components/resident/CommunityResolutionCarousel';
import ConcernCard from '@/Components/resident/ConcernCard';
import FeedComposer from '@/Components/resident/FeedComposer';
import ResidentSocialShell from '@/Components/resident/ResidentSocialShell';
import { Button } from '@/Components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { useAuth } from '@/Hooks/usePageProps';
import ResidentLayout from '@/Layouts/ResidentLayout';
import { useResidentTheme } from '@/Layouts/ResidentLayout';
import type { PageProps } from '@/Types';

const NewConcern = lazy(() => import('@/Pages/Resident/Concerns/New'));

type FeedPageProps = PageProps & {
    concerns: {
        data: any[];
        links: { url: string | null; label: string; active: boolean }[];
        total: number;
    };
    resolutionPosts?: any[];
    announcements: any[];
    search?: string;
    categories: { value: string; label: string }[];
    mapCenter: [number, number];
    barangayBounds?: [[number, number], [number, number]];
    userStats: {
        total_reports: number;
        active_reports: number;
    };
};

function FeedContent({
    concerns,
    resolutionPosts = [],
    announcements = [],
    search = '',
    userStats,
    categories,
    mapCenter,
    barangayBounds,
}: FeedPageProps) {
    const theme = useResidentTheme();
    const { user } = useAuth();
    const { flash } = usePage<PageProps>().props;
    const [concernModalOpen, setConcernModalOpen] = useState(false);

    const totalReports = userStats?.total_reports ?? 0;
    const activeReports = userStats?.active_reports ?? 0;

    const rightAside = (
        <div className="space-y-6">
            <Card className={`shadow-2xs ${theme.cardBorder} ${theme.cardBg} rounded-3xl overflow-hidden`}>
                <CardHeader className={`pb-4 border-b ${theme.dividerColor}`}>
                    <CardTitle className={`text-xs font-black uppercase tracking-wider ${theme.textMain}`}>Your Civic Impact</CardTitle>
                </CardHeader>
                <CardContent className="space-y-4 pt-5 text-xs font-bold">
                    <div className="flex items-center justify-between">
                        <span className={`flex items-center gap-2.5 ${theme.textMuted} font-medium`}>
                            <TrendingUp className={`h-4 w-4 ${theme.primaryText}`} />
                            Civic XP Score
                        </span>
                        <span className={`font-black ${theme.primaryText} text-sm`}>{user?.civic_xp ?? 0} XP</span>
                    </div>
                    <div className={`flex items-center justify-between border-t ${theme.dividerColor} pt-3.5`}>
                        <span className={`flex items-center gap-2.5 ${theme.textMuted} font-medium`}>
                            <FileText className="h-4 w-4 opacity-60" />
                            Total Reports Filed
                        </span>
                        <span className={`font-bold ${theme.textMain}`}>{totalReports}</span>
                    </div>
                    <div className={`flex items-center justify-between border-t ${theme.dividerColor} pt-3.5`}>
                        <span className={`flex items-center gap-2.5 ${theme.textMuted} font-medium`}>
                            <AlertCircle className={`h-4 w-4 ${theme.primaryText}`} />
                            Active Reports
                        </span>
                        <span className={`font-bold ${theme.textMain}`}>{activeReports}</span>
                    </div>
                </CardContent>
            </Card>

            <Card className={`shadow-2xs ${theme.cardBorder} ${theme.cardBg} rounded-3xl overflow-hidden`}>
                <CardHeader className={`flex flex-row items-center justify-between pb-4 border-b ${theme.dividerColor}`}>
                    <CardTitle className={`text-xs font-black uppercase tracking-wider ${theme.textMain}`}>Latest Broadcasts</CardTitle>
                    <Link href="/announcements" className={`text-xs font-bold ${theme.primaryText} hover:underline`}>
                        See all →
                    </Link>
                </CardHeader>
                <CardContent className="space-y-3.5 pt-5">
                    {announcements.length === 0 ? (
                        <p className={`text-xs ${theme.textMuted} font-semibold text-center py-4`}>No active broadcasts.</p>
                    ) : (
                        announcements.slice(0, 2).map((item) => (
                            <AnnouncementCard key={item.id} announcement={item} compact />
                        ))
                    )}
                </CardContent>
            </Card>
        </div>
    );

    return (
        <>
            <Head title="Community Feed" />
            
            <div className={`w-full space-y-6 pb-2 ${flash.success ? 'pt-4 sm:pt-5' : ''}`}>
                {flash.success && (
                    <div className="mb-6 flex items-center gap-3 rounded-2xl border border-emerald-200 bg-emerald-50 px-6 py-4 text-xs font-bold text-emerald-900 shadow-2xs">
                        <AlertCircle className="h-5 w-5 shrink-0 text-emerald-600" />
                        {flash.success}
                    </div>
                )}

                <ResidentSocialShell right={rightAside}>
                    <div className="w-full space-y-6">
                        <div className="flex justify-end">
                            <Link
                                href="/concerns/archived"
                                className={`inline-flex items-center gap-2 rounded-xl border px-3 py-2 text-xs font-bold ${theme.cardBorder} ${theme.textMain} ${theme.hoverBg}`}
                            >
                                <Archive className="h-4 w-4" />
                                Archived Reports
                            </Link>
                        </div>
                        <FeedComposer onClick={() => setConcernModalOpen(true)} />
                        <CommunityResolutionCarousel items={resolutionPosts} compact />

                        {concerns.data.length === 0 ? (
                            <div className={`rounded-3xl border border-dashed ${theme.cardBorder} ${theme.cardBg} px-6 py-16 text-center shadow-2xs`}>
                                <h3 className={`font-black text-base ${theme.textMain}`}>
                                    {search ? `No results for “${search}”` : 'No public concerns reported yet'}
                                </h3>
                                <p className={`mt-1.5 text-xs font-semibold ${theme.textMuted} max-w-sm mx-auto leading-relaxed`}>
                                    {search
                                        ? 'Try a different keyword or clear your search to see all concerns.'
                                        : 'Be the first neighbor to report a community issue and help municipal staff triage operations.'}
                                </p>
                                <div className="mt-6">
                                    {search ? (
                                        <Link href="/feed" className={`text-xs font-black ${theme.primaryText} hover:underline`}>
                                            Clear search
                                        </Link>
                                    ) : (
                                        <Button asChild className={`${theme.primaryBg} ${theme.primaryHover} text-white font-black text-xs shadow-sm cursor-pointer rounded-2xl h-11 px-6`}>
                                            <button type="button" onClick={() => setConcernModalOpen(true)}>Post a Community Concern</button>
                                        </Button>
                                    )}
                                </div>
                            </div>
                        ) : (
                            <div className="space-y-4">
                                {search && (
                                    <div className={`flex items-center justify-between gap-3 rounded-xl border px-4 py-3 text-xs ${theme.cardBorder} ${theme.accentSurface}`}>
                                        <span className={`font-semibold ${theme.textMuted}`}>
                                            {concerns.total} result{concerns.total === 1 ? '' : 's'} for <strong className={theme.textMain}>{search}</strong>
                                        </span>
                                        <Link href="/feed" className={`shrink-0 font-black ${theme.primaryText} hover:underline`}>
                                            Clear
                                        </Link>
                                    </div>
                                )}
                                {concerns.data.map((concern) => <ConcernCard key={concern.id} concern={concern} />)}
                                {concerns.links.length > 3 && (
                                    <nav className="flex flex-wrap justify-center gap-2" aria-label="Community concern pages">
                                        {concerns.links.map((link, index) => (
                                            <Link
                                                key={`${link.label}-${index}`}
                                                href={link.url ?? '#'}
                                                preserveScroll
                                                aria-current={link.active ? 'page' : undefined}
                                                aria-disabled={link.url === null}
                                                className={`rounded-xl border px-3 py-2 text-xs font-bold ${
                                                    link.active
                                                        ? `${theme.primaryBg} border-transparent text-white`
                                                        : `${theme.cardBorder} ${theme.textMain}`
                                                } ${link.url === null ? 'pointer-events-none opacity-50' : 'hover:opacity-80'}`}
                                            >
                                                {link.label.replace(/&laquo;|&raquo;/g, (entity) => entity === '&laquo;' ? '«' : '»')}
                                            </Link>
                                        ))}
                                    </nav>
                                )}
                            </div>
                        )}
                    </div>
                </ResidentSocialShell>
            </div>
            {concernModalOpen && (
                <Suspense fallback={(
                    <div className="fixed inset-0 z-[90] flex items-center justify-center bg-slate-950/45 p-4 backdrop-blur-md" role="status">
                        <span className="rounded-2xl bg-white px-5 py-3 text-sm font-semibold text-slate-700 shadow-xl">Opening concern form...</span>
                    </div>
                )}>
                    <NewConcern
                        categories={categories}
                        mapCenter={mapCenter}
                        barangayBounds={barangayBounds}
                        modal
                        onClose={() => setConcernModalOpen(false)}
                    />
                </Suspense>
            )}
        </>
    );
}

export default function Feed(props: FeedPageProps) {
    return (
        <ResidentLayout wide>
            <FeedContent {...props} />
        </ResidentLayout>
    );
}