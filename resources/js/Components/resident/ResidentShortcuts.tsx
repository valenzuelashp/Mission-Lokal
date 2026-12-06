import { Link } from '@inertiajs/react';
import { BookOpen, CalendarDays, FileText, Home, Megaphone, ScrollText, User } from 'lucide-react';
import ResidentLogoutButton from '@/Components/resident/ResidentLogoutButton';
import UserAvatar from '@/Components/shared/UserAvatar';
import { Card, CardContent } from '@/Components/ui/card';
import { useAuth } from '@/Hooks/usePageProps';
import { useActivePath } from '@/Hooks/useActivePath';
import { useResidentTheme } from '@/Layouts/ResidentLayout';
import { cn } from '@/Lib/utils';
import { translate } from '@/Lib/i18n';

const shortcuts = [
    { href: '/feed', label: 'Community', icon: Home },
    { href: '/announcements', label: 'Announcements', icon: Megaphone },
    { href: '/calendar', label: 'Events', icon: CalendarDays },
    { href: '/blotter/new', label: 'File Blotter Case', icon: FileText },
    { href: '/library', label: 'Resource Library', icon: BookOpen },
    { href: '/documents', label: 'Certificates', icon: ScrollText },
    { href: '/profile', label: 'Profile', icon: User },
];

export default function ResidentShortcuts() {
    const theme = useResidentTheme();
    const { user } = useAuth();
    const { isActive } = useActivePath();
    const fullName = user ? `${user.first_name} ${user.last_name}` : 'Resident Account';

    return (
        <div className="space-y-5 w-full">
            <Link href="/profile" className="block group">
                <Card className={`border ${theme.cardBorder} ${theme.cardBg} shadow-sm transition-all hover:shadow-md rounded-3xl overflow-hidden`}>
                    <CardContent className="flex items-center gap-4 p-5">
                        <UserAvatar
                            src={user?.profile_photo_url}
                            name={user?.first_name}
                            fallback="R"
                            className={`h-12 w-12 shrink-0 rounded-2xl text-xs font-black text-white shadow-2xl transition-transform group-hover:scale-105 ${theme.primaryBg}`}
                        />
                        <div className="min-w-0">
                            <p className={`truncate text-sm font-black ${theme.textMain} transition-colors`}>{fullName}</p>
                            <p className={`text-xs font-black ${theme.primaryText} mt-0.5`}>{user?.civic_xp ?? 0} Civic XP</p>
                        </div>
                    </CardContent>
                </Card>
            </Link>

            <Card className={`border ${theme.cardBorder} ${theme.cardBg} shadow-sm rounded-3xl overflow-hidden`}>
                <CardContent className="p-3 space-y-1.5">
                    <p className={`px-4 py-2.5 text-[10px] font-black uppercase tracking-widest ${theme.textMuted}`}>
                        {translate('Quick links')}
                    </p>
                    {shortcuts.map((item) => {
                        const active = isActive(item.href);
                        return (
                            <Link
                                key={item.href}
                                href={item.href}
                                className={cn(
                                    'flex items-center gap-3.5 rounded-2xl px-4 py-3 text-xs font-black transition-all',
                                    active 
                                        ? `${theme.primaryBg} text-white shadow-md translate-x-1` 
                                        : `${theme.textMuted} ${theme.hoverBg} hover:opacity-100`,
                                )}
                            >
                                <item.icon className={cn('h-4 w-4 shrink-0', active ? 'text-white' : 'opacity-60')} />
                                <span>{translate(item.label)}</span>
                            </Link>
                        );
                    })}
                    <div className={`mt-3 border-t ${theme.dividerColor} pt-2`}>
                        <ResidentLogoutButton />
                    </div>
                </CardContent>
            </Card>
        </div>
    );
}