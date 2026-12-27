import { Head, Link, router } from '@inertiajs/react';
import { Bell, CheckCheck, FileText, ClipboardList, CheckSquare } from 'lucide-react';
import { useState } from 'react';
import AdminLayout from '@/Layouts/AdminLayout';
import PageHeader from '@/Components/shared/PageHeader';
import EmptyState from '@/Components/shared/EmptyState';
import { Card, CardContent } from '@/Components/ui/card';
import { cn } from '@/Lib/utils';

interface Notification {
    id: string;
    event_type: string;
    title: string;
    body: string;
    sent_at: string;
    read: boolean;
    concern_id: string | null;
    mission_id: string | null;
    registration_id?: string | null;
    announcement_id?: string | null;
}

interface Props {
    notifications: Notification[];
    unread_count?: number;
    pagination?: { current_page: number; last_page: number; per_page: number; total: number };
    filters?: { filter: 'all' | 'unread'; per_page: number };
}

export default function Notifications(props: Props) {
    const { notifications, unread_count, pagination, filters } = props;
    const [filter, setFilter] = useState<'all' | 'unread'>(filters?.filter ?? 'all');
    const unreadCount = unread_count ?? notifications.filter((notification) => !notification.read).length;
    const visibleNotifications = notifications;

    const markAllRead = () => {
        router.post('/admin/notifications/read-all', {}, {
            preserveScroll: true,
            onSuccess: () => setFilter('all'),
        });
    };

    const setServerFilter = (next: 'all' | 'unread') => {
        setFilter(next);
        const params = new URLSearchParams();
        if (next === 'unread') params.set('filter', 'unread');
        router.replace({ url: `/admin/notifications${params.size ? `?${params.toString()}` : ''}`, preserveState: true, preserveScroll: true });
    };

    const visitPage = (page: number) => {
        const params = new URLSearchParams();
        if (filter === 'unread') params.set('filter', 'unread');
        if (page > 1) params.set('page', String(page));
        router.replace({ url: `/admin/notifications${params.size ? `?${params.toString()}` : ''}`, preserveState: true, preserveScroll: true });
    };

    return (
        <AdminLayout title="Command Center: Notifications">
            <Head title="Notifications" />

            <div className="w-full space-y-8 pb-16">
                <PageHeader 
                    title="Command Center Alerts" 
                    description="Resident Concerns and account changes, Concern reviews, Missions, announcements, and volunteer sign-ups."
                />

                <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white p-3">
                    <div className="flex items-center gap-2" role="group" aria-label="Filter notifications">
                        {(['all', 'unread'] as const).map((value) => (
                            <button
                                key={value}
                                type="button"
                                aria-pressed={filter === value}
                                onClick={() => setServerFilter(value)}
                                className={cn(
                                    'rounded-xl px-3 py-2 text-xs font-bold capitalize',
                                    filter === value ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100',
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
                        className="inline-flex items-center gap-2 rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-40"
                    >
                        <CheckCheck className="h-4 w-4" />
                        Mark all as read
                    </button>
                </div>

                {visibleNotifications.length === 0 ? (
                    <div className="rounded-3xl border border-slate-200/80 bg-white p-12 shadow-2xs">
                        <EmptyState 
                            title={notifications.length === 0 ? 'No alerts' : 'No unread alerts'}
                            description={notifications.length === 0
                                ? 'New resident, Concern, and Mission activity will appear here.'
                                : 'You have reviewed every notification in your inbox.'}
                        >
                            <Bell className="mx-auto mt-4 h-10 w-10 text-slate-300 animate-pulse" />
                        </EmptyState>
                    </div>
                ) : (
                    <div className="flex flex-col gap-4">
                        {visibleNotifications.map((notif) => {
                            let href = null;
                            let Icon = Bell;

                            if (notif.concern_id) {
                                href = `/admin/reports/${notif.concern_id}`;
                                Icon = FileText;
                            } else if (notif.mission_id) {
                                href = `/admin/missions/${notif.mission_id}`;
                                Icon = ClipboardList;
                            } else if (notif.registration_id) {
                                href = `/admin/verifications/${notif.registration_id}`;
                                Icon = CheckSquare;
                            } else if (notif.announcement_id) {
                                href = `/admin/announcements/${notif.announcement_id}/edit`;
                                Icon = ClipboardList;
                            }

                            const content = (
                                <Card 
                                    className={cn(
                                        "transition-all shadow-2xs rounded-3xl border-slate-200/80 hover:border-blue-300",
                                        !notif.read ? "border-blue-200 bg-blue-50/50 font-semibold" : "bg-white"
                                    )}
                                >
                                    <CardContent className="flex items-start gap-4 p-6 sm:p-7">
                                        <div className={cn(
                                            "mt-0.5 flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl font-bold shadow-2xs border",
                                            !notif.read ? "bg-blue-600 text-white border-blue-500" : "bg-slate-100 text-slate-600 border-slate-200"
                                        )}>
                                            <Icon className="h-5 w-5" />
                                        </div>
                                        <div className="flex-1 space-y-1.5">
                                            <div className="flex items-start justify-between gap-3">
                                                <p className={cn(
                                                    "text-sm font-bold",
                                                    !notif.read ? "text-slate-900" : "text-slate-700"
                                                )}>
                                                    {notif.title}
                                                </p>
                                                <span className="shrink-0 text-xs font-semibold text-slate-400">
                                                    {notif.sent_at}
                                                </span>
                                            </div>
                                            <p className={cn(
                                                "text-xs leading-relaxed",
                                                !notif.read ? "text-slate-800 font-medium" : "text-slate-500"
                                            )}>
                                                {notif.body}
                                            </p>
                                        </div>
                                    </CardContent>
                                </Card>
                            );

                            return href ? (
                                <Link key={notif.id} href={href} className="block group">
                                    {content}
                                </Link>
                            ) : (
                                <div key={notif.id}>
                                    {content}
                                </div>
                            );
                        })}
                    </div>
                )}
                {pagination && pagination.last_page > 1 && (
                    <nav className="flex items-center justify-between rounded-2xl border border-slate-200 bg-white p-3" aria-label="Notification pages">
                        <span className="text-xs font-bold text-slate-500">Page {pagination.current_page} of {pagination.last_page}</span>
                        <div className="flex gap-2">
                            <button type="button" disabled={pagination.current_page <= 1} onClick={() => visitPage(pagination.current_page - 1)} className="rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold disabled:opacity-40">Previous</button>
                            <button type="button" disabled={pagination.current_page >= pagination.last_page} onClick={() => visitPage(pagination.current_page + 1)} className="rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold disabled:opacity-40">Next</button>
                        </div>
                    </nav>
                )}
            </div>
        </AdminLayout>
    );
}