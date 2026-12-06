import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { AlertCircle, ArrowLeft, Camera, ChevronRight, CircleAlert, Flag, Phone, Shield } from 'lucide-react';
import CompactMissionStatus from '@/Components/personnel/CompactMissionStatus';
import ExternalAgencyReferrals from '@/Components/personnel/ExternalAgencyReferrals';
import MissionChecklist from '@/Components/personnel/MissionChecklist';
import MissionStatusBadge from '@/Components/personnel/MissionStatusBadge';
import MapView from '@/Components/maps/MapView';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import PersonnelLayout from '@/Layouts/PersonnelLayout';
import type { MissionStatus, PageProps, PersonnelMissionPageProps } from '@/Types';

type TimelineState = 'done' | 'current' | 'upcoming';

function stepState(done: boolean, current = false): TimelineState {
    if (done) return 'done';
    if (current) return 'current';
    return 'upcoming';
}

const nextStatus: Partial<Record<MissionStatus, { label: string; status: MissionStatus }>> = {
    assigned: { label: 'Acknowledge mission', status: 'acknowledged' },
    acknowledged: { label: 'Start Field Work', status: 'in_progress' },
};

export default function Show({ mission }: PersonnelMissionPageProps) {
    const { flash } = usePage<PageProps>().props;
    const {
        data: turnoverData,
        setData: setTurnoverData,
        post: postTurnover,
        processing: turnoverProcessing,
        errors: turnoverErrors,
    } = useForm({ personnel_id: '' });
    const {
        data: reviewData,
        setData: setReviewData,
        post: postReviewRequest,
        processing: reviewProcessing,
        errors: reviewErrors,
    } = useForm<{ kind: string; evidence: string; review?: string }>({ kind: 'unverified', evidence: '' });
    const isAssigned = mission.is_assigned !== false;

    const assignmentAcknowledged = mission.assignment_acknowledged
        ?? ['acknowledged', 'in_progress', 'completed', 'verified'].includes(mission.status);
    const action = ['assigned', 'acknowledged', 'in_progress'].includes(mission.status) && !assignmentAcknowledged
        ? { label: 'Acknowledge mission', status: 'acknowledged' as MissionStatus }
        : nextStatus[mission.status];
    const readonly = ['completed', 'verified', 'cancelled'].includes(mission.status) || Boolean(mission.review_hold_at);
    const needsProof = isAssigned && mission.status === 'in_progress' && !mission.proof_submitted;
    const checklist = mission.checklist ?? [];
    const checklistComplete = checklist.length > 0 && checklist.every((item) => item.done);

    const timeline = [
        { key: 'assigned', label: 'Assigned', at: mission.assigned_at, state: 'done' as TimelineState },
        {
            key: 'ack',
            label: 'Acknowledged',
            state: stepState(['acknowledged', 'in_progress', 'completed', 'verified'].includes(mission.status)),
        },
        {
            key: 'progress',
            label: 'In Progress',
            state: stepState(
                ['completed', 'verified'].includes(mission.status),
                mission.status === 'in_progress',
            ),
        },
        {
            key: 'completed',
            label: 'Completed Work',
            state: stepState(['completed', 'verified'].includes(mission.status)),
        },
    ];

    const updateStatus = (status: MissionStatus) => {
        router.patch(`/personnel/missions/${mission.id}/status`, { status }, { preserveScroll: true });
    };

    const submitReviewRequest = (event: React.FormEvent) => {
        event.preventDefault();
        postReviewRequest(`/personnel/missions/${mission.id}/review-request`, { preserveScroll: true });
    };

    return (
        <PersonnelLayout title={`Mission: ${mission.display_id ?? mission.id}`}>
            <Head title={`Mission ${mission.display_id ?? mission.id}`} />

            {flash.success && (
                <div className="flex items-center gap-3 rounded-2xl border border-emerald-200 bg-emerald-50 px-6 py-4 text-xs font-bold text-emerald-900 shadow-2xs">
                    <AlertCircle className="h-5 w-5 shrink-0 text-emerald-600" />
                    {flash.success}
                </div>
            )}
            {flash.error && (
                <div role="alert" className="flex items-center gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-6 py-4 text-xs font-bold text-amber-900 shadow-2xs">
                    <CircleAlert className="h-5 w-5 shrink-0 text-amber-600" />
                    {flash.error}
                </div>
            )}

            <div className="flex flex-wrap items-center justify-between gap-3">
                <nav aria-label="Breadcrumb">
                    <ol className="flex flex-wrap items-center gap-1.5 text-xs font-bold">
                        <li>
                            <Link href="/personnel/missions" className="inline-flex items-center gap-1.5 rounded-lg py-1 text-slate-600 hover:text-blue-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-600">
                                <ArrowLeft className="h-3.5 w-3.5" aria-hidden="true" />
                                Department missions
                            </Link>
                        </li>
                        <li aria-hidden="true"><ChevronRight className="h-3.5 w-3.5 text-slate-400" /></li>
                        <li aria-current="page" className="font-mono text-slate-900">{mission.display_id ?? mission.id}</li>
                    </ol>
                </nav>
                <MissionStatusBadge status={mission.status} />
            </div>

            <div>
                <h2 className="break-words text-2xl sm:text-3xl font-black text-slate-900 tracking-tight">{mission.display_id ?? mission.id} · {mission.title}</h2>
            </div>

            {isAssigned && (action || needsProof || mission.proof_submitted || (!readonly && mission.status !== 'in_progress')) && (
                <section aria-label="Mission actions" className="rounded-3xl border border-blue-200 bg-gradient-to-br from-white to-blue-50/70 p-4 shadow-sm sm:flex sm:items-center sm:justify-between sm:gap-5 sm:p-6">
                    <div className="min-w-0">
                        <p className="text-[10px] font-black uppercase tracking-[0.16em] text-blue-700">Next action</p>
                        <h3 className="mt-1 text-base font-black text-slate-900">
                            {action?.label ?? (needsProof ? checklistComplete ? 'Submit completion report' : 'Complete the mission checklist' : mission.proof_submitted ? 'Proof submitted' : 'Mission actions')}
                        </h3>
                        <p className="mt-1 text-xs leading-relaxed text-slate-600">
                            {action
                                ? action.status === 'acknowledged' ? 'Acknowledge this mission to confirm you have received it.' : 'Start field work when you are ready.'
                                : needsProof ? checklistComplete ? 'Your checklist is complete. Add photos and work notes to submit your report.' : 'Complete each checklist step before submitting your report.'
                                    : mission.proof_submitted ? 'Your proof of completion is waiting for administrator verification.' : 'Open the completion report form for this mission.'}
                        </p>
                    </div>
                    <div className="mt-4 flex shrink-0 flex-col gap-2 sm:mt-0 sm:min-w-56">
                        {action && (
                            <Button
                                className="min-h-11 w-full rounded-xl bg-blue-700 px-5 text-xs font-black text-white shadow-sm hover:bg-blue-800"
                                onClick={() => updateStatus(action.status)}
                            >
                                {action.label}
                            </Button>
                        )}
                        {needsProof && checklistComplete && (
                            <Button className="min-h-11 w-full rounded-xl bg-emerald-600 px-5 text-xs font-black text-white shadow-sm hover:bg-emerald-700" asChild>
                                <Link href={`/personnel/missions/${mission.id}/proof`}>
                                    <Camera className="mr-2 h-4 w-4" />
                                    Submit completion report
                                </Link>
                            </Button>
                        )}
                        {needsProof && !checklistComplete && (
                            <Button disabled className="min-h-11 w-full whitespace-normal rounded-xl px-5 text-xs font-bold">
                                Complete checklist to continue
                            </Button>
                        )}
                        {!readonly && mission.status !== 'in_progress' && !mission.proof_submitted && (
                            <Button variant="outline" className="min-h-10 w-full rounded-xl border-blue-200 bg-white px-4 text-xs font-black text-blue-800 hover:bg-blue-50" asChild>
                                <Link href={`/personnel/missions/${mission.id}/proof`}>
                                    <Camera className="mr-2 h-4 w-4" />
                                    Open proof form
                                </Link>
                            </Button>
                        )}
                        {mission.proof_submitted && (
                            <Badge variant="success" className="justify-center whitespace-normal px-4 py-2 text-center text-[10px] font-black uppercase tracking-wide">
                                Report submitted · waiting for review
                            </Badge>
                        )}
                        {mission.can_edit_proof && (
                            <Button variant="outline" className="min-h-10 w-full rounded-xl border-blue-200 bg-white px-4 text-xs font-black text-blue-800 hover:bg-blue-50" asChild>
                                <Link href={`/personnel/missions/${mission.id}/proof/edit`}>
                                    Edit completion report
                                </Link>
                            </Button>
                        )}
                    </div>
                </section>
            )}

            <ExternalAgencyReferrals
                missionId={mission.id}
                referrals={mission.external_referrals}
                basePath="personnel"
                canManage={isAssigned}
            />

            {!isAssigned && (
                <div className="rounded-2xl border border-sky-200 bg-sky-50 px-5 py-3.5 text-xs font-bold text-sky-900">
                    Department view only. You can review this completion report, but only assigned personnel can update the mission.
                </div>
            )}

            {mission.review_hold_at && (
                <div role="status" className="rounded-2xl border border-amber-300 bg-amber-50 px-5 py-4 text-sm text-amber-950">
                    <p className="font-black">Work paused for admin review</p>
                    <p className="mt-1 text-xs">Wait for the admin’s response before continuing work or sending your report.</p>
                </div>
            )}

            {mission.visibility === 'private' && (
                <div className="flex items-center gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-5 py-3.5 text-xs font-bold text-amber-900">
                    <Shield className="h-5 w-5 shrink-0 text-amber-600" />
                    <p className="leading-relaxed">🔒 Private report — do not publish or share details outside the team.</p>
                </div>
            )}

            {needsProof && (
                <div className="flex items-start gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-5 py-4 text-xs font-bold text-amber-900 shadow-2xs">
                    <CircleAlert className="mt-0.5 h-5 w-5 shrink-0 text-amber-600" />
                    <p className="leading-relaxed">{checklistComplete ? 'Required: send a work photo, location, and notes before this mission can be completed. GPS is optional.' : 'Complete every mission checklist step before sending your work photo and notes. GPS is optional.'}</p>
                </div>
            )}

            {isAssigned && !mission.review_request_pending && !['verified', 'cancelled'].includes(mission.status) && (
                <Card className="border-slate-200 bg-white shadow-2xs">
                    <CardHeader className="py-4">
                        <CardTitle className="flex items-center gap-2 text-xs font-black uppercase tracking-wider text-slate-700">
                            <Flag className="h-4 w-4" /> Request admin review
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={submitReviewRequest} className="space-y-3">
                            <p className="text-xs leading-relaxed text-slate-600">
                                Request a review if you cannot confirm the report or have specific evidence it may be false. Uncertainty alone does not prove that a report was deliberately misleading. This request pauses the mission.
                            </p>
                            <select
                                aria-label="Review report"
                                value={reviewData.kind}
                                onChange={(event) => setReviewData('kind', event.target.value)}
                                className="h-11 w-full rounded-xl border border-slate-200 bg-white px-3 text-xs font-semibold"
                            >
                                <option value="unverified">Unable to verify or resolve</option>
                                <option value="suspected_false">Specific evidence of possible fabrication or misleading information</option>
                            </select>
                            <textarea
                                aria-label="Evidence for admin review"
                                value={reviewData.evidence}
                                onChange={(event) => setReviewData('evidence', event.target.value)}
                                minLength={20}
                                maxLength={2000}
                                required
                                rows={4}
                                placeholder="Describe what you observed and why admin review is needed."
                                className="w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-xs leading-relaxed"
                            />
                            {reviewErrors.kind && <p role="alert" className="text-xs font-semibold text-red-700">{reviewErrors.kind}</p>}
                            {reviewErrors.evidence && <p role="alert" className="text-xs font-semibold text-red-700">{reviewErrors.evidence}</p>}
                            {reviewErrors.review && <p role="alert" className="text-xs font-semibold text-red-700">{reviewErrors.review}</p>}
                            <Button type="submit" disabled={reviewProcessing || !reviewData.evidence.trim()} className="w-full bg-amber-700 font-bold text-white hover:bg-amber-800">
                                {reviewProcessing ? 'Sending request…' : 'Pause work and request review'}
                            </Button>
                        </form>
                    </CardContent>
                </Card>
            )}

            {isAssigned && mission.review_request_pending && (
                <div className="rounded-2xl border border-amber-200 bg-amber-50 px-5 py-3 text-xs font-semibold text-amber-900">
                    Your review request is pending. Work will stay paused until an admin responds.
                </div>
            )}

            <div className="grid gap-6 xl:grid-cols-12 items-start w-full">
                <div className="min-w-0 space-y-6 xl:col-span-7">
                    <Card className="border-slate-200/80 shadow-2xs bg-white rounded-3xl overflow-hidden">
                        <CardContent className="p-6 sm:p-8 space-y-6">
                            <div>
                                <h3 className="text-xs font-black uppercase tracking-wider text-slate-400 mb-2">Work details</h3>
                                <p className="text-sm leading-relaxed text-slate-800 font-medium">{mission.brief}</p>
                            </div>

                            {mission.images && mission.images.length > 0 && (
                                <div className="space-y-2">
                                    <h3 className="text-xs font-black uppercase tracking-wider text-slate-400">Resident Attached Photos</h3>
                                    <div className="flex gap-3 overflow-x-auto pb-1">
                                        {mission.images.map((url: string, idx: number) => (
                                            <img 
                                                key={idx} 
                                                src={url} 
                                                alt="Resident Upload" 
                                                className="h-28 w-28 shrink-0 rounded-2xl border border-slate-200 object-cover shadow-2xs"
                                            />
                                        ))}
                                    </div>
                                </div>
                            )}

                            <dl className="grid grid-cols-2 gap-4 pt-4 border-t border-slate-100 text-xs break-words">
                                <div className="col-span-2">
                                    <span className="text-slate-400 font-bold uppercase tracking-wider block">Target Deadline</span>
                                    <span className="font-black text-slate-900 text-sm">{mission.due_date}</span>
                                </div>
                                <div className="col-span-2">
                                    <span className="text-slate-400 font-bold uppercase tracking-wider block">Physical Location</span>
                                    <span className="font-black text-slate-900 text-sm truncate">{mission.location}</span>
                                </div>
                                {mission.reporter_phone && (
                                    <div className="col-span-2 pt-2">
                                        <a href={`tel:${mission.reporter_phone}`} className="inline-flex items-center gap-2 font-bold text-blue-700 hover:underline bg-blue-50 px-4 py-2.5 rounded-2xl border border-blue-100 shadow-2xs">
                                            <Phone className="h-4 w-4 shrink-0" />
                                            Call Reporter Directly: {mission.reporter_phone}
                                        </a>
                                    </div>
                                )}
                            </dl>
                        </CardContent>
                    </Card>

                    {mission.proof_submitted && (
                        <Card className="border-emerald-200 bg-emerald-50/60 shadow-2xs rounded-3xl overflow-hidden">
                            <CardContent className="p-6 sm:p-8 space-y-4">
                                <h3 className="text-xs font-black uppercase tracking-wider text-emerald-950">Submitted Proof of Work</h3>
                                {mission.proof_submitted_at && <p className="text-[11px] text-emerald-800">Submitted {mission.proof_submitted_at}</p>}
                                {mission.proof_work_location && <p className="text-xs text-emerald-900"><strong>Work location:</strong> {mission.proof_work_location}</p>}
                                {mission.proof_location_note && <p className="text-xs text-emerald-900"><strong>Location details:</strong> {mission.proof_location_note}</p>}
                                <p className="text-xs text-emerald-900 leading-relaxed font-medium">{mission.proof_notes}</p>
                                
                                {mission.proof_photos && mission.proof_photos.length > 0 && (
                                    <div className="flex gap-3 overflow-x-auto pt-2">
                                        {mission.proof_photos.map((url: string, idx: number) => (
                                            <img 
                                                key={idx}
                                                src={url}
                                                alt="Proof"
                                                className="h-24 w-24 shrink-0 rounded-2xl border border-emerald-200 object-cover shadow-2xs"
                                            />
                                        ))}
                                    </div>
                                )}
                            </CardContent>
                        </Card>
                    )}

                    <Card className="border-slate-200/80 shadow-2xs bg-white rounded-3xl overflow-hidden">
                        <CardHeader className="py-4 px-6 border-b border-slate-100">
                            <CardTitle className="text-xs font-black uppercase tracking-wider text-slate-400">Site Location Map</CardTitle>
                        </CardHeader>
                        <CardContent className="p-4">
                            <MapView
                                center={[mission.lat, mission.lng]}
                                pins={[{ id: mission.id, lat: mission.lat, lng: mission.lng, title: mission.title, severity: 'medium' }]}
                                className="h-64 rounded-2xl overflow-hidden border border-slate-200"
                            />
                        </CardContent>
                    </Card>
                </div>

                <div className="min-w-0 space-y-6 xl:col-span-5">
                    <Card className="border-slate-200/80 shadow-2xs bg-white rounded-3xl overflow-hidden">
                        <CardHeader className="py-4 px-6 border-b border-slate-100">
                            <CardTitle className="text-xs font-black uppercase tracking-wider text-slate-400">Execution Timeline</CardTitle>
                        </CardHeader>
                        <CardContent className="p-6">
                            <CompactMissionStatus steps={timeline} />
                        </CardContent>
                    </Card>

                    <Card className="border-slate-200/80 shadow-2xs bg-white rounded-3xl overflow-hidden">
                        <CardHeader className="py-4 px-4 sm:px-6 border-b border-slate-100">
                            <CardTitle className="text-xs font-black uppercase tracking-wider text-slate-400">Field Checklist Steps</CardTitle>
                        </CardHeader>
                        <CardContent className="p-4 sm:p-6">
                            <MissionChecklist
                                missionId={mission.id}
                                items={checklist}
                                status={mission.status}
                                assignmentAcknowledged={assignmentAcknowledged}
                                readonly={readonly || !isAssigned}
                                basePath="personnel"
                                canAddPolicyStep={
                                    isAssigned
                                    && !readonly
                                    && !mission.review_hold_at
                                    && !mission.proof_submitted
                                    && ['assigned', 'acknowledged', 'in_progress'].includes(mission.status)
                                }
                            />
                        </CardContent>
                    </Card>
                    {isAssigned && mission.can_turnover && !readonly && (
                        <Card className="border-sky-200 bg-sky-50/60 shadow-2xs rounded-3xl overflow-hidden">
                            <CardHeader className="py-4 px-6 border-b border-sky-100">
                                <CardTitle className="text-xs font-black uppercase tracking-wider text-sky-900">Shift turnover</CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-3 p-6">
                                <p className="text-xs leading-relaxed text-slate-700">
                                    Pass this mission to a checked-in Peace &amp; Order Tanod on the next shift ({mission.next_shift_label}).
                                </p>
                                {!mission.turnover_on_duty ? (
                                    <p className="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                                        Check in during your assigned shift before handing over this mission.
                                    </p>
                                ) : mission.turnover_candidates?.length ? (
                                    <>
                                        <select
                                            aria-label="Next-shift Tanod"
                                            value={turnoverData.personnel_id}
                                            onChange={(event) => setTurnoverData('personnel_id', event.target.value)}
                                            className="h-11 w-full rounded-xl border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-800"
                                        >
                                            <option value="">Select a Tanod</option>
                                            {mission.turnover_candidates.map((candidate) => (
                                                <option key={candidate.id} value={candidate.id}>{candidate.name}</option>
                                            ))}
                                        </select>
                                        {turnoverErrors.personnel_id && (
                                            <p role="alert" className="text-xs font-semibold text-red-600">{turnoverErrors.personnel_id}</p>
                                        )}
                                        <Button
                                            type="button"
                                            disabled={!turnoverData.personnel_id || turnoverProcessing}
                                            onClick={() => postTurnover(`/personnel/missions/${mission.id}/turnover`, { preserveScroll: true })}
                                            className="w-full rounded-xl bg-sky-700 font-bold text-white hover:bg-sky-800"
                                        >
                                            {turnoverProcessing ? 'Handing over mission...' : 'Hand over mission'}
                                        </Button>
                                    </>
                                ) : (
                                    <p className="rounded-xl border border-sky-100 bg-white px-3 py-2 text-xs text-slate-600">
                                        No checked-in Tanods from the next shift are available right now.
                                    </p>
                                )}
                            </CardContent>
                        </Card>
                    )}
                </div>
            </div>

        </PersonnelLayout>
    );
}
