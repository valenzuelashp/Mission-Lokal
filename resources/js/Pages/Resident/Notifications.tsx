import { Head, Link, router } from '@inertiajs/react';
import { Bell, CheckCheck, FileText, ShieldAlert } from 'lucide-react';
import { useState } from 'react';
import ResidentLayout from '@/Layouts/ResidentLayout';
import PageHeader from '@/Components/shared/PageHeader';
import EmptyState from '@/Components/shared/EmptyState';
import { useResidentTheme } from '@/Layouts/ResidentLayout';
import { cn } from '@/Lib/utils';

interface Notification {
    id: string;
    event_type: string;
    title: string;
    body: string;
    sent_at: string;
    read: boolean;
    concern_id: string | null;
    blotter_id: string | null;
    announcement_id: string | null;
}

interface Props {
    notifications: Notification[];
}

export default function Notifications({ notifications }: Props) {
    const theme = useResidentTheme();
    const [filter, setFilter] = useState<'all' | 'unread'>('all');
    const unreadCount = notifications.filter((notification) => !notification.read).length;
    const visibleNotifications = filter === 'unread'
        ? notifications.filter((notification) => !notification.read)
        : notifications;

    const markAllRead = () => {
        router.post('/notifications/read-all', {}, {
            preserveScroll: true,
            onSuccess: () => setFilter('all'),
        });
    };

    return (
        <ResidentLayout wide>
            <Head title="Notifications" />

            <div className="w-full space-y-4">
                <PageHeader
                    title="Notifications"
                    description="Concern and blotter updates, account notices, volunteer calls, and announcements."
                />

                <div className={`flex flex-wrap items-center justify-between gap-3 rounded-2xl border p-3 ${theme.cardBorder} ${theme.cardBg}`}>
                    <div className="flex items-center gap-2" role="group" aria-label="Filter notifications">
                        {(['all', 'unread'] as const).map((value) => (
                            <button
                                key={value}
                                type="button"
                                aria-pressed={filter === value}
                                onClick={() => setFilter(value)}
                                className={cn(
                                    'rounded-xl px-3 py-2 text-xs font-bold capitalize',
                                    filter === value
                                        ? `${theme.primaryBg} text-white`
                                        : `${theme.textMuted} ${theme.hoverBg}`,
                                )}
                            >
                                {value === 'all' ? `All (${notifications.length})` : `Unread (${unreadCount})`}
                            </button>
                        ))}
                    </div>
                    <button
                        type="button"
                        onClick={markAllRead}
                        disabled={unreadCount === 0}
                        className={`inline-flex items-center gap-2 rounded-xl border px-3 py-2 text-xs font-bold ${theme.badgeBorder} ${theme.textMain} ${theme.hoverBg} disabled:cursor-not-allowed disabled:opacity-40`}
                    >
                        <CheckCheck className="h-4 w-4" />
                        Mark all as read
                    </button>
                </div>

                {visibleNotifications.length === 0 ? (
                    <div className={`rounded-2xl border p-6 shadow-2xs ${theme.cardBorder} ${theme.cardBg}`}>
                        <EmptyState
                            title={notifications.length === 0 ? 'No alerts' : 'No unread alerts'}
                            description={notifications.length === 0
                                ? 'Concern updates, direct messages, account notices, and announcements will appear here.'
                                : 'You have reviewed every notification in your inbox.'}
                        >
                            <Bell className={`mx-auto mt-4 h-8 w-8 ${theme.primaryText}`} />
                        </EmptyState>
                    </div>
                ) : (
                    <ul className="space-y-2">
                        {visibleNotifications.map((notif) => {
                            const href = notif.concern_id
                                ? `/concerns/${notif.concern_id}`
                                : notif.blotter_id
                                  ? '/blotters'
                                  : notif.announcement_id
                                    ? `/announcements/${notif.announcement_id}`
                                  : null;
                            const Icon = notif.concern_id ? FileText : notif.blotter_id ? ShieldAlert : notif.announcement_id ? FileText : Bell;

                            const content = (
                                <span className="flex items-start gap-3">
                                    <span
                                        className={cn(
                                            'mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-xl border',
                                            !notif.read
                                                ? `${theme.badgeBorder} ${theme.primaryBg}`
                                                : `${theme.badgeBorder} ${theme.badgeBg} ${theme.badgeText}`,
                                        )}
                                    >
                                        <Icon className="h-4 w-4" />
                                    </span>
                                    <span className="min-w-0 flex-1">
                                        <span className="flex items-start justify-between gap-2">
                                            <span className={cn('text-xs font-black', notif.read ? theme.textMuted : theme.textMain)}>
                                                {notif.title}
                                            </span>
                                            <span className={`shrink-0 text-[10px] font-semibold ${theme.textMuted}`}>
                                                {notif.sent_at}
                                            </span>
                                        </span>
                                        <span className={`mt-1 block text-[11px] font-medium leading-relaxed ${theme.textMuted}`}>
                                            {notif.body}
                                        </span>
                                    </span>
                                </span>
                            );

                            const className = cn(
                                'block w-full rounded-2xl border px-3 py-3 text-left transition-colors',
                                notif.read ? `${theme.cardBorder} ${theme.cardBg}` : `${theme.badgeBorder} ${theme.accentSurface}`,
                            );

                            return (
                                <li key={notif.id}>
                                    {href ? (
                                        <Link href={href} className={className}>
                                            {content}
                                        </Link>
                                    ) : (
                                        <div className={className}>{content}</div>
                                    )}
                                    {['report_false_spam_decision', 'report_possible_spam_warning'].includes(notif.event_type) && notif.concern_id && (
                                        <Link
                                            href={`/report-appeal?concern_id=${encodeURIComponent(notif.concern_id)}`}
                                            className="mt-2 inline-flex rounded-lg bg-amber-100 px-3 py-2 text-xs font-bold text-amber-950 hover:bg-amber-200"
                                        >
                                            Appeal this decision
                                        </Link>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                )}
            </div>
        </ResidentLayout>
    );
}