<?php

namespace App\Http\Controllers\Personnel;

use App\Enums\PersonnelShift;
use App\Http\Controllers\Controller;
use App\Jobs\SendMissionAssignmentSms;
use App\Models\Concern;
use App\Models\Mission;
use App\Models\MissionAssignment;
use App\Models\MissionChecklistItem;
use App\Models\MissionProof;
use App\Models\MissionProofMedia;
use App\Models\Notification;
use App\Models\Personnel;
use App\Models\PersonnelAttendance;
use App\Services\Missions\DepartmentMissionAccess;
use App\Services\Missions\MissionLifecycleService;
use App\Services\PersonnelRosterService;
use App\Support\MapHelpers;
use App\Support\MissionRef;
use App\Support\SensitiveMediaUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use League\Flysystem\FilesystemException;
use League\Flysystem\UnableToWriteFile;
use App\Support\ImageSanitizer;

class MissionController extends Controller
{
    private function getPersonnelRecord(Request $request)
    {
        $user = $request->user();

        $personnel = Personnel::where('user_id', $user->id)->first();

        if (! $personnel) {
            $personnel = Personnel::find($user->id);
        }

        return $personnel;
    }

    public function index(Request $request): Response
    {
        $personnel = $this->getPersonnelRecord($request);

        if (! $personnel) {
            return Inertia::render('Personnel/Missions/Index', [
                'missions' => [],
                'counts' => ['all' => 0, 'active' => 0, 'in_progress' => 0, 'completed' => 0, 'overdue' => 0],
            ]);
        }

        $access = app(DepartmentMissionAccess::class);
        $missionsQuery = $access->departmentQueue($personnel)
            ->select('missions.*')
            ->addSelect([
                'lat' => Concern::selectRaw('ST_Y(location)')
                    ->whereColumn('concerns.id', 'missions.concern_id')
                    ->limit(1),
                'lng' => Concern::selectRaw('ST_X(location)')
                    ->whereColumn('concerns.id', 'missions.concern_id')
                    ->limit(1),
            ])
            ->latest('missions.created_at')
            ->orderByDesc('missions.id')
            ->paginate(25)
            ->withQueryString();

        $missions = $missionsQuery->getCollection()
            ->filter(fn (Mission $mission) => $access->canView($personnel, $mission))
            ->map(function ($mission) use ($personnel) {
                $concern = $mission->concern;

                $concernImages = $concern && $concern->media
                    ? $concern->media->sortBy('sort_order')->map(fn ($media) => app(SensitiveMediaUrl::class)->forConcern($concern, $media))->toArray()
                    : [];

                $statusValue = $mission->status instanceof \UnitEnum ? $mission->status->value : $mission->status;
                $coordinates = MapHelpers::normalizeLatLng($mission->lat, $mission->lng);

                return [
                    'id' => $mission->id,
                    'display_id' => MissionRef::label($mission->id),
                    'concern_id' => $concern?->id,
                    'title' => $concern?->title ?? 'Untitled Mission',
                    'location' => $concern?->locationLabel() ?? 'Unknown location',
                    'images' => $concernImages,
                    'lat' => $coordinates['lat'],
                    'lng' => $coordinates['lng'],
                    'priority' => $concern?->severity === 'critical' ? 'high' : 'med',
                    'status' => $statusValue,
                    'due_date' => $mission->due_date ? $mission->due_date->format('M d, Y') : 'No due date',
                    'is_overdue' => (bool) $mission->is_overdue,
                    'visibility' => $concern?->visibility ?? 'public',
                    'brief' => $concern?->description ?? '',
                    'checklist' => [],
                    'reporter_name' => null,
                    'reporter_phone' => null,
                    'assigned_at' => $mission->created_at->format('M d, Y h:i A'),
                    'proof_submitted' => $mission->proof !== null,
                    'is_assigned' => $mission->personnel->contains('id', $personnel->id),
                ];
            });

        $counts = [
            'all' => $missions->count(),
            'active' => $missions->whereIn('status', ['assigned', 'acknowledged', 'in_progress', 'completed'])->count(),
            'in_progress' => $missions->where('status', 'in_progress')->count(),
            'completed' => $missions->where('status', 'verified')->count(),
            'overdue' => $missions->where('is_overdue', true)->count(),
        ];

        return Inertia::render('Personnel/Missions/Index', [
            'missions' => $missions->values(),
            'counts' => $counts,
            'pagination' => [
                'current_page' => $missionsQuery->currentPage(),
                'last_page' => max(1, $missionsQuery->lastPage()),
                'per_page' => $missionsQuery->perPage(),
                'total' => $missionsQuery->total(),
            ],
        ]);
    }

    public function show(Request $request, string $id): Response
    {
        $personnel = $this->getPersonnelRecord($request);

        if (! $personnel) {
            abort(403, 'Unauthorized personnel account context.');
        }

        $mission = Mission::with([
            'concern.media',
            'concern.subcategory',
            'proof.media',
            'checklistItems',
            'personnel',
            'externalAgencyReferrals.updates.user',
        ])
            ->select('missions.*')
            ->addSelect([
                'lat' => Concern::selectRaw('ST_Y(location)')
                    ->whereColumn('concerns.id', 'missions.concern_id')
                    ->limit(1),
                'lng' => Concern::selectRaw('ST_X(location)')
                    ->whereColumn('concerns.id', 'missions.concern_id')
                    ->limit(1),
            ])
            ->findOrFail($id);
        app(DepartmentMissionAccess::class)->assertCanView($personnel, $mission);

        $isAssigned = $mission->personnel->contains('id', $personnel->id);
        if ($isAssigned) {
            app(MissionLifecycleService::class)->ensureChecklist($mission, $mission->concern);
        }
        $mission->load('checklistItems.creator');

        $concern = $mission->concern;
        $proof = $mission->proof;

        $concernImages = [];
        if ($concern && $concern->media) {
            $concernImages = $concern->media->sortBy('sort_order')->map(function ($media) use ($concern) {
                return app(SensitiveMediaUrl::class)->forConcern($concern, $media);
            })->toArray();
        }

        $proofPhotos = [];
        if ($proof && $proof->media) {
            $proofPhotos = $proof->media->sortBy('sort_order')->map(function ($media) use ($mission) {
                return app(SensitiveMediaUrl::class)->forProof($mission, $media);
            })->toArray();
        }

        $checklist = $mission->checklistItems->sortBy('step_order')->map(function ($item) {
            return [
                'id' => $item->id,
                'label' => $item->description,
                'source' => $item->source ?? 'generated',
                'policy_reference' => $item->policy_reference,
                'created_by_name' => $item->creator
                    ? trim($item->creator->first_name.' '.$item->creator->last_name)
                    : null,
                'done' => (bool) $item->is_completed,
            ];
        })->values()->toArray();

        $statusValue = $mission->status instanceof \UnitEnum ? $mission->status->value : $mission->status;
        $roster = app(PersonnelRosterService::class);
        $today = now(config('app.timezone'))->toDateString();
        $currentSchedule = $roster->scheduleFor($personnel, $today);
        $currentShift = $personnel->hasShiftSchedule()
            ? PersonnelShift::tryFrom($currentSchedule?->shift_code ?? '')
            : null;
        $nextShift = $currentShift
            ? $currentShift->next()
            : null;
        $canTurnover = $isAssigned
            && $nextShift !== null
            && $personnel->is_active
            && ! in_array($statusValue, ['completed', 'verified', 'cancelled'], true)
            && ! $mission->review_hold_at;
        $turnoverOnDuty = $canTurnover && $roster->openAttendance($personnel, $currentSchedule) !== null;
        $turnoverCandidates = $turnoverOnDuty
            ? Personnel::with('user')
                ->where('role', 'tanod')
                ->whereIn('department', ['peace_order', 'Peace & Order'])
                ->whereHas('schedules', fn ($query) => $query
                    ->where('shift_code', $nextShift->value)
                    ->whereDate('effective_from', '<=', $today)
                    ->where(function ($schedules) use ($today) {
                        $schedules->whereNull('effective_until')->orWhereDate('effective_until', '>=', $today);
                    }))
                ->where('is_active', true)
                ->where('id', '!=', $personnel->id)
                ->whereDoesntHave('missions', fn ($query) => $query->where('missions.id', $mission->id))
                ->whereHas('user', fn ($query) => $query
                    ->where('barangay_id', $request->user()->barangay_id)
                    ->where('role', 'personnel')
                    ->where('is_active', true))
                ->get()
                ->filter(fn (Personnel $candidate) => $roster->isOnDuty($candidate))
                ->map(fn (Personnel $candidate) => [
                    'id' => $candidate->id,
                    'name' => trim(($candidate->user?->first_name ?? '').' '.($candidate->user?->last_name ?? '')),
                ])
                ->values()
            : collect();

        $assignmentAcknowledged = $mission->assignments()
            ->where('personnel_id', $request->user()->id)
            ->whereNull('unassigned_at')
            ->whereNotNull('acknowledged_at')
            ->exists();
        if (! $assignmentAcknowledged) {
            $assignmentAcknowledged = DB::table('mission_personnel')
                ->where('mission_id', $mission->id)
                ->where('personnel_id', $personnel->id)
                ->whereIn('status', ['acknowledged', 'in_progress'])
                ->exists();
        }

        $coordinates = MapHelpers::normalizeLatLng($mission->lat, $mission->lng);
        $formattedMission = [
            'id' => $mission->id,
            'display_id' => MissionRef::label($mission->id),
            'concern_id' => $concern?->id,
            'title' => $concern?->title ?? 'Untitled Mission',
            'location' => $concern?->locationLabel() ?? 'Unknown location',
            'lat' => $coordinates['lat'],
            'lng' => $coordinates['lng'],
            'priority' => $concern?->severity === 'critical' ? 'high' : 'med',
            'status' => $statusValue,
            'review_hold_at' => $mission->review_hold_at?->format('M d, Y g:i A'),
            'review_request_pending' => (bool) $mission->review_hold_at,
            'assignment_acknowledged' => $assignmentAcknowledged,
            'due_date' => $mission->due_date ? $mission->due_date->format('M d, Y') : null,
            'is_overdue' => (bool) $mission->is_overdue,
            'visibility' => $concern?->visibility ?? 'public',
            'brief' => $concern?->description ?? '',
            'checklist' => $checklist,
            'reporter_name' => null,
            'reporter_phone' => null,
            'assigned_at' => $mission->created_at->format('M d, Y h:i A'),
            'verified_at' => $mission->verified_at?->format('M d, Y h:i A'),
            'images' => $concernImages,
            'proof_submitted' => $proof !== null,
            'can_edit_proof' => $proof !== null
                && $proof->submitted_by === $request->user()->id
                && $statusValue === 'completed'
                && ! $mission->verified_at
                && ! $mission->review_hold_at,
            'proof_notes' => $proof?->notes,
            'proof_work_location' => $proof?->work_location,
            'proof_location_note' => $proof?->location_note,
            'proof_submitted_at' => $proof?->submitted_at?->format('M d, Y g:i A'),
            'proof_photos' => $proofPhotos,
            'is_assigned' => $isAssigned,
            'can_turnover' => $canTurnover,
            'turnover_on_duty' => $turnoverOnDuty,
            'next_shift_label' => $nextShift?->label(),
            'turnover_candidates' => $turnoverCandidates,
            'external_referrals' => $mission->externalAgencyReferrals
                ->sortByDesc('updated_at')
                ->values()
                ->map(fn ($referral) => $referral->toPageData())
                ->all(),
        ];

        return Inertia::render('Personnel/Missions/Show', [
            'mission' => $formattedMission,
        ]);
    }

    public function requestConcernReview(Request $request, string $id): RedirectResponse
    {
        $personnel = $this->getPersonnelRecord($request);
        if (! $personnel) {
            abort(403, 'Unauthorized personnel account context.');
        }

        $validated = $request->validate([
            'kind' => ['required', 'in:unverified,suspected_false'],
            'evidence' => ['required', 'string', 'min:20', 'max:2000', 'regex:/\S/'],
        ]);
        $barangayId = $request->user()->barangay_id;

        $result = DB::transaction(function () use ($id, $personnel, $request, $validated, $barangayId) {
            $mission = Mission::query()
                ->where('barangay_id', $barangayId)
                ->lockForUpdate()
                ->findOrFail($id);
            app(DepartmentMissionAccess::class)->assertCanView($personnel, $mission);

            $isAssigned = DB::table('mission_personnel')
                ->where('mission_id', $mission->id)
                ->where('personnel_id', $personnel->id)
                ->exists();
            if (! $isAssigned) {
                abort(403, 'Only assigned personnel may request an administrative review.');
            }

            $status = $mission->status instanceof \UnitEnum ? $mission->status->value : $mission->status;
            if (in_array($status, ['verified', 'cancelled'], true)) {
                return 'mission_closed';
            }

            $hasPendingRequest = DB::table('concern_review_requests')
                ->where('mission_id', $mission->id)
                ->where('status', 'pending')
                ->exists();
            if ($hasPendingRequest) {
                return 'request_pending';
            }

            $reviewRequestId = (string) Str::uuid();
            DB::table('concern_review_requests')->insert([
                'id' => $reviewRequestId,
                'mission_id' => $mission->id,
                'concern_id' => $mission->concern_id,
                'reported_by' => $request->user()->id,
                'kind' => $validated['kind'],
                'evidence' => trim($validated['evidence']),
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $mission->update(['review_hold_at' => now()]);

            Notification::notifyBarangayAdmins(
                $barangayId,
                'concern_review_requested',
                'Mission paused for concern review',
                'Assigned personnel requested an administrative review. The mission is on hold until an admin decides how to proceed.',
                ['mission_id' => $mission->id, 'concern_id' => $mission->concern_id, 'review_request_id' => $reviewRequestId],
            );

            DB::table('audit_logs')->insert([
                'barangay_id' => $barangayId,
                'actor_id' => $request->user()->id,
                'action' => 'REQUEST_CONCERN_REVIEW',
                'entity_type' => 'Mission',
                'entity_id' => $mission->id,
                'metadata' => json_encode([
                    'review_request_id' => $reviewRequestId,
                    'kind' => $validated['kind'],
                    'evidence' => trim($validated['evidence']),
                ]),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);

            return 'created';
        });

        if ($result === 'mission_closed') {
            return back()->withErrors(['review' => 'A completed and verified or cancelled mission cannot be submitted for review.']);
        }
        if ($result === 'request_pending') {
            return back()->withErrors(['review' => 'An administrative review is already pending for this mission.']);
        }

        return back()->with('success', 'Review requested. The mission is paused until an administrator responds.');
    }

    public function turnover(Request $request, string $id): RedirectResponse
    {
        $personnel = $this->getPersonnelRecord($request);
        if (! $personnel) {
            abort(403, 'Unauthorized personnel account context.');
        }

        $validated = $request->validate([
            'personnel_id' => ['required', 'string', 'exists:personnel,id'],
        ]);

        $missionId = $id;
        $barangayId = $request->user()->barangay_id;
        $recipientId = null;

        DB::transaction(function () use ($request, $personnel, $validated, $missionId, $barangayId, &$recipientId) {
            $mission = Mission::where('barangay_id', $barangayId)
                ->lockForUpdate()
                ->findOrFail($missionId);
            $mission->load('concern.subcategory');

            app(DepartmentMissionAccess::class)->assertCanView($personnel, $mission);

            $currentPersonnel = Personnel::with('user')->lockForUpdate()->findOrFail($personnel->id);
            if (! $currentPersonnel->hasShiftSchedule() || ! $currentPersonnel->is_active) {
                abort(403, 'Only active Peace & Order Tanods can turn over missions.');
            }

            $roster = app(PersonnelRosterService::class);
            $today = now(config('app.timezone'))->toDateString();
            $currentSchedule = $roster->scheduleFor($currentPersonnel, $today);
            $currentShift = PersonnelShift::tryFrom($currentSchedule?->shift_code ?? '');
            if (! $currentShift) {
                throw ValidationException::withMessages([
                    'personnel_id' => 'Assign this Tanod to a shift before turning over a mission.',
                ]);
            }
            $outgoingAttendance = $roster->openAttendance($currentPersonnel, $currentSchedule);
            if (! $outgoingAttendance) {
                throw ValidationException::withMessages([
                    'personnel_id' => 'Check in for this shift and remain checked in until the handover is complete.',
                ]);
            }
            $outgoingAttendance = PersonnelAttendance::query()
                ->whereKey($outgoingAttendance->id)
                ->lockForUpdate()
                ->firstOrFail();
            if ($outgoingAttendance->checked_out_at) {
                throw ValidationException::withMessages([
                    'personnel_id' => 'You have already checked out from this shift.',
                ]);
            }

            $missionStatus = $mission->status instanceof \UnitEnum ? $mission->status->value : $mission->status;
            if ($mission->review_hold_at) {
                throw ValidationException::withMessages([
                    'personnel_id' => 'This mission is on administrative review hold and cannot be turned over.',
                ]);
            }
            if (in_array($missionStatus, ['completed', 'verified', 'cancelled'], true)) {
                throw ValidationException::withMessages([
                    'personnel_id' => 'Closed missions cannot be turned over.',
                ]);
            }

            $currentAssignment = DB::table('mission_personnel')
                ->where('mission_id', $mission->id)
                ->where('personnel_id', $currentPersonnel->id)
                ->lockForUpdate()
                ->first();

            if (! $currentAssignment) {
                abort(403, 'Only a Tanod currently assigned to this mission can turn it over.');
            }

            $recipientCandidates = Personnel::with('user')
                ->whereKey($validated['personnel_id'])
                ->where('role', 'tanod')
                ->whereIn('department', ['peace_order', 'Peace & Order'])
                ->whereHas('schedules', fn ($query) => $query
                    ->where('shift_code', $currentShift->next()->value)
                    ->whereDate('effective_from', '<=', $today)
                    ->where(function ($schedules) use ($today) {
                        $schedules->whereNull('effective_until')->orWhereDate('effective_until', '>=', $today);
                    }))
                ->where('is_active', true)
                ->where('id', '!=', $currentPersonnel->id)
                ->whereDoesntHave('missions', fn ($query) => $query->where('missions.id', $mission->id))
                ->whereHas('user', fn ($query) => $query
                    ->where('barangay_id', $barangayId)
                    ->where('role', 'personnel')
                    ->where('is_active', true))
                ->lockForUpdate()
                ->get();

            $recipient = $recipientCandidates->first(fn (Personnel $candidate) => $roster->isOnDuty($candidate));

            if (! $recipient || ! $recipient->user) {
                throw ValidationException::withMessages([
                    'personnel_id' => 'Choose a checked-in, active Peace & Order Tanod assigned to the next shift.',
                ]);
            }
            $recipientDuty = $roster->currentDuty($recipient);
            $recipientAttendanceId = $recipientDuty['attendance']->id ?? null;
            $recipientAttendance = $recipientAttendanceId
                ? PersonnelAttendance::query()->whereKey($recipientAttendanceId)->lockForUpdate()->first()
                : null;
            if (! $recipientAttendance?->checked_in_at || $recipientAttendance->checked_out_at) {
                throw ValidationException::withMessages([
                    'personnel_id' => 'The selected Tanod is no longer checked in for the next shift.',
                ]);
            }

            DB::table('mission_personnel')
                ->where('mission_id', $mission->id)
                ->where('personnel_id', $currentPersonnel->id)
                ->delete();

            DB::table('mission_personnel')->insert([
                'id' => (string) Str::uuid(),
                'mission_id' => $mission->id,
                'personnel_id' => $recipient->id,
                'assigned_by' => $request->user()->id,
                'status' => 'assigned',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $mission->unsetRelation('personnel');
            app(MissionLifecycleService::class)->recordAssignmentChanges(
                $mission,
                [$currentPersonnel->id],
                $request->user()->id,
            );

            $missionLabel = MissionRef::label($mission->id);
            $concernTitle = $mission->concern?->title ?? 'Mission';
            $isConfidential = $mission->concern
                && ($mission->concern->visibility === 'private' || $mission->concern->isSensitiveConcern());
            $currentName = trim(($currentPersonnel->user->first_name ?? '').' '.($currentPersonnel->user->last_name ?? ''));
            $recipientName = trim(($recipient->user->first_name ?? '').' '.($recipient->user->last_name ?? ''));

            Notification::create([
                'user_id' => $currentPersonnel->user_id,
                'channel' => 'in_app',
                'event_type' => 'mission_turned_over',
                'title' => 'Mission handed over',
                'body' => $isConfidential
                    ? 'A confidential mission was handed over to the next shift.'
                    : "{$missionLabel} {$concernTitle} was handed over to {$recipientName} for the next shift.",
                'payload' => ['mission_id' => $mission->id],
                'is_read' => false,
                'sent_at' => now(),
            ]);

            Notification::create([
                'user_id' => $recipient->user_id,
                'channel' => 'in_app',
                'event_type' => 'mission_turnover_assigned',
                'title' => 'Mission received for your shift',
                'body' => $isConfidential
                    ? 'A confidential mission is ready for your shift. Sign in to view details.'
                    : "{$missionLabel} {$concernTitle} was handed over by {$currentName} for your ".$currentShift->next()->label().'.',
                'payload' => ['mission_id' => $mission->id],
                'is_read' => false,
                'sent_at' => now(),
            ]);

            Notification::notifyBarangayAdmins(
                $mission->barangay_id,
                'mission_turned_over',
                'Mission handed over to the next shift',
                $isConfidential
                    ? 'Assigned personnel handed a confidential mission over to the next shift.'
                    : "{$missionLabel} {$concernTitle} was handed over by {$currentName} to {$recipientName} for the ".$currentShift->next()->label().' shift.',
                ['mission_id' => $mission->id],
            );

            $recipientId = $recipient->id;
        });

        if ($recipientId) {
            SendMissionAssignmentSms::dispatch($missionId, $recipientId);
        }

        return back()->with('success', 'Mission successfully turned over to the next-shift Tanod.');
    }

    public function updateStatus(Request $request, string $id): RedirectResponse
    {
        $personnel = $this->getPersonnelRecord($request);

        if (! $personnel) {
            abort(403, 'Unauthorized personnel account context.');
        }

        $mission = Mission::whereHas('personnel', function ($query) use ($personnel) {
            $query->where('personnel.id', $personnel->id);
        })->findOrFail($id);
        app(DepartmentMissionAccess::class)->assertCanView($personnel, $mission);

        if ($mission->review_hold_at) {
            return back()->withErrors(['status' => 'This mission is on administrative review hold.']);
        }

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:acknowledged,in_progress'],
        ]);

        $currentStatus = $mission->status->value ?? $mission->status;
        $assignment = MissionAssignment::where('mission_id', $mission->id)
            ->where('personnel_id', $request->user()->id)
            ->whereNull('unassigned_at')
            ->latest('assigned_at')
            ->first();
        $pivotStatus = DB::table('mission_personnel')
            ->where('mission_id', $mission->id)
            ->where('personnel_id', $personnel->id)
            ->value('status');

        if ($validated['status'] === 'acknowledged' && ! in_array($currentStatus, ['assigned', 'acknowledged', 'in_progress'], true)) {
            return back()->withErrors(['status' => 'This mission is no longer awaiting personnel acknowledgment.']);
        }

        if ($validated['status'] === 'in_progress' && (
            $currentStatus !== 'acknowledged'
            || ($assignment && ! $assignment->acknowledged_at)
            || (! $assignment && ! in_array($pivotStatus, ['acknowledged', 'in_progress'], true))
        )) {
            return back()->withErrors(['status' => 'Acknowledge the assignment before starting work, and follow the mission status sequence.']);
        }

        $missionStatus = $validated['status'] === 'acknowledged' && in_array($currentStatus, ['acknowledged', 'in_progress'], true)
            ? $currentStatus
            : $validated['status'];
        $updateData = ['status' => $missionStatus];

        if ($validated['status'] === 'acknowledged' && ! $mission->acknowledged_at) {
            $updateData['acknowledged_at'] = now();
        }

        DB::transaction(function () use ($mission, $personnel, $request, $validated, $updateData, $currentStatus, $missionStatus) {
            $lockedMission = Mission::query()->lockForUpdate()->findOrFail($mission->id);
            if ($lockedMission->review_hold_at) {
                throw ValidationException::withMessages(['status' => 'This mission is on administrative review hold.']);
            }

            $mission->update($updateData);

            DB::table('mission_personnel')
                ->where('mission_id', $mission->id)
                ->where('personnel_id', $personnel->id)
                ->update([
                    'status' => $validated['status'],
                    'acknowledged_at' => $validated['status'] === 'acknowledged' ? now() : DB::raw('acknowledged_at'),
                    'updated_at' => now(),
                ]);

            if ($validated['status'] === 'acknowledged') {
                DB::table('mission_assignments')
                    ->where('mission_id', $mission->id)
                    ->where('personnel_id', $request->user()->id)
                    ->whereNull('unassigned_at')
                    ->update(['acknowledged_at' => now()]);
            }

            app(MissionLifecycleService::class)->recordStatusChange(
                $mission,
                $currentStatus,
                $missionStatus,
                $request->user()->id,
                $validated['status'] === 'acknowledged' ? 'Personnel acknowledged assignment.' : 'Personnel started field work.',
            );
        });

        if ($currentStatus !== $missionStatus) {
            $acknowledged = $missionStatus === 'acknowledged';
            Notification::notifyBarangayAdmins(
                $mission->barangay_id,
                $acknowledged ? 'mission_acknowledged' : 'mission_started',
                $acknowledged ? 'Mission acknowledged' : 'Field work started',
                MissionRef::label($mission->id).($acknowledged
                    ? ' was acknowledged by assigned personnel.'
                    : ' is now in progress.'),
                ['mission_id' => $mission->id],
            );
        }

        return back()->with('success', 'Mission status successfully updated!');
    }

    public function toggleChecklist(Request $request, string $id): RedirectResponse
    {
        $personnel = $this->getPersonnelRecord($request);

        if (! $personnel) {
            abort(403, 'Unauthorized personnel account context.');
        }

        $mission = Mission::whereHas('personnel', function ($query) use ($personnel) {
            $query->where('personnel.id', $personnel->id);
        })->findOrFail($id);
        app(DepartmentMissionAccess::class)->assertCanView($personnel, $mission);

        if ($mission->review_hold_at) {
            return back()->withErrors(['checklist' => 'This mission is on administrative review hold.']);
        }

        $assignment = MissionAssignment::query()
            ->where('mission_id', $mission->id)
            ->where('personnel_id', $request->user()->id)
            ->whereNull('unassigned_at')
            ->latest('assigned_at')
            ->first();
        $pivotStatus = DB::table('mission_personnel')
            ->where('mission_id', $mission->id)
            ->where('personnel_id', $personnel->id)
            ->value('status');
        $assignmentAcknowledged = ($assignment && $assignment->acknowledged_at)
            || in_array($pivotStatus, ['acknowledged', 'in_progress'], true);

        if (! $assignmentAcknowledged) {
            return back()->with('error', 'Acknowledge the assignment before updating its checklist.');
        }

        if (($mission->status->value ?? $mission->status) !== 'in_progress') {
            return back()->with('error', 'Start Field Work before updating the checklist.');
        }

        $validated = $request->validate([
            'item_id' => ['required', 'string', 'exists:mission_checklist_items,id'],
        ]);

        DB::transaction(function () use ($mission, $validated, $request): void {
            $lockedMission = Mission::query()->lockForUpdate()->findOrFail($mission->id);
            if ($lockedMission->review_hold_at) {
                throw ValidationException::withMessages(['checklist' => 'This mission is on administrative review hold.']);
            }
            if (($lockedMission->status->value ?? $lockedMission->status) !== 'in_progress') {
                throw ValidationException::withMessages(['checklist' => 'Start Field Work before updating the checklist.']);
            }

            $checklistItem = MissionChecklistItem::query()
                ->where('mission_id', $lockedMission->id)
                ->whereKey($validated['item_id'])
                ->lockForUpdate()
                ->firstOrFail();
            $newState = ! $checklistItem->is_completed;
            $checklistItem->update([
                'is_completed' => $newState,
                'completed_at' => $newState ? now() : null,
                'completed_by' => $newState ? $request->user()->id : null,
            ]);
        });

        return back();
    }

    public function proofStatus(Request $request, string $id): JsonResponse
    {
        $personnel = $this->getPersonnelRecord($request);
        abort_unless($personnel, 403, 'Unauthorized personnel account context.');
        $mission = Mission::with('concern')->whereHas('personnel', function ($query) use ($personnel) {
            $query->where('personnel.id', $personnel->id);
        })->findOrFail($id);
        app(DepartmentMissionAccess::class)->assertCanView($personnel, $mission);

        return response()->json([
            'mission_id' => $mission->id,
            'proof_submitted' => $mission->proof()->exists(),
        ])->header('Cache-Control', 'no-store');
    }

    private function alreadyCompletedResponse(Mission $mission): RedirectResponse
    {
        return redirect()->route('personnel.missions.show', $mission->id)
            ->with('success', 'This mission already has completion proof. No additional proof was uploaded.')
            ->with('proof_already_submitted', true);
    }

    public function proofForm(Request $request, string $id): Response|RedirectResponse
    {
        $personnel = $this->getPersonnelRecord($request);

        if (! $personnel) {
            abort(403, 'Unauthorized personnel account context.');
        }

        $mission = Mission::with('concern')->whereHas('personnel', function ($query) use ($personnel) {
            $query->where('personnel.id', $personnel->id);
        })->findOrFail($id);
        app(DepartmentMissionAccess::class)->assertCanView($personnel, $mission);

        if ($mission->proof()->exists()) {
            return $this->alreadyCompletedResponse($mission);
        }

        if ($mission->review_hold_at) {
            abort(409, 'This mission is on administrative review hold.');
        }

        $concern = $mission->concern;

        $formattedMission = [
            'id' => $mission->id,
            'display_id' => MissionRef::label($mission->id),
            'title' => $concern?->title ?? 'Untitled Mission',
            'location' => $concern?->locationLabel() ?? 'Unknown location',
            'due_date' => $mission->due_date ? $mission->due_date->format('M d, Y') : 'No due date',
            'work_location' => $concern?->locationLabel() ?? 'Unknown location',
        ];

        return Inertia::render('Personnel/Missions/Proof', [
            'mission' => $formattedMission,
        ]);
    }

    public function editProof(Request $request, string $id): Response
    {
        $personnel = $this->getPersonnelRecord($request);
        abort_unless($personnel, 403, 'Unauthorized personnel account context.');

        $mission = Mission::with(['concern', 'proof.media'])
            ->where('barangay_id', $request->user()->barangay_id)
            ->whereHas('personnel', fn ($query) => $query->where('personnel.id', $personnel->id))
            ->findOrFail($id);
        app(DepartmentMissionAccess::class)->assertCanView($personnel, $mission);
        $this->assertProofCanBeEditedBy($mission, $request->user()->id);

        return Inertia::render('Personnel/Missions/EditProof', [
            'mission' => [
                'id' => $mission->id,
                'display_id' => MissionRef::label($mission->id),
                'title' => $mission->concern?->title ?? 'Untitled Mission',
                'location' => $mission->concern?->locationLabel() ?? 'Unknown location',
            ],
            'proof' => [
                'notes' => $mission->proof->notes,
                'work_location' => $mission->proof->work_location,
                'location_note' => $mission->proof->location_note,
                'work_location_source' => $mission->proof->work_location_source,
                'submitted_at' => $mission->proof->submitted_at?->format('M d, Y g:i A'),
                'photos' => $mission->proof->media
                    ->sortBy('created_at')
                    ->map(fn (MissionProofMedia $media) => app(SensitiveMediaUrl::class)->forProof($mission, $media))
                    ->values()
                    ->all(),
            ],
        ]);
    }

    public function updateProof(Request $request, string $id): RedirectResponse
    {
        $personnel = $this->getPersonnelRecord($request);
        abort_unless($personnel, 403, 'Unauthorized personnel account context.');

        $mission = Mission::where('barangay_id', $request->user()->barangay_id)
            ->whereHas('personnel', fn ($query) => $query->where('personnel.id', $personnel->id))
            ->findOrFail($id);
        app(DepartmentMissionAccess::class)->assertCanView($personnel, $mission);

        $validated = $request->validate([
            'notes' => ['required', 'string', 'min:20', 'max:2000'],
            'work_location' => ['required', 'string', 'max:255'],
            'location_note' => ['nullable', 'string', 'max:500'],
        ]);
        $newValues = [
            'notes' => trim($validated['notes']),
            'work_location' => trim($validated['work_location']),
            'location_note' => filled($validated['location_note'] ?? null)
                ? trim($validated['location_note'])
                : null,
        ];

        $changed = DB::transaction(function () use ($mission, $request, $newValues): bool {
            $lockedMission = Mission::query()->lockForUpdate()->findOrFail($mission->id);
            $proof = MissionProof::query()
                ->where('mission_id', $lockedMission->id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->assertProofCanBeEditedBy($lockedMission, $request->user()->id, $proof);

            $previousValues = [];
            $changedValues = [];
            foreach ($newValues as $field => $value) {
                if ($proof->{$field} !== $value) {
                    $previousValues[$field] = $proof->{$field};
                    $changedValues[$field] = $value;
                }
            }

            if ($changedValues === []) {
                return false;
            }

            $proof->forceFill($changedValues)->save();
            $proof->edits()->create([
                'edited_by' => $request->user()->id,
                'previous_values' => $previousValues,
                'new_values' => $changedValues,
                'created_at' => now(),
            ]);

            return true;
        });

        return redirect()
            ->route('personnel.missions.show', $mission->id)
            ->with('success', $changed
                ? 'Completion report updated. Submitted photos and GPS evidence were not changed.'
                : 'No changes were made to the completion report.');
    }

    private function assertProofCanBeEditedBy(Mission $mission, string $userId, ?MissionProof $proof = null): void
    {
        $status = $mission->status instanceof \BackedEnum ? $mission->status->value : (string) $mission->status;
        $proof ??= $mission->proof;

        abort_unless(
            $status === 'completed'
                && ! $mission->verified_at
                && ! $mission->review_hold_at
                && $proof !== null
                && $proof->submitted_by === $userId,
            409,
            'Only the submitting personnel can edit a completion report before admin verification.',
        );
    }

    public function storeProof(Request $request, string $id): RedirectResponse
    {
        $user = $request->user();
        $personnel = $this->getPersonnelRecord($request);

        if (! $personnel) {
            abort(403, 'Unauthorized personnel account context.');
        }

        $mission = Mission::with('concern')->whereHas('personnel', function ($query) use ($personnel) {
            $query->where('personnel.id', $personnel->id);
        })->findOrFail($id);
        app(DepartmentMissionAccess::class)->assertCanView($personnel, $mission);

        if ($mission->review_hold_at) {
            return back()->withErrors(['status' => 'This mission is on administrative review hold.']);
        }

        $clientSubmissionId = $request->input('client_submission_id');
        if (is_string($clientSubmissionId) && Str::isUuid($clientSubmissionId)) {
            $existingSubmission = MissionProof::where('client_submission_id', $clientSubmissionId)
                ->where('mission_id', $mission->id)
                ->where('submitted_by', $user->id)
                ->first();

            if ($existingSubmission) {
                return redirect()
                    ->route('personnel.missions.index')
                    ->with('success', 'Proof uploaded and mission completed.');
            }
        }

        if ($mission->proof()->exists()) {
            return $this->alreadyCompletedResponse($mission);
        }

        app(MissionLifecycleService::class)->ensureChecklist($mission, $mission->concern);
        $checklistItems = $mission->checklistItems()->get();
        if ($checklistItems->isEmpty() || $checklistItems->contains(fn ($item) => ! $item->is_completed)) {
            return back()->withErrors(['checklist' => 'Complete every prescribed checklist step before submitting proof.']);
        }

        if (($mission->status->value ?? $mission->status) !== 'in_progress') {
            return back()->withErrors(['status' => 'Only an in-progress mission can be completed with proof.']);
        }

        $validated = $request->validate([
            'client_submission_id' => ['required', 'uuid', 'unique:mission_proof,client_submission_id'],
            'notes' => ['required', 'string', 'min:20', 'max:2000'],
            'photos' => ['required', 'array', 'min:1', 'max:5'],
            'photos.*' => [
                'bail',
                'required',
                'image',
                'mimes:jpeg,png,jpg',
                function ($attribute, $value, $fail) {
                    $source = $value->getRealPath() ?: $value->getPathname();
                    $dimensions = is_string($source) && $source !== '' ? @getimagesize($source) : false;
                    $wideEnough = is_array($dimensions)
                        && min((int) $dimensions[0], (int) $dimensions[1]) >= 480
                        && max((int) $dimensions[0], (int) $dimensions[1]) >= 720;
                    if (! $wideEnough) {
                        $fail('Each proof photo must be at least 720 × 480 pixels in either orientation.');
                    }
                },
                'max:5120',
            ],
            'work_location' => ['required', 'string', 'max:255'],
            'work_location_source' => ['required', 'in:onsite_gps,mission_location,manual'],
            'location_note' => ['nullable', 'string', 'max:500'],
            'latitude' => ['required_if:work_location_source,onsite_gps', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['required_if:work_location_source,onsite_gps', 'nullable', 'numeric', 'between:-180,180'],
            'location_accuracy_m' => ['required_if:work_location_source,onsite_gps', 'nullable', 'numeric', 'between:0,999999.99'],
        ], [
            'photos.*.image' => 'Each proof photo must be a JPG or PNG image.',
            'photos.*.mimes' => 'Use JPG or PNG proof photos. Convert HEIC or other formats before uploading.',
            'photos.*.max' => 'Each proof photo must be 5 MB or smaller.',
            'photos.*.dimensions' => 'Each proof photo must be at least 720 × 480 pixels in either orientation.',
        ]);

        $storedPhotos = [];
        try {
            $submissionResult = DB::transaction(function () use ($request, $mission, $user, $personnel, $validated, &$storedPhotos) {
                $lockedMission = Mission::with('concern')
                    ->whereHas('personnel', fn ($query) => $query->where('personnel.id', $personnel->id))
                    ->whereKey($mission->id)
                    ->lockForUpdate()
                    ->firstOrFail();
                app(DepartmentMissionAccess::class)->assertCanView($personnel, $lockedMission);
                if ($lockedMission->review_hold_at) {
                    throw ValidationException::withMessages(['status' => 'This mission is on administrative review hold.']);
                }

                $existingSubmission = MissionProof::where('client_submission_id', $validated['client_submission_id'])
                    ->where('mission_id', $lockedMission->id)
                    ->where('submitted_by', $user->id)
                    ->exists();
                if ($existingSubmission) {
                    return 'retry';
                }

                if ($lockedMission->proof()->exists()) {
                    return 'already_completed';
                }

                if (($lockedMission->status->value ?? $lockedMission->status) !== 'in_progress') {
                    throw ValidationException::withMessages(['status' => 'Only an in-progress mission can be completed with proof.']);
                }

                $lifecycle = app(MissionLifecycleService::class);
                $lifecycle->ensureChecklist($lockedMission, $lockedMission->concern);
                $checklistItems = $lockedMission->checklistItems()->lockForUpdate()->get();
                if ($checklistItems->isEmpty() || $checklistItems->contains(fn ($item) => ! $item->is_completed)) {
                    throw ValidationException::withMessages(['checklist' => 'Complete every prescribed checklist step before submitting proof.']);
                }

                $previousStatus = $lockedMission->status->value ?? $lockedMission->status;
                $proof = MissionProof::create([
                    'mission_id' => $lockedMission->id,
                    'submitted_by' => $user->id,
                    'client_submission_id' => $validated['client_submission_id'],
                    'notes' => $validated['notes'],
                    'latitude' => $validated['latitude'] ?? null,
                    'longitude' => $validated['longitude'] ?? null,
                    'location_accuracy_m' => $validated['location_accuracy_m'] ?? null,
                    'work_location' => $validated['work_location'],
                    'work_location_source' => $validated['work_location_source'],
                    'location_note' => $validated['location_note'] ?? null,
                ]);

                foreach ($request->file('photos') as $photo) {
                    try {
                        $sanitized = app(ImageSanitizer::class)->sanitize($photo);
                        $bytes = $sanitized['bytes'];
                        $extension = $sanitized['extension'];
                    } catch (\Throwable $exception) {
                        throw ValidationException::withMessages([
                            'photos' => 'Use valid JPG, PNG, or WebP proof photos.',
                        ]);
                    }

                    $filePath = 'proofs/'.(string) Str::uuid().'.'.$extension;
                    try {
                        if (Storage::disk('local')->put($filePath, $bytes) === false) {
                            throw UnableToWriteFile::atLocation($filePath, 'Private storage did not accept a photo for mission '.$lockedMission->id.'.');
                        }
                    } catch (FilesystemException $exception) {
                        report($exception);

                        throw ValidationException::withMessages([
                            'photos' => 'We could not save the proof photos. Your mission is still in progress. Please try again.',
                        ]);
                    }
                    $storedPhotos[] = $filePath;

                    MissionProofMedia::create([
                        'proof_id' => $proof->id,
                        'storage_key' => $filePath,
                        'mime_type' => $photo->getMimeType(),
                    ]);
                }

                $lockedMission->update([
                    'status' => 'completed',
                    'completed_at' => now(),
                ]);
                $lifecycle->recordStatusChange(
                    $lockedMission,
                    $previousStatus,
                    'completed',
                    $user->id,
                    'Personnel submitted photo proof and work details after completing all checklist steps.',
                );

                return 'submitted';
            });
        } catch (\Throwable $exception) {
            if ($storedPhotos !== []) {
                try {
                    Storage::disk('local')->delete($storedPhotos);
                } catch (\Throwable $cleanupException) {
                    report($cleanupException);
                }
            }

            throw $exception;
        }

        if ($submissionResult === 'already_completed') {
            return $this->alreadyCompletedResponse($mission);
        }

        if ($submissionResult === 'retry') {
            return redirect()
                ->route('personnel.missions.index')
                ->with('success', 'Proof uploaded and mission completed.');
        }

        Notification::notifyBarangayAdmins(
            $mission->barangay_id,
            'proof_uploaded',
            'New proof uploaded',
            'Personnel submitted proof for '.MissionRef::label($mission->id).'.',
            ['mission_id' => $mission->id, 'concern_id' => $mission->concern_id],
        );

        return redirect()
            ->route('personnel.missions.index')
            ->with('success', 'Incredible work! Proof uploaded and mission completed.');
    }
}
