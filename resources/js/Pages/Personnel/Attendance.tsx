import { Head, useForm } from '@inertiajs/react';
import { CalendarClock, CheckCircle2, Clock3, LogIn, LogOut, Send } from 'lucide-react';
import { FormEvent } from 'react';
import { Button } from '@/Components/ui/button';
import { Label } from '@/Components/ui/label';
import PersonnelLayout from '@/Layouts/PersonnelLayout';

type Schedule = {
    label: string;
    shift_code: string | null;
    days_of_week: number[];
    starts_at: string;
    ends_at: string;
    effective_from: string;
};

type RequestRecord = {
    id: string;
    label: string;
    starts_at: string;
    ends_at: string;
    effective_from: string;
    status: string;
    reason: string;
    review_note: string | null;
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

export default function Attendance({
    schedule,
    attendance,
    requests = [],
    today,
    can_request_shift,
    has_schedule,
    shift_options = [],
    minimum_effective_from,
    can_check_in,
    has_open_attendance,
    is_on_duty,
    open_mission_count,
    is_scheduled_today,
}: {
    schedule: Schedule | null;
    attendance: { shift_date: string; checked_in_at: string | null; checked_out_at: string | null; schedule_label: string | null } | null;
    requests: RequestRecord[];
    today: string;
    can_request_shift: boolean;
    has_schedule: boolean;
    shift_options: { value: string; label: string }[];
    minimum_effective_from: string;
    can_check_in: boolean;
    has_open_attendance: boolean;
    is_on_duty: boolean;
    open_mission_count: number;
    is_scheduled_today: boolean;
}) {
    const checkIn = useForm({ attendance: '' });
    const checkOut = useForm({ attendance: '' });
    const change = useForm({
        label: schedule?.label ?? '',
        shift_code: schedule?.shift_code ?? '',
        days_of_week: schedule?.days_of_week ?? [1, 2, 3, 4, 5],
        starts_at: schedule?.starts_at ?? '08:00',
        ends_at: schedule?.ends_at ?? '17:00',
        effective_from: minimum_effective_from,
        reason: '',
    });

    const submitChange = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        change.post('/personnel/attendance/schedule-requests', { preserveScroll: true });
    };

    const isCheckedIn = Boolean(attendance?.checked_in_at && !attendance.checked_out_at);

    return (
        <PersonnelLayout title="Attendance & Schedule">
            <Head title="Attendance & Schedule" />
            <div className="space-y-6">
                <section className="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm sm:p-7">
                    <div className="flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <p className="flex items-center gap-2 text-xs font-black uppercase tracking-wider text-sky-700">
                                <CalendarClock className="h-4 w-4" /> Attendance
                            </p>
                            <h1 className="mt-2 text-2xl font-black text-slate-900">{today}</h1>
                        </div>
                        {isCheckedIn ? (
                            <span className="inline-flex items-center gap-2 rounded-full bg-emerald-50 px-3 py-1.5 text-xs font-bold text-emerald-700">
                                <CheckCircle2 className="h-4 w-4" /> {is_on_duty ? 'On duty' : 'Shift ended — check out'}
                            </span>
                        ) : (
                            <span className="inline-flex items-center gap-2 rounded-full bg-slate-100 px-3 py-1.5 text-xs font-bold text-slate-600">
                                <Clock3 className="h-4 w-4" /> {attendance?.checked_out_at ? 'Checked out' : 'Not checked in'}
                            </span>
                        )}
                    </div>

                    {schedule ? (
                        <div className="mt-5 grid gap-4 rounded-2xl border border-slate-100 bg-slate-50 p-4 sm:grid-cols-3">
                            <div>
                                <p className="text-[10px] font-black uppercase tracking-wider text-slate-500">Assigned schedule</p>
                                <p className="mt-1 text-sm font-bold text-slate-900">{schedule.label}</p>
                                <p className="mt-1 text-xs text-slate-600">{schedule.starts_at}–{schedule.ends_at}</p>
                            </div>
                            <div>
                                <p className="text-[10px] font-black uppercase tracking-wider text-slate-500">Workdays</p>
                                <p className="mt-1 text-sm font-bold text-slate-900">
                                    {weekdays.filter((day) => schedule.days_of_week.includes(day.value)).map((day) => day.label).join(', ')}
                                </p>
                            </div>
                            <div>
                                <p className="text-[10px] font-black uppercase tracking-wider text-slate-500">Effective from</p>
                                <p className="mt-1 text-sm font-bold text-slate-900">{schedule.effective_from}</p>
                            </div>
                        </div>
                    ) : (
                        <p className="mt-5 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                            Your work schedule has not been assigned yet. Please contact your barangay administrator.
                        </p>
                    )}

                    {(schedule || isCheckedIn) && (
                        <div className="mt-5 flex flex-wrap items-center gap-3">
                            {isCheckedIn && open_mission_count > 0 && (
                                <p className="w-full rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs leading-relaxed text-amber-900">
                                    You have {open_mission_count} active mission{open_mission_count === 1 ? '' : 's'}. Hand over ongoing Tanod missions before checking out; if no next-shift Tanod is checked in, contact an admin for reassignment.
                                </p>
                            )}
                            {isCheckedIn ? (
                                <>
                                    <p className="text-xs font-semibold text-slate-600">Checked in at {attendance?.checked_in_at}</p>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        disabled={checkOut.processing}
                                        onClick={() => checkOut.post('/personnel/attendance/check-out', { preserveScroll: true })}
                                        className="rounded-xl border-slate-300 font-bold"
                                    >
                                        <LogOut className="mr-2 h-4 w-4" />
                                        {checkOut.processing ? 'Checking out…' : 'Check out'}
                                    </Button>
                                </>
                            ) : attendance?.checked_out_at ? (
                                <p className="text-xs font-semibold text-slate-600">
                                    Shift completed. Checked out at {attendance.checked_out_at}.
                                </p>
                            ) : schedule ? (
                                <Button
                                    type="button"
                                    disabled={checkIn.processing || !is_scheduled_today || !can_check_in || has_open_attendance}
                                    onClick={() => checkIn.post('/personnel/attendance/check-in', { preserveScroll: true })}
                                    className="rounded-xl bg-sky-700 font-bold text-white hover:bg-sky-800"
                                >
                                    <LogIn className="mr-2 h-4 w-4" />
                                    {checkIn.processing ? 'Checking in…' : 'Check in for duty'}
                                </Button>
                            ) : null}
                            {(checkIn.errors.attendance || checkOut.errors.attendance) && (
                                <p role="alert" className="w-full text-xs font-semibold text-rose-700">
                                    {checkIn.errors.attendance || checkOut.errors.attendance}
                                </p>
                            )}
                            {!attendance?.checked_in_at && schedule && (
                                <p className="text-xs text-slate-500">
                                    {!is_scheduled_today ? 'Today is not a scheduled workday.' : !can_check_in ? 'Check-in opens during your assigned work hours.' : ''}
                                </p>
                            )}
                        </div>
                    )}
                </section>

                {has_schedule && (
                    <section className="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm sm:p-7">
                        <h2 className="text-lg font-black text-slate-900">Request a schedule change</h2>
                        <p className="mt-1 text-xs leading-relaxed text-slate-600">
                            Requests require admin approval and take effect on the date you choose. Your current schedule remains active until then.
                        </p>
                        <form onSubmit={submitChange} className="mt-5 grid gap-4 sm:grid-cols-2">
                            {can_request_shift ? (
                                <div className="sm:col-span-2">
                                    <Label htmlFor="requested-shift">Requested Tanod shift</Label>
                                    <select
                                        id="requested-shift"
                                        value={change.data.shift_code}
                                        onChange={(event) => change.setData('shift_code', event.target.value)}
                                        className="mt-1 h-11 w-full rounded-xl border border-slate-300 bg-white px-3 text-sm"
                                    >
                                        <option value="">Select a shift</option>
                                        {shift_options.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
                                    </select>
                                    {change.errors.shift_code && <p className="mt-1 text-xs text-rose-700">{change.errors.shift_code}</p>}
                                </div>
                            ) : (
                                <>
                                    <div>
                                        <Label htmlFor="requested-label">Schedule name</Label>
                                        <input id="requested-label" value={change.data.label} onChange={(event) => change.setData('label', event.target.value)} maxLength={100} required className="mt-1 h-11 w-full rounded-xl border border-slate-300 px-3 text-sm" />
                                        {change.errors.label && <p className="mt-1 text-xs text-rose-700">{change.errors.label}</p>}
                                    </div>
                                    <div>
                                        <Label>Workdays</Label>
                                        <div className="mt-2 flex flex-wrap gap-2">
                                            {weekdays.map((day) => (
                                                <label key={day.value} className="flex items-center gap-1.5 rounded-lg border border-slate-200 px-2 py-1.5 text-xs font-semibold">
                                                    <input
                                                        type="checkbox"
                                                        checked={change.data.days_of_week.includes(day.value)}
                                                        onChange={(event) => change.setData('days_of_week', event.target.checked
                                                            ? [...change.data.days_of_week, day.value].sort()
                                                            : change.data.days_of_week.filter((value) => value !== day.value))}
                                                        className="rounded border-slate-300"
                                                    />
                                                    {day.label}
                                                </label>
                                            ))}
                                        </div>
                                        {change.errors.days_of_week && <p className="mt-1 text-xs text-rose-700">{change.errors.days_of_week}</p>}
                                    </div>
                                    <div>
                                        <Label htmlFor="requested-start">Start time</Label>
                                        <input id="requested-start" type="time" value={change.data.starts_at} onChange={(event) => change.setData('starts_at', event.target.value)} required className="mt-1 h-11 w-full rounded-xl border border-slate-300 px-3 text-sm" />
                                        {change.errors.starts_at && <p className="mt-1 text-xs text-rose-700">{change.errors.starts_at}</p>}
                                    </div>
                                    <div>
                                        <Label htmlFor="requested-end">End time</Label>
                                        <input id="requested-end" type="time" value={change.data.ends_at} onChange={(event) => change.setData('ends_at', event.target.value)} required className="mt-1 h-11 w-full rounded-xl border border-slate-300 px-3 text-sm" />
                                        {change.errors.ends_at && <p className="mt-1 text-xs text-rose-700">{change.errors.ends_at}</p>}
                                    </div>
                                </>
                            )}
                            <div>
                                <Label htmlFor="effective-from">Requested effective date</Label>
                                <input id="effective-from" type="date" min={minimum_effective_from} value={change.data.effective_from} onChange={(event) => change.setData('effective_from', event.target.value)} required className="mt-1 h-11 w-full rounded-xl border border-slate-300 px-3 text-sm" />
                                {change.errors.effective_from && <p className="mt-1 text-xs text-rose-700">{change.errors.effective_from}</p>}
                            </div>
                            <div className="sm:col-span-2">
                                <Label htmlFor="change-reason">Reason for request</Label>
                                <textarea id="change-reason" value={change.data.reason} onChange={(event) => change.setData('reason', event.target.value)} minLength={5} maxLength={1000} required rows={3} className="mt-1 w-full rounded-xl border border-slate-300 p-3 text-sm" />
                                {change.errors.reason && <p className="mt-1 text-xs text-rose-700">{change.errors.reason}</p>}
                            </div>
                            <div className="sm:col-span-2">
                                <Button type="submit" disabled={change.processing} className="rounded-xl bg-slate-900 font-bold text-white hover:bg-slate-800">
                                    <Send className="mr-2 h-4 w-4" />
                                    {change.processing ? 'Submitting…' : 'Submit request'}
                                </Button>
                            </div>
                        </form>
                    </section>
                )}

                <section className="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm sm:p-7">
                    <h2 className="text-lg font-black text-slate-900">Schedule request history</h2>
                    {requests.length ? (
                        <div className="mt-4 divide-y divide-slate-100">
                            {requests.map((item) => (
                                <div key={item.id} className="flex flex-wrap items-start justify-between gap-3 py-4 first:pt-0">
                                    <div>
                                        <p className="text-sm font-bold text-slate-900">{item.label} · {item.starts_at}–{item.ends_at}</p>
                                        <p className="mt-1 text-xs text-slate-600">Effective {item.effective_from} · {item.reason}</p>
                                        {item.review_note && <p className="mt-1 text-xs text-slate-500">Admin note: {item.review_note}</p>}
                                    </div>
                                    <span className={`rounded-full px-3 py-1 text-[10px] font-black uppercase ${item.status === 'approved' ? 'bg-emerald-50 text-emerald-700' : item.status === 'rejected' ? 'bg-rose-50 text-rose-700' : 'bg-amber-50 text-amber-700'}`}>
                                        {item.status}
                                    </span>
                                </div>
                            ))}
                        </div>
                    ) : <p className="mt-3 text-sm text-slate-500">No schedule requests yet.</p>}
                </section>
            </div>
        </PersonnelLayout>
    );
}
