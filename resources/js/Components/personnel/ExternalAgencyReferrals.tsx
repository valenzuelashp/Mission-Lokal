import { useForm } from '@inertiajs/react';
import { ExternalLink, PhoneCall } from 'lucide-react';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Input } from '@/Components/ui/input';
import { Textarea } from '@/Components/ui/textarea';
import type { ExternalAgencyReferral, ExternalAgencyReferralReason, ExternalAgencyReferralStatus } from '@/Types';
import { translateTemplate } from '@/Lib/i18n';

const statuses: { value: ExternalAgencyReferralStatus; label: string }[] = [
    { value: 'pending', label: 'Pending contact' },
    { value: 'contacted', label: 'Contacted' },
    { value: 'awaiting_response', label: 'Awaiting response' },
    { value: 'resolved', label: 'Resolved by agency' },
    { value: 'unable_to_reach', label: 'Unable to reach' },
];

const statusClass: Record<ExternalAgencyReferralStatus, string> = {
    pending: 'border-amber-200 bg-amber-50 text-amber-800',
    contacted: 'border-blue-200 bg-blue-50 text-blue-800',
    awaiting_response: 'border-violet-200 bg-violet-50 text-violet-800',
    resolved: 'border-emerald-200 bg-emerald-50 text-emerald-800',
    unable_to_reach: 'border-rose-200 bg-rose-50 text-rose-800',
};

const referralReasons: { value: ExternalAgencyReferralReason; label: string }[] = [
    { value: 'outside_assigned_scope', label: 'This work is outside the team’s duties or training.' },
    { value: 'agency_authority', label: 'Only the agency has the required access, authority, or equipment.' },
    { value: 'safety_escalation', label: 'A safety risk needs a specialist or emergency team.' },
];

const referralReasonLabels: Record<ExternalAgencyReferralReason, string> = {
    outside_assigned_scope: 'Outside team duties or training',
    agency_authority: 'Agency-only access or equipment',
    safety_escalation: 'Specialist or emergency help needed',
};

type Props = {
    missionId: string;
    referrals?: ExternalAgencyReferral[];
    basePath: 'admin' | 'personnel';
    canManage: boolean;
    embedded?: boolean;
};

export default function ExternalAgencyReferrals({ missionId, referrals = [], basePath, canManage, embedded = false }: Props) {
    const endpoint = `/${basePath}/missions/${missionId}/external-referrals`;
    const { data, setData, post, processing, errors, reset } = useForm({
        agency_name: '',
        external_reference: '',
        note: '',
        assessment_reasons: [] as ExternalAgencyReferralReason[],
        external_need_confirmed: false,
    });

    const addReferral = (event: React.FormEvent) => {
        event.preventDefault();
        post(endpoint, {
            preserveScroll: true,
            onSuccess: () => reset(),
        });
    };

    const openReferrals = referrals.filter((referral) => referral.status !== 'resolved').length;

    return (
        <Card className={embedded ? 'border-0 bg-transparent shadow-none' : 'border-slate-200/80 bg-white shadow-2xs'}>
            {!embedded && (
                <CardHeader className="flex flex-row items-start justify-between gap-3 border-b border-slate-100 px-5 py-4 sm:px-6">
                    <div>
                        <CardTitle className="text-sm font-black text-slate-900">External agency follow-up</CardTitle>
                        <p className="mt-1 text-xs leading-relaxed text-slate-600">
                            Track utility or other agency follow-up separately from the barangay’s work.
                        </p>
                    </div>
                    <Badge variant="outline" className="shrink-0 border-slate-200 bg-slate-50 text-[10px] font-bold text-slate-700">
                        {openReferrals} open
                    </Badge>
                </CardHeader>
            )}
            <CardContent className={embedded ? 'space-y-5 p-0' : 'space-y-5 p-5 sm:p-6'}>
                <div role="note" className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs leading-relaxed text-amber-950">
                    If assigned personnel can do the work safely, no outside referral is needed. This record does not authorize specialist work. Stay clear of exposed wires or equipment; utility repairs must be left to qualified workers.
                </div>

                {referrals.length === 0 ? (
                    <p className="rounded-xl border border-dashed border-slate-300 bg-slate-50 px-4 py-5 text-center text-xs text-slate-500">
                        No outside agency follow-up has been recorded for this mission.
                    </p>
                ) : (
                    <div className="space-y-4">
                        {referrals.map((referral) => (
                            <article key={referral.id} className="space-y-4 rounded-2xl border border-slate-200 bg-slate-50/60 p-4">
                                <div className="flex flex-wrap items-start justify-between gap-2">
                                    <div className="min-w-0">
                                        <h4 className="break-words text-sm font-black text-slate-900">{referral.agency_name}</h4>
                                        <div className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-slate-500">
                                            {referral.external_reference && <span>Ref: <strong className="font-mono text-slate-700">{referral.external_reference}</strong></span>}
                                            {referral.created_at && <span>Logged {referral.created_at}</span>}
                                        </div>
                                        <p className="mt-2 text-[11px] leading-relaxed text-slate-600">
                                            Why we contacted them: {referral.assessment_reasons.map((reason) => referralReasonLabels[reason]).join(' · ')}
                                        </p>
                                    </div>
                                    <Badge variant="outline" className={`shrink-0 text-[10px] font-black ${statusClass[referral.status]}`}>
                                        {referral.status_label}
                                    </Badge>
                                </div>

                                {referral.updates.length > 0 && (
                                    <ol aria-label={translateTemplate('Contact history for {agency}', { agency: referral.agency_name })} className="space-y-3 border-l-2 border-slate-200 pl-4">
                                        {referral.updates.map((update) => (
                                            <li key={update.id} className="relative space-y-1">
                                                <span className="absolute -left-[1.34rem] top-1.5 h-2 w-2 rounded-full bg-blue-600 ring-2 ring-white" />
                                                <p className="text-xs font-bold text-slate-800">
                                                    {update.status_label}
                                                    {update.contacted_at && <span className="font-normal text-slate-500"> · Contacted {update.contacted_at}</span>}
                                                </p>
                                                {update.note && <p className="whitespace-pre-wrap text-xs leading-relaxed text-slate-600">{update.note}</p>}
                                                <p className="text-[10px] text-slate-400">{update.reported_by}{update.created_at ? ` · ${update.created_at}` : ''}</p>
                                            </li>
                                        ))}
                                    </ol>
                                )}

                                {canManage && (
                                    <ReferralUpdateForm basePath={basePath} missionId={missionId} referral={referral} />
                                )}
                            </article>
                        ))}
                    </div>
                )}

                {canManage ? (
                    <form onSubmit={addReferral} className="space-y-3 border-t border-slate-100 pt-5">
                        <h4 className="text-xs font-black uppercase tracking-wide text-slate-700">Record an agency referral</h4>
                        <fieldset className="space-y-2">
                            <legend className="text-xs font-bold text-slate-700">
                                Confirm why external intervention is necessary (select at least one)
                            </legend>
                            {referralReasons.map((reason) => (
                                <label key={reason.value} className="flex items-start gap-2 rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs leading-relaxed text-slate-700">
                                    <input
                                        type="checkbox"
                                        checked={data.assessment_reasons.includes(reason.value)}
                                        onChange={(event) => {
                                            const selectedReasons = event.target.checked
                                                ? [...data.assessment_reasons, reason.value]
                                                : data.assessment_reasons.filter((selected) => selected !== reason.value);
                                            setData('assessment_reasons', selectedReasons);
                                        }}
                                        className="mt-0.5 h-4 w-4 rounded border-slate-300 text-blue-700 focus:ring-blue-600"
                                    />
                                    <span>{reason.label}</span>
                                </label>
                            ))}
                            {errors.assessment_reasons && <span role="alert" className="block text-red-600">{errors.assessment_reasons}</span>}
                            {errors['assessment_reasons.0'] && <span role="alert" className="block text-red-600">{errors['assessment_reasons.0']}</span>}
                        </fieldset>
                        <label className="flex items-start gap-2 text-xs leading-relaxed text-slate-700">
                            <input
                                type="checkbox"
                                checked={data.external_need_confirmed}
                                onChange={(event) => setData('external_need_confirmed', event.target.checked)}
                                className="mt-0.5 h-4 w-4 rounded border-slate-300 text-blue-700 focus:ring-blue-600"
                            />
                            <span>I confirm that external intervention is needed for at least one reason selected above.</span>
                        </label>
                        {errors.external_need_confirmed && <span role="alert" className="block text-red-600">{errors.external_need_confirmed}</span>}
                        <div className="grid gap-3 sm:grid-cols-2">
                            <label className="space-y-1.5 text-xs font-bold text-slate-700">
                                Agency
                                <Input
                                    value={data.agency_name}
                                    onChange={(event) => setData('agency_name', event.target.value)}
                                    maxLength={120}
                                    required
                                    placeholder="e.g. Meralco"
                                    className="h-10 rounded-xl bg-white text-xs"
                                />
                                {errors.agency_name && <span role="alert" className="block text-red-600">{errors.agency_name}</span>}
                            </label>
                            <label className="space-y-1.5 text-xs font-bold text-slate-700">
                                Agency reference (optional)
                                <Input
                                    value={data.external_reference}
                                    onChange={(event) => setData('external_reference', event.target.value)}
                                    maxLength={120}
                                    placeholder="Case or service-request number"
                                    className="h-10 rounded-xl bg-white text-xs"
                                />
                                {errors.external_reference && <span role="alert" className="block text-red-600">{errors.external_reference}</span>}
                            </label>
                        </div>
                        <label className="block space-y-1.5 text-xs font-bold text-slate-700">
                            Initial note (optional)
                            <Textarea
                                value={data.note}
                                onChange={(event) => setData('note', event.target.value)}
                                maxLength={1000}
                                rows={2}
                                placeholder="What needs to be referred or followed up?"
                                className="resize-y rounded-xl bg-white text-xs"
                            />
                            {errors.note && <span role="alert" className="block text-red-600">{errors.note}</span>}
                        </label>
                        <Button type="submit" disabled={processing || !data.agency_name.trim() || data.assessment_reasons.length === 0 || !data.external_need_confirmed} className="h-10 rounded-xl bg-blue-700 px-4 text-xs font-black text-white hover:bg-blue-800">
                            <ExternalLink className="mr-2 h-4 w-4" />
                            {processing ? 'Recording referral…' : 'Record referral'}
                        </Button>
                    </form>
                ) : (
                    <p className="text-xs font-medium text-slate-500">
                        Only directly assigned personnel and authorized administrators can add or update referrals.
                    </p>
                )}
            </CardContent>
        </Card>
    );
}

function ReferralUpdateForm({
    basePath,
    missionId,
    referral,
}: {
    basePath: Props['basePath'];
    missionId: string;
    referral: ExternalAgencyReferral;
}) {
    const { data, setData, post, processing, errors } = useForm({
        status: referral.status,
        note: '',
        contacted_at: '',
    });
    const endpoint = `/${basePath}/missions/${missionId}/external-referrals/${referral.id}/updates`;

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        post(endpoint, { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className="space-y-3 border-t border-slate-200 pt-4">
            <h5 className="text-xs font-black text-slate-700">Add follow-up update</h5>
            <div className="grid gap-3 sm:grid-cols-2">
                <label className="space-y-1.5 text-xs font-bold text-slate-700">
                    Status
                    <select
                        value={data.status}
                        onChange={(event) => {
                            const selectedStatus = statuses.find((status) => status.value === event.target.value)?.value;
                            if (selectedStatus) setData('status', selectedStatus);
                        }}
                        className="h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-xs"
                    >
                        {statuses.map((status) => <option key={status.value} value={status.value}>{status.label}</option>)}
                    </select>
                    {errors.status && <span role="alert" className="block text-red-600">{errors.status}</span>}
                </label>
                <label className="space-y-1.5 text-xs font-bold text-slate-700">
                    Contact time (optional)
                    <Input
                        type="datetime-local"
                        value={data.contacted_at}
                        onChange={(event) => setData('contacted_at', event.target.value)}
                        className="h-10 rounded-xl bg-white text-xs"
                    />
                    {errors.contacted_at && <span role="alert" className="block text-red-600">{errors.contacted_at}</span>}
                </label>
            </div>
            <label className="block space-y-1.5 text-xs font-bold text-slate-700">
                What happened or what is next?
                <Textarea
                    value={data.note}
                    onChange={(event) => setData('note', event.target.value)}
                    required
                    minLength={3}
                    maxLength={1000}
                    rows={2}
                    placeholder="Add the latest response or follow-up action."
                    className="resize-y rounded-xl bg-white text-xs"
                />
                {errors.note && <span role="alert" className="block text-red-600">{errors.note}</span>}
            </label>
            <Button type="submit" disabled={processing || data.note.trim().length < 3} variant="outline" className="h-9 rounded-xl border-slate-300 px-4 text-xs font-bold">
                <PhoneCall className="mr-2 h-3.5 w-3.5" />
                {processing ? 'Saving update…' : 'Save update'}
            </Button>
        </form>
    );
}
