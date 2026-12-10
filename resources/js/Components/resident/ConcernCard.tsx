import { Link, router } from '@inertiajs/react';
import { Award, MapPin, MessageCircle, Calendar, MoreHorizontal, Archive, X } from 'lucide-react';
import { lazy, Suspense, useEffect, useState } from 'react';
import ConcernPhotoGallery from '@/Components/resident/ConcernPhotoGallery';
import WithdrawalRequestDialog from '@/Components/resident/WithdrawalRequestDialog';
import UserAvatar from '@/Components/shared/UserAvatar';
import ConcernVoteButtons from '@/Components/resident/ConcernVoteButtons';
import ConcernCategoryRoutingNotice from '@/Components/resident/ConcernCategoryRoutingNotice';
import { Badge } from '@/Components/ui/badge';
import { useResidentTheme } from '@/Layouts/ResidentLayout';
import type { PublicConcern, Severity } from '@/Types';
import { translateTemplate } from '@/Lib/i18n';

const MapView = lazy(() => import('@/Components/maps/MapView'));

const severityVariant: Record<Severity, 'success' | 'secondary' | 'warning' | 'danger'> = {
    low: 'success',
    medium: 'secondary',
    high: 'warning',
    critical: 'danger',
};

const severityLabel: Record<Severity, string> = {
    low: 'Low',
    medium: 'Medium',
    high: 'High',
    critical: 'Critical',
};

type Props = {
    concern: PublicConcern & { reporter_name?: string; reporter_photo_url?: string | null; reporter_badge?: string | null };
};

export default function ConcernCard({ concern }: Props) {
    const theme = useResidentTheme();
    const [menuOpen, setMenuOpen] = useState(false);
    const [withdrawalOpen, setWithdrawalOpen] = useState(false);
    const [mapOpen, setMapOpen] = useState(false);
    const [updateExpanded, setUpdateExpanded] = useState(false);
    const hasMap = concern.lat != null && concern.lng != null;
    const hasExpandableUpdate = Boolean(
        concern.latest_update && (
            concern.latest_update.message.length > 140
            || concern.latest_update.prescriptive_steps?.length
            || concern.latest_update.estimated_duration
            || concern.latest_update.estimated_completion
        ),
    );

    useEffect(() => {
        if (!mapOpen) {
            return;
        }

        const closeOnEscape = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                setMapOpen(false);
            }
        };

        window.addEventListener('keydown', closeOnEscape);
        return () => window.removeEventListener('keydown', closeOnEscape);
    }, [mapOpen]);

    const handleWithdraw = (reason: string) => {
        setWithdrawalOpen(false);
        router.post(`/concerns/${concern.id}/withdrawal`, { reason }, { preserveScroll: true });
    };

    return (
        <article className={`overflow-hidden rounded-3xl border ${theme.cardBorder} ${theme.cardBg} shadow-sm transition-all hover:shadow-md w-full`}>
            <div className={`relative flex flex-col gap-3 border-b p-4 sm:flex-row sm:items-center sm:justify-between sm:p-5 ${theme.dividerColor}`}>
                <div className="flex min-w-0 items-center gap-3.5">
                    <UserAvatar
                        src={concern.reporter_photo_url}
                        name={concern.reporter_name}
                        fallback="ML"
                        className={`h-11 w-11 shrink-0 rounded-2xl border font-black shadow-2xs ${theme.badgeBg} ${theme.badgeText} ${theme.badgeBorder}`}
                    />
                    <div className="min-w-0 flex-1 pr-12 sm:pr-0">
                        <p className={`break-words text-sm font-black ${theme.textMain}`}>{concern.reporter_name ?? 'Verified Resident'}</p>
                        {concern.reporter_badge && (
                            <span title="Earned a Civic XP badge" className="mt-0.5 inline-flex max-w-full items-center gap-1 truncate text-[10px] font-bold text-emerald-700">
                                <Award className="h-3 w-3 shrink-0" />{concern.reporter_badge}
                            </span>
                        )}
                        <p className={`break-words text-xs font-black uppercase tracking-wider ${theme.primaryText} mt-0.5`}>{concern.category}</p>
                    </div>
                </div>
                <div className="flex flex-wrap items-center justify-start gap-2 sm:justify-end">
                    <Badge variant={severityVariant[concern.severity]} className="font-black px-3 py-1 rounded-xl">{severityLabel[concern.severity]} severity</Badge>
                    <span className={`text-xs font-bold px-3.5 py-1 rounded-xl border ${
                        concern.visibility === 'private'
                            ? 'border-purple-200 bg-purple-50 text-purple-700'
                            : `${theme.textMuted} bg-slate-100/70 ${theme.cardBorder}`
                    }`}>
                        {concern.visibility === 'private'                         ? 'Private Concern' : 'Public Concern'}
                    </span>
                    {concern.is_owner && (concern.can_edit || concern.can_withdraw || concern.withdrawal_pending) ? (
                        <div className="absolute right-4 top-4 z-10 sm:static">
                            <div className="relative">
                                <button
                                    type="button"
                                    onClick={() => setMenuOpen((open) => !open)}
                                    title="Report options"
                                    aria-label="Report options"
                                    aria-expanded={menuOpen}
                                    className={`rounded-2xl p-2.5 ${theme.textMuted} ${theme.hoverBg} hover:opacity-100 cursor-pointer transition-colors`}
                                >
                                    <MoreHorizontal className="h-5 w-5" />
                                </button>
                                {menuOpen && (
                                    <div className={`absolute right-0 top-12 z-10 w-56 max-w-[calc(100vw-2rem)] rounded-xl border ${theme.cardBorder} ${theme.cardBg} p-1.5 text-left shadow-xl space-y-0.5`}>
                                        {concern.can_edit && (
                                            <Link
                                                href={`/concerns/${concern.id}/edit`}
                                                onClick={() => setMenuOpen(false)}
                                                className={`block w-full rounded-xl px-3 py-2 text-left text-xs font-bold ${theme.textMain} ${theme.hoverBg}`}
                                            >
                                                Edit Report
                                            </Link>
                                        )}
                                        {concern.withdrawal_pending ? (
                                            <p className={`px-3 pb-2 text-[10px] leading-relaxed ${theme.textMuted}`}>
                                                Your request to remove this report is waiting for staff review. You can still see the report in your community feed.
                                            </p>
                                        ) : concern.can_withdraw && (
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setMenuOpen(false);
                                                    setWithdrawalOpen(true);
                                                }}
                                                className="flex w-full items-center gap-2 rounded-xl px-3 py-2 text-left text-xs font-bold text-amber-800 transition-colors hover:bg-amber-50"
                                            >
                                                <Archive className="h-4 w-4" />
                                                {concern.withdrawal_requires_review ? 'Ask to remove report' : 'Archive report'}
                                            </button>
                                        )}
                                    </div>
                                )}
                            </div>
                        </div>
                    ) : null}
                </div>
            </div>

            <div className="px-5 py-5 sm:px-8 space-y-3">
                <Link href={`/concerns/${concern.id}`} className={`block break-words text-lg font-black leading-snug ${theme.textMain} hover:opacity-80 transition-colors sm:text-xl`}>
                    {concern.title}
                </Link>
                
                <div className={`flex flex-col gap-2 text-xs sm:flex-row sm:flex-wrap sm:items-center sm:gap-6 ${theme.textMuted} font-semibold`}>
                    <div className="flex items-center gap-2">
                        <Calendar className="h-4 w-4 shrink-0 opacity-60" />
                        <span>Posted {concern.created_at}</span>
                    </div>
                    <div className="flex min-w-0 items-center gap-2">
                        <MapPin className="h-4 w-4 shrink-0 opacity-60" />
                        <span className="truncate">{concern.location_label}</span>
                        {hasMap && (
                            <button
                                type="button"
                                onClick={() => setMapOpen(true)}
                                className={`shrink-0 rounded-xl border px-2.5 py-1 text-[11px] font-black uppercase tracking-wider ${theme.cardBorder} ${theme.badgeBg} ${theme.primaryText} cursor-pointer`}
                            >
                                View map
                            </button>
                        )}
                    </div>
                </div>
            </div>

            {concern.is_owner && concern.category_rerouted && (
                <div className="px-5 pb-5 sm:px-8">
                    <ConcernCategoryRoutingNotice concern={concern} compact />
                </div>
            )}

            {mapOpen && hasMap && (
                <div
                    className="fixed inset-0 z-[80] flex items-center justify-center bg-slate-950/70 p-4 backdrop-blur-xs"
                    onClick={() => setMapOpen(false)}
                >
                    <div
                        role="dialog"
                        aria-modal="true"
                        aria-label={translateTemplate('Map for {title}', { title: concern.title })}
                        className={`w-full max-w-lg space-y-3 rounded-3xl border p-4 shadow-2xl ${theme.cardBorder} ${theme.cardBg}`}
                        onClick={(event) => event.stopPropagation()}
                    >
                        <div className="flex items-center justify-between gap-3">
                            <p className={`min-w-0 truncate text-sm font-black ${theme.textMain}`}>{concern.location_label}</p>
                            <button
                                type="button"
                                onClick={() => setMapOpen(false)}
                                aria-label="Close map"
                                className={`rounded-xl p-2 ${theme.textMuted} ${theme.hoverBg} cursor-pointer`}
                            >
                                <X className="h-4 w-4" />
                            </button>
                        </div>
                        <Suspense fallback={(
                            <div className={`flex h-72 items-center justify-center rounded-2xl ${theme.accentSurface} text-sm font-semibold ${theme.textMuted}`} role="status">
                                Loading map...
                            </div>
                        )}>
                            <MapView
                                center={[concern.lat as number, concern.lng as number]}
                                zoom={16}
                                pins={[{
                                    id: concern.id,
                                    lat: concern.lat as number,
                                    lng: concern.lng as number,
                                    title: concern.title,
                                    severity: concern.severity,
                                }]}
                                className="h-72"
                            />
                        </Suspense>
                    </div>
                </div>
            )}

            {concern.images && concern.images.length > 0 && (
                <div className={`${theme.inputBg} overflow-hidden px-5 py-4 sm:px-8`}>
                    <ConcernPhotoGallery images={concern.images} title={concern.title} />
                </div>
            )}

            <div className={`flex flex-wrap items-center justify-between gap-4 border-t ${theme.dividerColor} px-6 py-4 ${theme.accentSurface}`}>
                <ConcernVoteButtons
                    concernId={concern.id}
                    upvotes={concern.upvotes}
                    downvotes={concern.downvotes}
                    userVote={concern.user_vote ?? null}
                    compact
                />
                
                <div className="flex items-center gap-2">
                    {concern.is_owner && concern.has_pending_clarification && (
                        <Link
                            href={`/concerns/${concern.id}#concern-clarifications`}
                            className="inline-flex items-center gap-1.5 rounded-xl border border-amber-200 bg-amber-50 px-3 py-1.5 text-xs font-black text-amber-900 hover:bg-amber-100"
                        >
                            <MessageCircle className="h-3.5 w-3.5" />
                            Staff requested details
                        </Link>
                    )}
                    <span className={`text-xs font-black uppercase tracking-wider ${theme.cardBg} px-4 py-1.5 rounded-xl border ${theme.cardBorder} shadow-2xs ${theme.textMain}`}>
                        {concern.status.replace('_', ' ')}
                    </span>
                </div>
            </div>

            {concern.latest_update && (
                <div className={`border-t ${theme.dividerColor} p-3 sm:p-4 ${theme.accentSurface}`}>
                    <div className={`flex items-start gap-3 rounded-2xl border p-3 sm:p-3.5 ${theme.cardBg} ${theme.cardBorder} shadow-2xs`}>
                        <div className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-xl ${theme.primaryBg} text-xs font-black text-white shadow-2xs`}>
                            B
                        </div>
                        <div className="min-w-0 flex-1">
                            <p className={`text-[10px] font-black uppercase tracking-wider ${theme.primaryText}`}>
                                Official update
                                {` · ${concern.latest_update.label}`}
                                {concern.latest_update.at ? ` · ${concern.latest_update.at}` : ''}
                            </p>
                            <p className={`mt-1 text-xs font-semibold leading-relaxed ${theme.textMain} ${updateExpanded ? '' : 'line-clamp-2'}`}>
                                {concern.latest_update.message}
                            </p>
                            {updateExpanded && (
                                <>
                                    {concern.latest_update.prescriptive_steps && concern.latest_update.prescriptive_steps.length > 0 && (
                                        <div className="mt-2">
                                            <p className={`text-[11px] font-black ${theme.textMain}`}>AI-suggested response plan</p>
                                            <ol className={`mt-1 list-decimal space-y-1 pl-4 text-[11px] font-medium leading-relaxed ${theme.textMuted}`}>
                                                {concern.latest_update.prescriptive_steps.map((step, index) => (
                                                    <li key={`${index}-${step}`}>{step}</li>
                                                ))}
                                            </ol>
                                        </div>
                                    )}
                                    {(concern.latest_update.estimated_duration || concern.latest_update.estimated_completion) && (
                                        <p className={`mt-2 text-[11px] font-semibold ${theme.textMuted}`}>
                                            {concern.latest_update.estimated_duration && `Estimated duration: ${concern.latest_update.estimated_duration}`}
                                            {concern.latest_update.estimated_duration && concern.latest_update.estimated_completion && ' · '}
                                            {concern.latest_update.estimated_completion && `Target completion: ${concern.latest_update.estimated_completion}`}
                                            <span className="block">Estimate only; actual timing may vary.</span>
                                        </p>
                                    )}
                                </>
                            )}
                            <div className="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1">
                                {hasExpandableUpdate && (
                                    <button
                                        type="button"
                                        onClick={() => setUpdateExpanded((expanded) => !expanded)}
                                        aria-expanded={updateExpanded}
                                        className={`text-[11px] font-black ${theme.primaryText} hover:underline`}
                                    >
                                        {updateExpanded ? 'See less' : 'See more'}
                                    </button>
                                )}
                                <Link href={`/concerns/${concern.id}`} className={`text-[11px] font-bold ${theme.textMuted} hover:underline`}>
                                    View all updates
                                </Link>
                            </div>
                        </div>
                        <span className={`mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-xl ${theme.primaryText}`} aria-hidden="true">
                            <MessageCircle className="h-4 w-4" />
                        </span>
                    </div>
                </div>
            )}
            <WithdrawalRequestDialog
                open={withdrawalOpen}
                requiresReview={Boolean(concern.withdrawal_requires_review)}
                onClose={() => setWithdrawalOpen(false)}
                onSubmit={handleWithdraw}
            />
        </article>
    );
}
