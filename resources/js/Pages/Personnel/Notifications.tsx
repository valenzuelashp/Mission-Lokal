import { Head, Link, router } from '@inertiajs/react';
import { Bell, CheckCheck, ClipboardList } from 'lucide-react';
import { useState } from 'react';
import PersonnelLayout from '@/Layouts/PersonnelLayout';
import PageHeader from '@/Components/shared/PageHeader';
import EmptyState from '@/Components/shared/EmptyState';
import { Card, CardContent } from '@/Components/ui/card';
import { cn } from '@/Lib/utils';
import type { PersonnelNotificationsPageProps } from '@/Types';

export default function Notifications({ notifications = [] }: Partial<PersonnelNotificationsPageProps>) {
    const [filter, setFilter] = useState<'all' | 'unread'>('all');
    const unreadCount = notifications.filter((notification) => !notification.read).length;
    const visibleNotifications = filter === 'unread'
        ? notifications.filter((notification) => !notification.read)
        : notifications;

    const markAllRead = () => {
        router.post('/personnel/notifications/read-all', {}, {
            preserveScroll: true,
            onSuccess: () => setFilter('all'),
        });
    };

    return (
        <PersonnelLayout title="Mission-Lokal Personnel: Notifications">
            <Head title="Personnel Notifications" />

            <div className="w-full space-y-6 pb-16 max-w-4xl mx-auto">
                <PageHeader 
                    title="Field Notifications Inbox" 
                    description="Mission assignments, review outcomes, shift handovers, and account updates."
                />

                <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white p-3">
                    <div className="flex items-center gap-2" role="group" aria-label="Filter notifications">
                        {(['all', 'unread'] as const).map((value) => (
                            <button
                                key={value}
                                type="button"
                                aria-pressed={filter === value}
                                onClick={() => setFilter(value)}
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
                    <div className="rounded-3xl border border-slate-200/80 bg-white p-8 shadow-2xs">
                        <EmptyState 
                            title={notifications.length === 0 ? 'No alerts' : 'No unread alerts'}
                            description={notifications.length === 0
                                ? 'Mission assignments, status changes, and account notices will appear here.'
                                : 'You have reviewed every notification in your inbox.'}
                        >
                            <Bell className="mx-auto mt-4 h-12 w-12 text-slate-300 animate-pulse" />
                        </EmptyState>
                    </div>
                ) : (
                    <div className="flex flex-col gap-4">
                        {visibleNotifications.map((item) => {
                            let href = item.mission_id ? `/personnel/missions/${item.mission_id}` : null;
                            let Icon = ClipboardList;

                            const content = (
                                <Card 
                                    className={cn(
                                        "transition-all shadow-2xs rounded-3xl border-slate-200/80 hover:border-blue-300 overflow-hidden",
                                        !item.read ? "border-blue-200 bg-blue-50/40 font-semibold" : "bg-white"
                                    )}
                                >
                                    <CardContent className="flex items-start gap-4 p-5 sm:p-6">
                                        <div className={cn(
                                            "mt-0.5 flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl font-black shadow-2xs border",
                                            !item.read ? "bg-blue-700 text-white border-blue-600" : "bg-slate-100 text-slate-600 border-slate-200"
                                        )}>
                                            <Icon className="h-5 w-5" />
                                        </div>
                                        <div className="min-w-0 flex-1 space-y-1.5 break-words">
                                            <div className="flex flex-col items-start gap-1 sm:flex-row sm:justify-between sm:gap-3">
                                                <p className={cn(
                                                    "text-sm font-black",
                                                    !item.read ? "text-slate-900" : "text-slate-800"
                                                )}>
                                                    {item.title}
                                                </p>
                                                <span className="shrink-0 text-xs font-semibold text-muted-foreground">
                                                    {item.sent_at}
                                                </span>
                                            </div>
                                            <p className={cn(
                                                "text-xs leading-relaxed",
                                                !item.read ? "text-slate-800 font-medium" : "text-muted-foreground"
                                            )}>
                                                {item.body}
                                            </p>
                                        </div>
                                    </CardContent>
                                </Card>
                            );

                            return href ? (
                                <Link key={item.id} href={href} className="block group">
                                    {content}
                                </Link>
                            ) : (
                                <div key={item.id}>
                                    {content}
                                </div>
                            );
                        })}
                    </div>
                )}
            </div>
        </PersonnelLayout>
    );
}
