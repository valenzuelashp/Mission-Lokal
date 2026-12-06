import { Head, usePage } from '@inertiajs/react';
import { AlertCircle, Activity, CheckCircle2, ClipboardList, Search, UserRoundCheck, X } from 'lucide-react';
import { useMemo, useState } from 'react';
import PersonnelMissionTable from '@/Components/personnel/PersonnelMissionTable';
import EmptyState from '@/Components/shared/EmptyState';
import PersonnelLayout from '@/Layouts/PersonnelLayout';
import { cn } from '@/Lib/utils';
import { personnelDepartments, type PersonnelDepartmentKey } from '@/Lib/personnelDepartments';
import type { PageProps, PersonnelMissionsPageProps } from '@/Types';

type FilterKey = 'all' | 'mine' | 'active' | 'in_progress' | 'completed' | 'overdue';

const tabs: { key: FilterKey; label: string }[] = [
    { key: 'all', label: 'All missions' },
    { key: 'mine', label: 'Assigned to me' },
    { key: 'active', label: 'Team active work' },
    { key: 'in_progress', label: 'In Progress' },
    { key: 'completed', label: 'Completed' },
    { key: 'overdue', label: 'Overdue' },
];

export default function Index({ missions = [] }: Partial<PersonnelMissionsPageProps>) {
    const { flash, personnel_department: personnelDepartment } = usePage<PageProps>().props;
    const [filter, setFilter] = useState<FilterKey>('active');
    const [search, setSearch] = useState('');
    const departmentTheme = personnelDepartment?.value
        ? personnelDepartments[personnelDepartment.value as PersonnelDepartmentKey]
        : null;
    const accent = departmentTheme?.theme.accent ?? 'bg-blue-700';
    const accentHover = departmentTheme?.theme.accentHover ?? 'hover:bg-blue-800';
    const border = departmentTheme?.theme.border ?? 'border-blue-200';
    const foreground = departmentTheme?.theme.text ?? 'text-blue-800';
    const mine = missions.filter((mission) => mission.is_assigned !== false).length;
    const activeCount = missions.filter((mission) => ['assigned', 'acknowledged', 'in_progress', 'completed'].includes(mission.status)).length;
    const completedCount = missions.filter((mission) => mission.status === 'verified').length;
    const counts: Record<FilterKey, number> = {
        all: missions.length,
        mine,
        active: activeCount,
        in_progress: missions.filter((mission) => mission.status === 'in_progress').length,
        completed: completedCount,
        overdue: missions.filter((mission) => mission.is_overdue && !['completed', 'verified', 'cancelled'].includes(mission.status)).length,
    };

    const filtered = useMemo(() => {
        return missions.filter((m) => {
            const matchesFilter = filter === 'all'
                || (filter === 'mine' && m.is_assigned !== false)
                || (filter === 'active' && ['assigned', 'acknowledged', 'in_progress', 'completed'].includes(m.status))
                || (filter === 'overdue' && Boolean(m.is_overdue) && !['completed', 'verified', 'cancelled'].includes(m.status))
                || (filter === 'completed' && m.status === 'verified')
                || (filter === 'in_progress' && m.status === 'in_progress');
            if (!matchesFilter) return false;

            const query = search.trim().toLocaleLowerCase();
            return !query || [m.id, m.display_id ?? '', m.title, m.location]
                .some((value) => value.toLocaleLowerCase().includes(query));
        });
    }, [missions, filter, search]);

    const overdue = missions.filter(
        (m) => m.is_overdue && !['completed', 'verified', 'cancelled'].includes(m.status),
    ).length;

    return (
        <PersonnelLayout title="Mission-Lokal Personnel: Missions" showDepartmentHero>
            <Head title="Department missions" />

            {flash.success && (
                <div className="flex items-center gap-3 rounded-2xl border border-emerald-200 bg-emerald-50 px-6 py-4 text-xs font-bold text-emerald-900 shadow-2xs">
                    <AlertCircle className="h-5 w-5 shrink-0 text-emerald-600" />
                    {flash.success}
                </div>
            )}

            {overdue > 0 && (
                <div className="flex items-center gap-3 rounded-2xl border border-rose-200 bg-rose-50 px-6 py-4 text-xs font-bold text-rose-900 shadow-2xs">
                    <AlertCircle className="h-5 w-5 shrink-0 text-rose-600" />
                    <p className="leading-relaxed"><strong className="font-black">{overdue}</strong> mission{overdue > 1 ? 's are' : ' is'} overdue. Please review the due dates.</p>
                </div>
            )}

            <section className="grid grid-cols-2 gap-3 xl:grid-cols-4">
                {[
                    { label: 'Department missions', value: missions.length, icon: ClipboardList, detail: 'All missions for your department', filter: 'all' as FilterKey },
                    { label: 'Active work', value: activeCount, icon: Activity, detail: 'Open, in progress, or pending verification', filter: 'active' as FilterKey },
                    { label: 'Assigned to me', value: mine, icon: UserRoundCheck, detail: 'Work assigned to you', filter: 'mine' as FilterKey },
                    { label: 'Completed', value: completedCount, icon: CheckCircle2, detail: 'Verified by an administrator', filter: 'completed' as FilterKey },
                ].map((stat) => (
                    <button
                        key={stat.label}
                        type="button"
                        aria-pressed={filter === stat.filter}
                        onClick={() => setFilter(stat.filter)}
                        className={cn(
                            'flex min-w-0 cursor-pointer flex-col items-start gap-2 rounded-2xl border bg-white/90 p-3 text-left shadow-sm transition hover:-translate-y-0.5 hover:shadow-md focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600 sm:flex-row sm:items-center sm:gap-3 sm:p-4',
                            border,
                            filter === stat.filter && 'ring-2 ring-blue-500/30',
                        )}
                    >
                        <div className={cn('flex h-11 w-11 shrink-0 items-center justify-center rounded-xl text-white shadow-sm', accent)}>
                            <stat.icon className="h-5 w-5" />
                        </div>
                        <div className="min-w-0">
                            <p className="text-2xl font-black leading-none text-slate-900">{stat.value}</p>
                            <p className={cn('mt-1 text-[11px] font-black uppercase tracking-wide', foreground)}>{stat.label}</p>
                            <p className="mt-0.5 text-[10px] font-medium text-slate-500">{stat.detail}</p>
                        </div>
                    </button>
                ))}
            </section>

            <section aria-label="Department missions" className="min-w-0 w-full space-y-4 rounded-3xl border border-slate-200/80 bg-white p-4 shadow-sm sm:p-6">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h2 className="text-sm font-black text-slate-900">Department missions</h2>
                        <p className="mt-1 text-xs text-slate-500">Search your department’s missions or show only missions assigned to you.</p>
                    </div>
                    <label className="relative block w-full sm:max-w-sm">
                        <span className="sr-only">Search missions</span>
                        <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" aria-hidden="true" />
                        <input
                            type="search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder="Search ID, report, or location"
                            className="h-11 w-full rounded-xl border border-slate-200 bg-slate-50 pl-9 pr-10 text-sm outline-none transition focus:border-blue-500 focus:bg-white focus:ring-2 focus:ring-blue-500/20"
                        />
                        {search && (
                            <button
                                type="button"
                                aria-label="Clear mission search"
                                onClick={() => setSearch('')}
                                className="absolute right-2 top-1/2 -translate-y-1/2 rounded-lg p-1.5 text-slate-500 hover:bg-slate-200 focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-600"
                            >
                                <X className="h-4 w-4" aria-hidden="true" />
                            </button>
                        )}
                    </label>
                </div>

                <div className="overflow-x-auto pb-1">
                    <div role="group" aria-label="Filter missions" className="flex w-max gap-2 sm:w-auto sm:flex-wrap">
                        {tabs.map((tab) => (
                            <button
                                key={tab.key}
                                type="button"
                                aria-pressed={filter === tab.key}
                                onClick={() => setFilter(tab.key)}
                                className={cn(
                                    'rounded-2xl border px-4 py-2.5 text-xs font-black shadow-2xs transition-all',
                                    filter === tab.key
                                        ? cn(accent, 'text-white shadow-md', accentHover)
                                        : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50',
                                )}
                            >
                                {tab.label}
                                <span className="ml-2 font-mono text-[10px] opacity-85">({counts[tab.key]})</span>
                            </button>
                        ))}
                    </div>
                </div>

                <div className="flex items-center justify-between gap-3 border-b border-slate-100 pb-3 text-xs font-bold text-slate-500">
                    <span aria-live="polite">Showing {filtered.length} {filtered.length === 1 ? 'mission' : 'missions'} · {mine} assigned to you</span>
                    {(filter !== 'active' || search) && (
                        <button
                            type="button"
                            onClick={() => { setFilter('active'); setSearch(''); }}
                            className="shrink-0 font-black text-blue-700 hover:underline"
                        >
                            Reset
                        </button>
                    )}
                </div>

                {filtered.length === 0 ? (
                    <EmptyState
                        title={search ? 'No matching missions' : filter === 'mine' ? 'No missions assigned to you' : 'No missions in this view'}
                        description={search ? 'Try another mission ID, Concern title, or location.' : 'Choose another filter or wait for a new mission.'}
                    />
                ) : (
                    <PersonnelMissionTable missions={filtered} />
                )}
            </section>
        </PersonnelLayout>
    );
}
