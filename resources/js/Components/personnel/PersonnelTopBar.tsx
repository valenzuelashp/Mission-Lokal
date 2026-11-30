import { Bell, Menu } from 'lucide-react';
import { Button } from '@/Components/ui/button';
import { Link, usePage } from '@inertiajs/react';
import type { PageProps } from '@/Types';
import ThemeToggle from '@/Components/shared/ThemeToggle';

type Props = {
    title: string;
    subtitle?: string;
    onMenuClick?: () => void;
};

export default function PersonnelTopBar({ title, subtitle, onMenuClick }: Props) {
    const shortTitle = title.includes(':') ? title.split(':').pop()?.trim() ?? title : title;
    const unread = Number(usePage<PageProps>().props.unread_count ?? 0);

    return (
        <header className="glass-panel sticky top-0 z-30 flex shrink-0 items-center justify-between gap-2 border-b border-slate-200/80 bg-white/90 px-4 py-3 backdrop-blur-md sm:gap-3 sm:px-8 sm:py-4">
            <div className="flex min-w-0 flex-1 items-center gap-2 sm:gap-4">
                <Button variant="outline" size="icon" aria-label="Open personnel navigation" className="shrink-0 lg:hidden border-slate-200 rounded-2xl h-11 w-11" onClick={onMenuClick}>
                    <Menu className="h-5 w-5 text-slate-700" />
                </Button>
                <div className="min-w-0">
                    <h1 className="truncate text-base font-black tracking-tight text-slate-900 sm:text-xl">
                        <span className="sm:hidden">{shortTitle}</span>
                        <span className="hidden sm:inline">{title}</span>
                    </h1>
                    <p title={subtitle} className="mt-0.5 truncate text-[10px] font-bold text-slate-500 sm:text-[11px]">{subtitle || 'Field Unit Command & Execution Portal'}</p>
                </div>
            </div>

            <div className="flex shrink-0 items-center gap-1.5 sm:gap-3">
                <ThemeToggle />
                
                <Button variant="outline" size="icon" className="relative border-slate-200 hover:bg-slate-50 rounded-2xl h-10 w-10" asChild>
                    <Link href="/personnel/notifications" aria-label="Personnel notifications">
                        <Bell className="h-4 w-4 text-slate-700" />
                        {unread > 0 && (
                            <span className="absolute -right-1 -top-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-emerald-600 px-1 text-[10px] font-black text-white shadow-2xs">
                                {unread > 99 ? '99+' : unread}
                            </span>
                        )}
                    </Link>
                </Button>

            </div>
        </header>
    );
}
