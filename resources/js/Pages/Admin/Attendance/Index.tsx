import { Head, router, useForm } from '@inertiajs/react';
import { CalendarClock, Check, Clock3, UsersRound, X } from 'lucide-react';
import { FormEvent, useEffect } from 'react';
import { Button } from '@/Components/ui/button';
import { Label } from '@/Components/ui/label';
import AdminLayout from '@/Layouts/AdminLayout';

type PersonnelRow = {
    id: string;
    name: string;
    department: string | null;
    role: string | null;
    active: boolean;
    shift_scheduled: boolean;
    schedule: {
        label: string;
        shift_code: string | null;
        days_of_week: number[];
        starts_at: string;
        ends_at: string;
        effective_from: string;
    } | null;
    schedule_history: {
        label: string;
        starts_at: string;
        ends_at: string;
        effective_from: string;
        effective_until: string | null;
    }[];
    status: string;
    checked_in_at: string | null;
    checked_out_at: string | null;
};

type ScheduleRequest = {
    id: string;
    name: string;
    department: string | null;
    role: string | null;
    label: string;
    shift_code: string | null;
    days_of_week: number[];
    starts_at: string;
    ends_at: string;
    effective_from: string;
    reason: string;
    created_at: string | null;
};

const weekdays = [
    { value: 1, label: 'Mon' },
    { value: 2, label: 'Tue' },
    { value: 3, label: 'Wed' },
    { value: 4, label: 'Thu' },
    { value: 5, label: 'Fri' },
    { value: 6, label: 'Sat' },
    { value: 7, label: 'Sun' },
];

export default function AttendanceIndex({
    personnel = [],
    requests = [],
    shift_options = [],
    today,
    pagination,
}: {
    personnel: PersonnelRow[];
    requests: ScheduleRequest[];
    shift_options: { value: string; label: string }[];
    today: string;
    pagination?: { current_page: number; last_page: number; per_page: number; total: number };
}) {
    useEffect(() => {
        const timer = window.setInterval(() => {
            router.reload({ only: ['personnel', 'requests', 'today'], replace: true });
        }, 30000);

        return () => window.clearInterval(timer);
    }, []);

    const schedule = useForm({
        personnel_id: '',
        label: '',
        shift_code: '',
        days_of_week: [1, 2, 3, 4, 5],
        starts_at: '08:00',
        ends_at: '17:00',
        effective_from: new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' }),
    });
    const selected = personnel.find((member) => member.id === schedule.data.personnel_id);

    const assignSchedule = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        schedule.post('/admin/attendance/schedules', { preserveScroll: true, onSuccess: () => schedule.reset('label', 'shift_code') });
    };

    const resolveRequest = (id: string, decision: 'approve' | 'reject') => {
        router.post(`/admin/attendance/requests/${id}/resolve`, { decision }, { preserveScroll: true });
    };

    return (
        <AdminLayout>
            <Head title="Personnel Attendance" />
            <div className="space-y-6">
                <div>
                    <p className="flex items-center gap-2 text-xs font-black uppercase tracking-wider text-blue-700">
                        <CalendarClock className="h-4 w-4" /> Workforce
                    </p>
                    <h1 className="mt-2 text-2xl font-black text-slate-900">Attendance & schedules</h1>
                    <p className="mt-1 text-sm text-slate-600">{today} · Attendance is based on personnel check-in, not account activity.</p>
                </div>

                <section className="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm">
                    <div className="flex items-center gap-3 border-b border-slate-100 p-5">
                        <UsersRound className="h-5 w-5 text-blue-700" />
                        <div>
                            <h2 className="font-black text-slate-900">Today’s personnel status</h2>
                            <p className="text-xs text-slate-500">No schedule and rest-day statuses are distinct from not checked in.</p>
                        </div>
                    </div>
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[760px] text-left text-xs">
                            <thead className="bg-slate-50 text-[10px] uppercase tracking-wider text-slate-500">
                                <tr>
                                    <th className="px-5 py-3">Personnel</th>
                                    <th className="px-5 py-3">Schedule</th>
                                    <th className="px-5 py-3">Status</th>
                                    <th className="px-5 py-3">Check-in/out</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {personnel.map((member) => (
                                    <tr key={member.id}>
                                        <td className="px-5 py-4">
                                            <p className="font-bold text-slate-900">{member.name}</p>
                                            <p className="mt-1 text-[10px] text-slate-500">{member.department} · {member.role}</p>
                                        </td>
                                        <td className="px-5 py-4 text-slate-700">
                                            {member.schedule ? (
                                                <>
                                                    <p className="font-semibold">{member.schedule.label}</p>
                                                    <p className="mt-1 text-[10px] text-slate-500">{member.schedule.starts_at}–{member.schedule.ends_at}</p>
                                                    {member.schedule_history.length > 1 && (
                                                        <details className="mt-1">
                                                            <summary className="cursor-pointer text-[10px] font-semibold text-blue-700">Schedule history</summary>
                                                            <div className="mt-2 space-y-1">
                                                                {member.schedule_history.map((entry, index) => (
                                                                    <p key={`${entry.effective_from}-${index}`} className="text-[10px] text-slate-500">
                                                                        {entry.label} · {entry.starts_at}–{entry.ends_at} · {entry.effective_from} to {entry.effective_until ?? 'current'}
                                                                    </p>
                                                                ))}
                                                            </div>
                                                        </details>
                                                    )}
                                                </>
                                            ) : <span className="text-slate-400">Not assigned</span>}
                                        </td>
                                        <td className="px-5 py-4">
                                            <span className={`rounded-full px-2.5 py-1 text-[10px] font-black ${member.status === 'On duty' ? 'bg-emerald-50 text-emerald-700' : member.status === 'Not checked in' ? 'bg-amber-50 text-amber-700' : 'bg-slate-100 text-slate-600'}`}>
                                                {member.status}
                                            </span>
                                            {!member.active && <span className="ml-2 text-[10px] font-semibold text-rose-600">Inactive account</span>}
                                        </td>
                                        <td className="px-5 py-4 text-slate-600">
                                            {member.checked_in_at ? `In ${member.checked_in_at}` : '—'}
                                            {member.checked_out_at ? ` · Out ${member.checked_out_at}` : ''}
                                        </td>
                                    </tr>
                                ))}
                                {!personnel.length && <tr><td colSpan={4} className="px-5 py-8 text-center text-slate-500">No personnel accounts found.</td></tr>}
                            </tbody>
                        </table>
                    </div>
                    {pagination && pagination.last_page > 1 && (
                        <nav className="flex items-center justify-between border-t border-slate-100 px-5 py-4" aria-label="Attendance pages">
                            <span className="text-xs font-bold text-slate-500">Page {pagination.current_page} of {pagination.last_page}</span>
                            <div className="flex gap-2">
                                <button type="button" disabled={pagination.current_page <= 1} onClick={() => router.replace({ url: `/admin/attendance?page=${pagination.current_page - 1}`, preserveState: true, preserveScroll: true })} className="rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold disabled:opacity-40">Previous</button>
                                <button type="button" disabled={pagination.current_page >= pagination.last_page} onClick={() => router.replace({ url: `/admin/attendance?page=${pagination.current_page + 1}`, preserveState: true, preserveScroll: true })} className="rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold disabled:opacity-40">Next</button>
                            </div>
                        </nav>
                    )}
                </section>

                <section className="grid gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(22rem,0.8fr)]">
                    <div className="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
                        <h2 className="text-lg font-black text-slate-900">Assign a schedule</h2>
                        <p className="mt-1 text-xs leading-relaxed text-slate-600">
                            Assign role-appropriate hours and workdays. Tanod shifts use the established 24/7 rotation.
                        </p>
                        <form onSubmit={assignSchedule} className="mt-5 space-y-4">
                            <div>
                                <Label htmlFor="roster-personnel">Personnel</Label>
                                <select
                                    id="roster-personnel"
                                    required
                                    value={schedule.data.personnel_id}
                                    onChange={(event) => {
                                        const member = personnel.find((item) => item.id === event.target.value);
                                        schedule.setData({
                                            ...schedule.data,
                                            personnel_id: event.target.value,
                                            label: member?.role ?? '',
                                            shift_code: '',
                                            days_of_week: member?.shift_scheduled ? [1, 2, 3, 4, 5, 6, 7] : [1, 2, 3, 4, 5],
                                            effective_from: member?.schedule
                                                ? new Date(new Date(`${new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' })}T12:00:00+08:00`).getTime() + 86400000)
                                                    .toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' })
                                                : new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' }),
                                        });
                                    }}
                                    className="mt-1 h-11 w-full rounded-xl border border-slate-300 bg-white px-3 text-sm"
                                >
                                    <option value="">Select personnel</option>
                                    {personnel.map((member) => <option key={member.id} value={member.id}>{member.name} · {member.department}</option>)}
                                </select>
                                {schedule.errors.personnel_id && <p className="mt-1 text-xs text-rose-700">{schedule.errors.personnel_id}</p>}
                            </div>

                            {selected?.shift_scheduled ? (
                                <div>
                                    <Label htmlFor="roster-shift">Tanod shift</Label>
                                    <select id="roster-shift" required value={schedule.data.shift_code} onChange={(event) => schedule.setData('shift_code', event.target.value)} className="mt-1 h-11 w-full rounded-xl border border-slate-300 bg-white px-3 text-sm">
                                        <option value="">Select shift</option>
                                        {shift_options.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
                                    </select>
                                    {schedule.errors.shift_code && <p className="mt-1 text-xs text-rose-700">{schedule.errors.shift_code}</p>}
                                </div>
                            ) : selected ? (
                                <>
                                    <div>
                                        <Label htmlFor="roster-label">Schedule name</Label>
                                        <input id="roster-label" required maxLength={100} value={schedule.data.label} onChange={(event) => schedule.setData('label', event.target.value)} className="mt-1 h-11 w-full rounded-xl border border-slate-300 px-3 text-sm" />
                                        {schedule.errors.label && <p className="mt-1 text-xs text-rose-700">{schedule.errors.label}</p>}
                                    </div>
                                    <div>
                                        <Label>Workdays</Label>
                                        <div className="mt-2 flex flex-wrap gap-2">
                                            {weekdays.map((day) => (
                                                <label key={day.value} className="flex items-center gap-1.5 rounded-lg border border-slate-200 px-2 py-1.5 text-xs font-semibold">
                                                    <input
                                                        type="checkbox"
                                                        checked={schedule.data.days_of_week.includes(day.value)}
                                                        onChange={(event) => schedule.setData('days_of_week', event.target.checked
                                                            ? [...schedule.data.days_of_week, day.value].sort()
                                                            : schedule.data.days_of_week.filter((value) => value !== day.value))}
                                                        className="rounded border-slate-300"
                                                    />
                                                    {day.label}
                                                </label>
                                            ))}
                                        </div>
                                        {schedule.errors.days_of_week && <p className="mt-1 text-xs text-rose-700">{schedule.errors.days_of_week}</p>}
                                    </div>
                                    <div className="grid grid-cols-2 gap-3">
                                        <div>
                                            <Label htmlFor="roster-start">Start time</Label>
                                            <input id="roster-start" required type="time" value={schedule.data.starts_at} onChange={(event) => schedule.setData('starts_at', event.target.value)} className="mt-1 h-11 w-full rounded-xl border border-slate-300 px-3 text-sm" />
                                            {schedule.errors.starts_at && <p className="mt-1 text-xs text-rose-700">{schedule.errors.starts_at}</p>}
                                        </div>
                                        <div>
                                            <Label htmlFor="roster-end">End time</Label>
                                            <input id="roster-end" required type="time" value={schedule.data.ends_at} onChange={(event) => schedule.setData('ends_at', event.target.value)} className="mt-1 h-11 w-full rounded-xl border border-slate-300 px-3 text-sm" />
                                            {schedule.errors.ends_at && <p className="mt-1 text-xs text-rose-700">{schedule.errors.ends_at}</p>}
                                        </div>
                                    </div>
                                </>
                            ) : null}

                            <div>
                                <Label htmlFor="roster-effective">Effective date</Label>
                                <input id="roster-effective" type="date" min={new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' })} required value={schedule.data.effective_from} onChange={(event) => schedule.setData('effective_from', event.target.value)} className="mt-1 h-11 w-full rounded-xl border border-slate-300 px-3 text-sm" />
                                {schedule.errors.effective_from && <p className="mt-1 text-xs text-rose-700">{schedule.errors.effective_from}</p>}
                            </div>
                            <Button type="submit" disabled={schedule.processing || !selected} className="rounded-xl bg-blue-700 font-bold text-white hover:bg-blue-800">
                                {schedule.processing ? 'Saving…' : 'Assign schedule'}
                            </Button>
                        </form>
                    </div>

                    <div className="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
                        <h2 className="text-lg font-black text-slate-900">Pending schedule requests</h2>
                        <p className="mt-1 text-xs text-slate-600">Approval starts the requested schedule on its effective date.</p>
                        <div className="mt-4 space-y-3">
                            {requests.map((item) => (
                                <article key={item.id} className="rounded-2xl border border-slate-200 p-4">
                                    <div className="flex items-start justify-between gap-3">
                                        <div>
                                            <p className="text-sm font-black text-slate-900">{item.name}</p>
                                            <p className="mt-0.5 text-[10px] text-slate-500">{item.department} · {item.role}</p>
                                        </div>
                                        <Clock3 className="h-4 w-4 shrink-0 text-amber-600" />
                                    </div>
                                    <p className="mt-3 text-xs font-bold text-slate-800">{item.label} · {item.starts_at}–{item.ends_at}</p>
                                    <p className="mt-1 text-[10px] text-slate-500">Effective {item.effective_from} · Requested {item.created_at}</p>
                                    <p className="mt-2 rounded-xl bg-slate-50 p-3 text-xs leading-relaxed text-slate-700">{item.reason}</p>
                                    <div className="mt-3 flex gap-2">
                                        <Button type="button" onClick={() => resolveRequest(item.id, 'approve')} className="h-9 rounded-lg bg-emerald-700 px-3 text-xs font-bold text-white hover:bg-emerald-800">
                                            <Check className="mr-1.5 h-4 w-4" /> Approve
                                        </Button>
                                        <Button type="button" variant="outline" onClick={() => resolveRequest(item.id, 'reject')} className="h-9 rounded-lg border-rose-200 px-3 text-xs font-bold text-rose-700 hover:bg-rose-50">
                                            <X className="mr-1.5 h-4 w-4" /> Reject
                                        </Button>
                                    </div>
                                </article>
                            ))}
                            {!requests.length && <p className="rounded-2xl bg-slate-50 p-4 text-xs text-slate-500">No pending schedule requests.</p>}
                        </div>
                    </div>
                </section>
            </div>
        </AdminLayout>
    );
}
