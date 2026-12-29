<?php

namespace App\Http\Controllers\Admin;

use App\Enums\PersonnelShift;
use App\Http\Controllers\Controller;
use App\Jobs\SendMissionAssignmentSms;
use App\Models\Concern;
use App\Models\Mission;
use App\Models\MissionResolutionPost;
use App\Models\Notification;
use App\Models\Personnel;
use App\Models\ResidentProfile;
use App\Models\User;
use App\Services\Concerns\ConcernResolutionDeadline;
use App\Services\Missions\MissionDepartmentAssignment;
use App\Services\Missions\MissionLifecycleService;
use App\Services\PersonnelRosterService;
use App\Services\Missions\MissionResolutionPostBuilder;
use App\Services\ResidentReportWarningService;
use App\Services\Sms\SmsGatewayInterface;
use App\Support\ConcernStatusUpdate;
use App\Support\MissionRef;
use App\Support\MissionWorkload;
use App\Support\SensitiveMediaUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class MissionController extends Controller
{
    public function index(Request $request): Response
    {
        $barangayId = $request->user()->barangay_id;
        $archivedView = $request->boolean('archived');
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'filter' => ['nullable', 'in:all,assigned,in_progress,completed,verified,overdue,past_due,merged'],
            'sort' => ['nullable', 'in:priority,newest,due_date'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
        $search = trim((string) ($validated['search'] ?? ''));
        $filter = $validated['filter'] ?? 'all';
        $sort = $validated['sort'] ?? 'priority';
        $perPage = (int) ($validated['per_page'] ?? 25);

        $concerns = Concern::where('barangay_id', $barangayId)
            ->whereNull('duplicate_of_id')
            ->when(
                $archivedView,
                fn ($query) => $query->whereNotNull('archived_at'),
                fn ($query) => $query->whereNull('archived_at'),
            )
            ->whereHas('mission', fn ($mission) => $mission->where('barangay_id', $barangayId))
            ->with(['category', 'duplicateOf', 'mission.personnel.user'])
            ->withCount([
                'votes as priority_upvotes_count' => fn ($votes) => $votes->where('vote', 1),
                'duplicates as priority_duplicate_count',
            ]);

        if ($search !== '') {
            $concerns->where(function ($query) use ($search) {
                $query->where('title', 'like', "%{$search}%")
                    ->orWhere('address_text', 'like', "%{$search}%")
                    ->orWhereHas('mission', function ($mission) use ($search) {
                        $mission->where('id', 'like', "%{$search}%")
                            ->orWhereHas('personnel.user', function ($user) use ($search) {
                                $user->where('first_name', 'like', "%{$search}%")
                                    ->orWhere('last_name', 'like', "%{$search}%");
                            });
                    });
            });
        }

        if ($filter === 'assigned') {
            $concerns->whereHas('mission', fn ($q) => $q->whereIn('status', ['assigned', 'acknowledged']));
        } elseif ($filter === 'in_progress') {
            $concerns->whereHas('mission', fn ($q) => $q->where('status', 'in_progress'));
        } elseif ($filter === 'completed') {
            $concerns->whereHas('mission', fn ($q) => $q->where('status', 'completed'));
        } elseif ($filter === 'verified') {
            $concerns->whereHas('mission', fn ($q) => $q->where('status', 'verified'));
        } elseif ($filter === 'overdue') {
            $concerns->whereHas('mission', fn ($q) => $q->where(function ($overdue) {
                $overdue->where('is_overdue', true)->orWhere('is_escalated', true);
            })->where('status', '!=', 'verified'));
        } elseif ($filter === 'past_due') {
            $concerns->whereHas('mission', fn ($q) => $q->whereNotNull('due_date')->whereDate('due_date', '<', now()));
        } elseif ($filter === 'merged') {
            $concerns->whereHas('duplicates');
        }

        if ($sort === 'newest') {
            $concerns->orderByDesc('created_at')->orderBy('id');
        } elseif ($sort === 'due_date') {
            $concerns->orderByRaw('(select min(missions.due_date) from missions where missions.concern_id = concerns.id and missions.barangay_id = ?) asc', [$barangayId])
                ->orderByDesc('created_at')
                ->orderBy('id');
        } else {
            $concerns->orderByRaw("(CASE severity WHEN 'critical' THEN 400 WHEN 'high' THEN 300 WHEN 'medium' THEN 200 WHEN 'low' THEN 100 ELSE 150 END + priority_upvotes_count * 30 + priority_duplicate_count * 10) DESC")
                ->orderByDesc('created_at')
                ->orderBy('id');
        }

        $concernPage = $concerns->paginate($perPage)->withQueryString();
        $concerns = $concernPage->getCollection();

        $deadlinePolicy = app(ConcernResolutionDeadline::class);
        $mappedMissions = $concerns->map(function ($concern) use ($deadlinePolicy) {
            $mission = $concern->mission;

            $rawId = $mission ? $mission->id : $concern->id;

            $assigneeNames = $mission?->personnel?->map(function ($p) {
                return trim(($p->user?->first_name ?? '').' '.($p->user?->last_name ?? ''));
            })->filter()->implode(', ') ?: null;

            $personnelIds = $mission?->personnel?->pluck('id')->values()->toArray() ?? [];
            $statusStr = $mission ? ($mission->status->value ?? $mission->status) : 'assigned';

            // Calculate priority score for ranking
            $severityScore = match ($concern->severity) {
                'critical' => 400,
                'high' => 300,
                'medium' => 200,
                'low' => 100,
                default => 150,
            };
            $upvotes = (int) $concern->priority_upvotes_count;
            $mergedCount = (int) $concern->priority_duplicate_count;
            $priorityScore = $severityScore + ($upvotes * 30) + ($mergedCount * 10);

            return [
                'id' => $rawId,
                'has_mission' => (bool) $mission,
                'display_id' => $mission
                    ? 'MS-'.strtoupper(substr(str_replace('-', '', (string) $rawId), -8))
                    : 'CR-'.strtoupper(substr(str_replace('-', '', (string) $concern->id), -8)),
                'concern_id' => $concern->id,
                'concern_title' => $concern->title,
                'location' => $concern->locationLabel(),
                'assignee' => $assigneeNames,
                'personnel_ids' => $personnelIds,
                'department' => $mission?->department, // Safely returns string
                'department_label' => $mission?->department, // Safely returns string
                'priority' => match ($concern->severity) {
                    'critical', 'high' => 'high',
                    'low' => 'low',
                    default => 'med',
                },
                'priority_score' => $priorityScore,
                'status' => $statusStr,
                'due_date' => $mission && $mission->due_date ? $mission->due_date->format('M d, Y') : 'Not set',
                'due_date_iso' => $mission?->due_date?->toDateString(),
                'max_due_date' => $deadlinePolicy->deadlineFor($concern)->toDateString(),
                'is_overdue' => $mission ? (bool) $mission->is_overdue : false,
                'is_past_due' => MissionWorkload::isPastDue($mission),
                'is_escalated' => $mission ? (bool) $mission->is_escalated : false,
                'merged_duplicates_count' => $mergedCount,
                'has_merged_duplicates' => $mergedCount > 0,
                'archived_at' => $concern->archived_at?->format('M d, Y g:i A'),
            ];
        })->values();

        // Assign numerical Rank (1, 2, 3...)
        $rankOffset = ($concernPage->currentPage() - 1) * $concernPage->perPage();
        $missions = $mappedMissions->map(function ($m, $index) use ($rankOffset) {
            $m['rank'] = $rankOffset + $index + 1;

            return $m;
        });

        $countBase = Concern::query()
            ->where('barangay_id', $barangayId)
            ->whereNull('duplicate_of_id')
            ->when(
                $archivedView,
                fn ($query) => $query->whereNotNull('archived_at'),
                fn ($query) => $query->whereNull('archived_at'),
            )
            ->whereHas('mission', fn ($mission) => $mission->where('barangay_id', $barangayId));

        if ($search !== '') {
            $countBase->where(function ($query) use ($search) {
                $query->where('title', 'like', "%{$search}%")
                    ->orWhere('address_text', 'like', "%{$search}%")
                    ->orWhereHas('mission', function ($mission) use ($search) {
                        $mission->where('id', 'like', "%{$search}%")
                            ->orWhereHas('personnel.user', function ($user) use ($search) {
                                $user->where('first_name', 'like', "%{$search}%")
                                    ->orWhere('last_name', 'like', "%{$search}%");
                            });
                    });
            });
        }

        $countFor = function (string $status) use ($countBase) {
            $query = (clone $countBase);
            if ($status === 'all') {
                return $query->count();
            }
            if ($status === 'assigned') {
                return $query->whereHas('mission', fn ($q) => $q->whereIn('status', ['assigned', 'acknowledged']))->count();
            }
            if ($status === 'overdue') {
                return $query->whereHas('mission', fn ($q) => $q->where(function ($overdue) {
                    $overdue->where('is_overdue', true)->orWhere('is_escalated', true);
                })->where('status', '!=', 'verified'))->count();
            }
            if ($status === 'past_due') {
                return $query->whereHas('mission', fn ($q) => $q->whereNotNull('due_date')->whereDate('due_date', '<', now()))->count();
            }
            if ($status === 'merged') {
                return $query->whereHas('duplicates')->count();
            }
            return $query->whereHas('mission', fn ($q) => $q->where('status', $status))->count();
        };

        $counts = [
            'all' => $countFor('all'),
            'assigned' => $countFor('assigned'),
            'acknowledged' => $countFor('acknowledged'),
            'in_progress' => $countFor('in_progress'),
            'completed' => $countFor('completed'),
            'verified' => $countFor('verified'),
            'overdue' => $countFor('overdue'),
            'past_due' => $countFor('past_due'),
            'merged' => $countFor('merged'),
        ];

        User::where('barangay_id', $barangayId)
            ->where('role', 'personnel')
            ->each(function ($user) {
                Personnel::firstOrCreate(['user_id' => $user->id]);
            });

        $personnelList = Personnel::with('user')
            ->whereHas('user', function ($q) use ($barangayId) {
                $q->where('barangay_id', $barangayId)
                    ->where('role', 'personnel')
                    ->where('is_active', 1);
            })
            ->get()
            ->map(function ($personnel) {
                $schedule = app(PersonnelRosterService::class)
                    ->scheduleFor($personnel, now(config('app.timezone'))->toDateString());

                return [
                    'id' => $personnel->id,
                    'name' => trim(($personnel->user?->first_name ?? '').' '.($personnel->user?->last_name ?? '')),
                    'role' => $personnel->role ?? 'Role not set',
                    'role_value' => $personnel->role,
                    'department' => $personnel->department,
                    'department_label' => $personnel->department,
                    'shift_label' => $personnel->hasShiftSchedule()
                        ? PersonnelShift::tryFrom($schedule?->shift_code ?? '')?->hours()
                        : null,
                ];
            });

        return Inertia::render('Admin/Missions/Index', [
            'missions' => $missions->values(),
            'archived_view' => $archivedView,
            'counts' => $counts,
            'personnel' => $personnelList,
            'pagination' => [
                'current_page' => $concernPage->currentPage(),
                'last_page' => max(1, $concernPage->lastPage()),
                'per_page' => $concernPage->perPage(),
                'total' => $concernPage->total(),
            ],
            'filters' => [
                'search' => $search,
                'filter' => $filter,
                'sort' => $sort,
                'per_page' => $perPage,
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $validated = $request->validate([
            'concern_id' => ['required', 'exists:concerns,id'],
            'personnel_ids' => ['required', 'array', 'min:1'],
            'personnel_ids.*' => ['exists:personnel,id'],
        ]);

        $barangayId = $request->user()->barangay_id;
        $concern = Concern::where('barangay_id', $barangayId)->findOrFail($validated['concern_id']);

        $deadlinePolicy = app(ConcernResolutionDeadline::class);
        $lifecycle = app(MissionLifecycleService::class);
        if (! $lifecycle->areActivePersonnelInBarangay($validated['personnel_ids'], $barangayId)) {
            return back()->withErrors(['personnel_ids' => 'Select active personnel from this barangay only.']);
        }
        $department = app(MissionDepartmentAssignment::class)->departmentFor($concern, $validated['personnel_ids']);

        $maxDueDate = $deadlinePolicy->deadlineFor($concern)->toDateString();
        $validated['due_date'] = $request->validate([
            'due_date' => ['nullable', 'date', 'before_or_equal:'.$maxDueDate],
        ], [
            'due_date.before_or_equal' => 'RA 11032 compliance: this due date exceeds the allowed resolution deadline.',
        ])['due_date'] ?? null;

        $existingMission = Mission::where('concern_id', $concern->id)->first();
        $existingStatus = $existingMission?->status->value ?? $existingMission?->status;
        $previousDueDate = $existingMission?->due_date?->toDateString();
        $updatedDueDate = $validated['due_date'] ?? $deadlinePolicy->deadlineFor($concern)->toDateString();
        $departmentChanged = $existingMission !== null && $existingMission->department !== $department;
        if (in_array($existingStatus, ['completed', 'verified', 'cancelled'], true)) {
            return back()->withErrors(['concern_id' => 'Closed missions cannot be reassigned.']);
        }

        $newlyAssignedPersonnelIds = [];
        $detachedPersonnelIds = [];
        $missionId = null;

        DB::transaction(function () use ($validated, $concern, $request, $barangayId, $deadlinePolicy, $lifecycle, $existingMission, $department, &$newlyAssignedPersonnelIds, &$detachedPersonnelIds, &$missionId) {
            $previousStatus = $existingMission
                ? ($existingMission->status->value ?? $existingMission->status)
                : null;
            $mission = Mission::updateOrCreate(
                ['concern_id' => $concern->id],
                [
                    'barangay_id' => $concern->barangay_id,
                    'department' => $department,
                    'status' => $previousStatus ?? 'assigned',
                    'due_date' => $validated['due_date'] ?? $deadlinePolicy->deadlineFor($concern)->toDateString(),
                    'acknowledged_at' => $existingMission?->acknowledged_at,
                    'is_escalated' => $existingMission?->is_escalated ?? false,
                    'created_by' => $request->user()->id,
                ]
            );
            $missionId = $mission->id;

            $syncData = [];
            foreach ($validated['personnel_ids'] as $personnelId) {
                $existingPivot = DB::table('mission_personnel')
                    ->where('mission_id', $mission->id)
                    ->where('personnel_id', $personnelId)
                    ->first();

                if (! $existingPivot) {
                    $newlyAssignedPersonnelIds[] = (string) $personnelId;
                }

                $syncData[$personnelId] = [
                    'id' => $existingPivot ? $existingPivot->id : (string) Str::uuid(),
                    'assigned_by' => $request->user()->id,
                    'status' => 'assigned',
                    'created_at' => $existingPivot ? $existingPivot->created_at : now(),
                    'updated_at' => now(),
                ];
            }

            $assignmentChanges = $mission->personnel()->sync($syncData);
            $hasNewAssignments = $assignmentChanges['attached'] !== [];
            $detachedPersonnelIds = $assignmentChanges['detached'];

            $isConfidential = $concern->visibility === 'private' || $concern->isSensitiveConcern();
            foreach ($assignmentChanges['attached'] as $assignedPersonnelId) {
                $personnelRecord = Personnel::with('user')->find($assignedPersonnelId);
                if (! $personnelRecord?->user_id) {
                    continue;
                }

                Notification::create([
                    'user_id' => $personnelRecord->user_id,
                    'barangay_id' => $barangayId,
                    'channel' => 'in_app',
                    'event_type' => 'new_mission_assigned',
                    'title' => 'New mission assigned',
                    'body' => $isConfidential
                        ? 'A confidential assignment is ready. Sign in to view details.'
                        : MissionRef::label($mission->id).' '.$concern->title.' — due '.($mission->due_date ? $mission->due_date->format('M d, Y') : 'soon').'.',
                    'payload' => ['mission_id' => $mission->id],
                    'is_read' => false,
                ]);
            }

            if ($hasNewAssignments) {
                $mission->update([
                    'status' => 'assigned',
                    'acknowledged_at' => null,
                    'is_escalated' => false,
                ]);
            }

            $lifecycle->recordAssignmentChanges(
                $mission,
                $assignmentChanges['detached'],
                $request->user()->id,
            );
            $lifecycle->ensureChecklist($mission, $concern);

            if ($previousStatus !== 'assigned' && ($previousStatus === null || $hasNewAssignments)) {
                $lifecycle->recordStatusChange($mission, $previousStatus, 'assigned', $request->user()->id, 'Admin assigned or reassigned personnel.');
            }

            DB::table('audit_logs')->insert([
                'barangay_id' => $barangayId,
                'actor_id' => Auth::id(),
                'action' => 'CREATE',
                'entity_type' => 'Mission',
                'entity_id' => $mission->id,
                'metadata' => json_encode(['details' => 'Updated personnel assignments for mission/concern: '.$concern->title]),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);
        });

        foreach ($newlyAssignedPersonnelIds as $personnelId) {
            SendMissionAssignmentSms::dispatch($missionId, $personnelId);
        }

        if ($existingMission === null && $concern->reporter_id) {
            Notification::create([
                'user_id' => $concern->reporter_id,
                'channel' => 'in_app',
                'event_type' => 'concern_mission_assigned',
                'title' => 'Response mission assigned',
                'body' => 'Barangay staff assigned a response mission to your concern. Open the report for updates.',
                'payload' => ['concern_id' => $concern->id, 'mission_id' => $missionId],
                'is_read' => false,
                'sent_at' => now(),
            ]);
        }

        if (
            $existingMission !== null
            && $concern->reporter_id
            && ($newlyAssignedPersonnelIds !== [] || $detachedPersonnelIds !== [])
        ) {
            Notification::create([
                'user_id' => $concern->reporter_id,
                'channel' => 'in_app',
                'event_type' => 'concern_response_team_updated',
                'title' => 'Response team updated',
                'body' => 'Barangay staff updated the response team for your concern.',
                'payload' => ['concern_id' => $concern->id, 'mission_id' => $missionId],
                'is_read' => false,
                'sent_at' => now(),
            ]);
        }

        if ($existingMission !== null && ($previousDueDate !== $updatedDueDate || $departmentChanged)) {
            $mission = Mission::with(['personnel.user', 'concern'])->findOrFail($missionId);
            $isConfidential = $mission->concern->visibility === 'private' || $mission->concern->isSensitiveConcern();
            foreach ($mission->personnel as $personnel) {
                if (! $personnel->user_id || in_array($personnel->id, $newlyAssignedPersonnelIds, true)) {
                    continue;
                }

                Notification::create([
                    'user_id' => $personnel->user_id,
                    'channel' => 'in_app',
                    'event_type' => 'mission_updated',
                    'title' => 'Mission details updated',
                    'body' => $isConfidential
                        ? 'An assigned mission has been updated. Sign in to view the latest details.'
                        : 'The due date or department for '.MissionRef::label($mission->id).' was updated.',
                    'payload' => ['mission_id' => $mission->id],
                    'is_read' => false,
                    'sent_at' => now(),
                ]);
            }
        }

        if ($detachedPersonnelIds !== []) {
            $formerAssignees = Personnel::with('user')->whereIn('id', $detachedPersonnelIds)->get();
            foreach ($formerAssignees as $personnel) {
                if (! $personnel->user_id) {
                    continue;
                }

                Notification::create([
                    'user_id' => $personnel->user_id,
                    'channel' => 'in_app',
                    'event_type' => 'mission_assignment_removed',
                    'title' => 'Mission assignment changed',
                    'body' => 'A mission assignment was removed from your active queue. Contact your administrator if you need more information.',
                    'is_read' => false,
                    'sent_at' => now(),
                ]);
            }
        }

        return back()->with('success', 'Personnel assignments successfully updated!');
    }

    public function show(Request $request, string $id): Response|RedirectResponse
    {
        $barangayId = $request->user()->barangay_id;

        $mission = Mission::where('barangay_id', $barangayId)
            ->with([
                'concern.media',
                'concern.subcategory',
                'concern.duplicates.reporter',
                'concern.duplicates.media',
                'concern.duplicates.subcategory',
                'proof.media',
                'proof.edits.editor',
                'proof.submitter',
                'personnel.user',
                'resolutionPost',
                'checklistItems.creator',
                'externalAgencyReferrals.updates.user',
            ])
            ->find($id);

        if (! $mission) {
            $concern = Concern::where('barangay_id', $barangayId)->find($id);
            if (! $concern) {
                abort(404);
            }

            $existing = Mission::where('barangay_id', $barangayId)
                ->where('concern_id', $concern->id)
                ->first();

            return $existing
                ? redirect()->route('admin.missions.show', $existing->id)
                : redirect()->route('admin.reports.show', $concern->id);
        }

        $concern = $mission->concern;
        $missionStatus = $mission->status->value ?? $mission->status;
        if (in_array($missionStatus, ['assigned', 'acknowledged', 'in_progress'], true)) {
            app(MissionLifecycleService::class)->ensureChecklist($mission, $concern);
            $mission->load('checklistItems.creator');
        }
        $pendingReviewRequest = DB::table('concern_review_requests')
            ->join('users as reporter', 'concern_review_requests.reported_by', '=', 'reporter.id')
            ->where('concern_review_requests.mission_id', $mission->id)
            ->where('concern_review_requests.status', 'pending')
            ->select(
                'concern_review_requests.id',
                'concern_review_requests.kind',
                'concern_review_requests.evidence',
                'concern_review_requests.created_at',
                'reporter.first_name',
                'reporter.last_name',
            )
            ->first();
        $concernImages = $concern->media?->map(fn ($media) => app(SensitiveMediaUrl::class)->forConcern($concern, $media))->toArray() ?? [];
        $proofPhotos = $mission->proof?->media?->map(fn ($media) => app(SensitiveMediaUrl::class)->forProof($mission, $media))->toArray() ?? [];

        $assigneeNames = $mission->personnel->map(function ($p) {
            return trim(($p->user?->first_name ?? '').' '.($p->user?->last_name ?? ''));
        })->filter()->implode(', ') ?: 'Unassigned';

        $mergedDuplicates = $concern->duplicates->map(function ($dup) {
            return [
                'id' => $dup->id,
                'title' => $dup->title,
                'description' => $dup->description,
                'reporter_name' => trim(($dup->reporter?->first_name ?? '').' '.($dup->reporter?->last_name ?? '')),
                'reporter_mobile' => $dup->reporter?->mobile,
                'submitted_at' => $dup->created_at->format('M d, Y g:i A'),
                'images' => $dup->media->map(fn ($media) => app(SensitiveMediaUrl::class)->forConcern($dup, $media))->values()->toArray(),
            ];
        });

        return Inertia::render('Admin/Missions/Show', [
            'mission' => [
                'id' => $mission->id,
                'concern_id' => $concern->id,
                'title' => $concern->title,
                'location' => $concern->locationLabel(),
                'priority' => $concern->severity === 'critical' ? 'high' : 'med',
                'status' => $missionStatus,
                'review_hold_at' => $mission->review_hold_at?->format('M d, Y g:i A'),
                'proof_submitted' => $mission->proof !== null,
                'checklist' => $mission->checklistItems->sortBy('step_order')->map(fn ($item) => [
                    'id' => $item->id,
                    'label' => $item->description,
                    'source' => $item->source ?? 'generated',
                    'policy_reference' => $item->policy_reference,
                    'created_by_name' => $item->creator
                        ? trim($item->creator->first_name.' '.$item->creator->last_name)
                        : null,
                    'done' => (bool) $item->is_completed,
                ])->values()->all(),
                'review_request' => $pendingReviewRequest ? [
                    'id' => $pendingReviewRequest->id,
                    'kind' => $pendingReviewRequest->kind,
                    'evidence' => $pendingReviewRequest->evidence,
                    'reported_by' => trim($pendingReviewRequest->first_name.' '.$pendingReviewRequest->last_name),
                    'created_at' => $pendingReviewRequest->created_at,
                ] : null,
                'department' => $mission->department, // Safe string
                'department_label' => $mission->department, // Safe string
                'due_date' => $mission->due_date ? $mission->due_date->format('M d, Y') : null,
                'is_overdue' => (bool) $mission->is_overdue,
                'brief' => $concern->description,
                'assignee' => $assigneeNames,
                'assigned_personnel' => $mission->personnel->map(fn ($personnel) => [
                    'id' => $personnel->id,
                    'name' => trim(($personnel->user?->first_name ?? '').' '.($personnel->user?->last_name ?? '')),
                    'role' => $personnel->role ?? 'Role not set',
                    'sms_enabled' => (bool) $personnel->sms_enabled,
                    'has_mobile' => filled($personnel->user?->mobile),
                ])->values(),
                'available_personnel' => Personnel::with('user')
                    ->whereNotIn('id', $mission->personnel->pluck('id'))
                    ->whereNotNull('department')
                    ->where('department', $mission->department)
                    ->when($concern->categoryDefinition(), fn ($query, $definition) => $query->whereIn('role', $definition->roles()))
                    ->whereHas('user', fn ($query) => $query
                        ->where('barangay_id', $barangayId)
                        ->where('role', 'personnel')
                        ->where('is_active', true))
                    ->get()
                    ->map(function ($personnel) {
                        $schedule = app(PersonnelRosterService::class)
                            ->scheduleFor($personnel, now(config('app.timezone'))->toDateString());

                        return [
                        'id' => $personnel->id,
                        'name' => trim(($personnel->user?->first_name ?? '').' '.($personnel->user?->last_name ?? '')),
                        'role' => $personnel->role ?? 'Role not set',
                        'department' => $personnel->department,
                        'department_label' => $personnel->department,
                        'shift_label' => $personnel->hasShiftSchedule()
                            ? PersonnelShift::tryFrom($schedule?->shift_code ?? '')?->hours()
                            : null,
                        ];
                    })->values(),
                'images' => $concernImages,
                'proof_notes' => $mission->proof?->notes,
                'proof_submitted_by' => $mission->proof?->submitter
                    ? trim($mission->proof->submitter->first_name.' '.$mission->proof->submitter->last_name)
                    : null,
                'proof_photos' => $proofPhotos,
                'proof_latitude' => $mission->proof?->latitude,
                'proof_longitude' => $mission->proof?->longitude,
                'proof_location_accuracy_m' => $mission->proof?->location_accuracy_m,
                'proof_work_location' => $mission->proof?->work_location,
                'proof_work_location_source' => $mission->proof?->work_location_source,
                'proof_location_note' => $mission->proof?->location_note,
                'proof_submitted_at' => $mission->proof?->submitted_at?->format('M d, Y g:i A'),
                'proof_edit_history' => $mission->proof
                    ? $mission->proof->edits->map(fn ($edit) => [
                        'edited_at' => $edit->created_at?->format('M d, Y g:i A'),
                        'edited_by' => trim(($edit->editor?->first_name ?? '').' '.($edit->editor?->last_name ?? '')) ?: 'Staff account unavailable',
                        'previous_values' => $edit->previous_values,
                        'new_values' => $edit->new_values,
                    ])->values()->all()
                    : [],
                'resolution_post' => $mission->resolutionPost && ! $mission->resolutionPost->is_published ? [
                    'id' => $mission->resolutionPost->id,
                    'title' => $mission->resolutionPost->title,
                    'body' => $mission->resolutionPost->body,
                    'media_ids' => $mission->resolutionPost->media_ids ?? [],
                    'images' => $mission->proof?->media
                        ->whereIn('id', $mission->resolutionPost->media_ids ?? [])
                        ->map(fn ($media) => [
                            'id' => $media->id,
                            'url' => app(SensitiveMediaUrl::class)->forProof($mission, $media),
                        ])
                        ->values()
                        ->all() ?? [],
                ] : null,
                'assigned_at' => $mission->created_at->format('M d, Y'),
                'merged_duplicates' => $mergedDuplicates,
                'external_referrals' => $mission->externalAgencyReferrals
                    ->sortByDesc('updated_at')
                    ->values()
                    ->map(fn ($referral) => $referral->toPageData())
                    ->all(),
            ],
        ]);
    }

    public function addPersonnel(Request $request, string $missionId): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify mission assignments.');
        }

        $validated = $request->validate([
            'personnel_ids' => ['required', 'array', 'min:1'],
            'personnel_ids.*' => ['required', 'string', 'exists:personnel,id'],
        ]);

        $mission = Mission::where('barangay_id', $request->user()->barangay_id)
            ->with('personnel')
            ->findOrFail($missionId);
        $status = $mission->status->value ?? $mission->status;
        if (in_array($status, ['completed', 'verified', 'cancelled'], true)) {
            return back()->with('error', 'Closed missions cannot receive additional personnel.');
        }

        $personnelIds = array_values(array_unique($validated['personnel_ids']));
        $mission->loadMissing('concern.subcategory');
        $lifecycle = app(MissionLifecycleService::class);
        if (! $lifecycle->areActivePersonnelInBarangay($personnelIds, $request->user()->barangay_id)) {
            return back()->withErrors(['personnel_ids' => 'Select active personnel from this barangay only.']);
        }
        $department = app(MissionDepartmentAssignment::class)->departmentFor($mission->concern, $personnelIds);
        if ($department !== $mission->department) {
            return back()->withErrors(['personnel_ids' => 'Additional personnel must belong to this mission department.']);
        }

        $currentlyAssignedIds = $mission->personnel->pluck('id')->all();
        $newPersonnelIds = array_values(array_diff($personnelIds, $currentlyAssignedIds));
        if ($newPersonnelIds === []) {
            return back()->withErrors(['personnel_ids' => 'Select at least one person who is not already assigned.']);
        }

        DB::transaction(function () use ($mission, $newPersonnelIds, $request, $lifecycle) {
            $syncData = [];
            foreach ($newPersonnelIds as $personnelId) {
                $syncData[$personnelId] = [
                    'id' => (string) Str::uuid(),
                    'assigned_by' => $request->user()->id,
                    'status' => 'assigned',
                ];
            }
            $mission->personnel()->syncWithoutDetaching($syncData);

            $newPersonnel = Personnel::with('user')->whereIn('id', $newPersonnelIds)->get();
            $isConfidential = $mission->concern->visibility === 'private' || $mission->concern->isSensitiveConcern();
            foreach ($newPersonnel as $personnel) {
                if ($personnel->user_id) {
                    Notification::create([
                        'user_id' => $personnel->user_id,
                        'barangay_id' => $mission->barangay_id,
                        'channel' => 'in_app',
                        'event_type' => 'new_mission_assigned',
                        'title' => 'New mission assigned',
                        'body' => $isConfidential
                            ? 'A confidential assignment is ready. Sign in to view details.'
                            : MissionRef::label($mission->id).' '.$mission->concern->title.' — due '.($mission->due_date?->format('M d, Y') ?? 'soon').'.',
                        'payload' => ['mission_id' => $mission->id],
                        'is_read' => false,
                    ]);
                }
            }

            $lifecycle->recordAssignmentChanges($mission, [], $request->user()->id);
            DB::table('audit_logs')->insert([
                'barangay_id' => $mission->barangay_id,
                'actor_id' => $request->user()->id,
                'action' => 'ADD_MISSION_PERSONNEL',
                'entity_type' => 'Mission',
                'entity_id' => $mission->id,
                'metadata' => json_encode(['personnel_ids' => $newPersonnelIds]),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);
        });

        foreach ($newPersonnelIds as $personnelId) {
            SendMissionAssignmentSms::dispatch($mission->id, $personnelId);
        }

        return back()->with('success', 'Personnel added to the mission. SMS notifications were attempted.');
    }

    public function resendAssignmentSms(
        Request $request,
        string $missionId,
        string $personnelId,
        SmsGatewayInterface $smsGateway,
    ): RedirectResponse {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot send mission notifications.');
        }

        $mission = Mission::where('barangay_id', $request->user()->barangay_id)
            ->with(['personnel.user'])
            ->findOrFail($missionId);
        $personnel = $mission->personnel->firstWhere('id', $personnelId);

        if (! $personnel) {
            abort(404);
        }

        if (! $personnel->sms_enabled) {
            return back()->with('error', 'SMS is disabled for this personnel account.');
        }

        if (! $personnel->user?->mobile) {
            return back()->with('error', 'This personnel account does not have a mobile number.');
        }

        $sent = (new SendMissionAssignmentSms($mission->id, $personnel->id))->handle($smsGateway);

        return $sent
            ? back()->with('success', 'IPROG accepted the SMS resend request.')
            : back()->with('error', 'SMS could not be sent. Check the application log for the provider response.');
    }

    public function verifyMission(Request $request, string $id): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $barangayId = $request->user()->barangay_id;

        DB::transaction(function () use ($id, $barangayId, $request) {
            $mission = Mission::where('barangay_id', $barangayId)
                ->with(['concern.duplicates', 'personnel.user', 'assignments', 'proof.media', 'checklistItems', 'resolutionPost'])
                ->lockForUpdate()
                ->findOrFail($id);
            $previousStatus = $mission->status->value ?? $mission->status;
            if ($mission->review_hold_at) {
                abort(409, 'Resolve the pending concern review before verifying this mission.');
            }
            if ($previousStatus !== 'completed' || ! $mission->proof()->exists()) {
                abort(422, 'Only completed missions with submitted proof can be verified.');
            }

            $mission->update([
                'status' => 'verified',
                'verified_at' => now(),
                'verified_by' => Auth::id(),
            ]);
            app(MissionLifecycleService::class)->recordStatusChange(
                $mission,
                $previousStatus,
                'verified',
                $request->user()->id,
                'Admin verified mission completion and proof.',
            );
            $confidentialMission = $mission->concern
                && ($mission->concern->visibility === 'private' || $mission->concern->isSensitiveConcern());
            foreach ($mission->personnel as $assignedPersonnel) {
                if (! $assignedPersonnel->user_id) {
                    continue;
                }

                Notification::create([
                    'user_id' => $assignedPersonnel->user_id,
                    'channel' => 'in_app',
                    'event_type' => 'mission_verified',
                    'title' => 'Mission completion verified',
                    'body' => $confidentialMission
                        ? 'An administrator verified a completed assignment.'
                        : MissionRef::label($mission->id).' was verified by an administrator.',
                    'payload' => ['mission_id' => $mission->id],
                    'is_read' => false,
                    'sent_at' => now(),
                ]);
            }
            $concern = Concern::where('id', $mission->concern_id)->with('duplicates')->first();

            if ($concern) {
                $previousConcernStatus = $concern->status->value ?? $concern->status;
                $concern->update(['status' => 'resolved']);
                if ($previousConcernStatus !== 'resolved') {
                    ConcernStatusUpdate::record(
                        $concern,
                        $previousConcernStatus,
                        'resolved',
                        $request->user()->id,
                        ConcernStatusUpdate::resolutionNote($concern),
                    );
                }

                if ($concern->visibility === 'public' && ! $concern->is_blotter_candidate && ! $concern->isVawcConcern() && $mission->proof) {
                    $existingPost = $mission->resolutionPost;
                    if (! $existingPost?->is_published) {
                        $existingPost ??= new MissionResolutionPost(['mission_id' => $mission->id]);
                        $existingPost->fill(app(MissionResolutionPostBuilder::class)->build($mission, $concern));
                        $existingPost->created_by = $request->user()->id;
                        $existingPost->save();
                    }
                }

                if ($concern->reporter_id) {
                    Notification::create([
                        'user_id' => $concern->reporter_id,
                        'barangay_id' => $barangayId,
                        'channel' => 'in_app',
                        'event_type' => 'concern_resolved',
                        'title' => 'Concern Resolved',
                        'body' => 'Your report has been fully verified and resolved. Thank you for keeping the community safe!',
                        'payload' => ['concern_id' => $concern->id],
                        'is_read' => false,
                    ]);
                }

                // Also notify all residents whose reports were merged into this primary concern
                foreach ($concern->duplicates as $duplicateConcern) {
                    $previousDuplicateStatus = $duplicateConcern->status->value ?? $duplicateConcern->status;
                    $duplicateConcern->update(['status' => 'resolved']);
                    if ($previousDuplicateStatus !== 'resolved') {
                        ConcernStatusUpdate::record(
                            $duplicateConcern,
                            $previousDuplicateStatus,
                            'resolved',
                            $request->user()->id,
                            ConcernStatusUpdate::resolutionNote($duplicateConcern),
                        );
                    }

                    if ($duplicateConcern->reporter_id) {
                        Notification::create([
                            'user_id' => $duplicateConcern->reporter_id,
                            'barangay_id' => $barangayId,
                            'channel' => 'in_app',
                            'event_type' => 'concern_resolved',
                            'title' => 'Concern Resolved',
                            'body' => 'The community issue you reported ("'.$duplicateConcern->title.'") has been officially resolved through field operation '.MissionRef::label($mission->id).'.',
                            'payload' => ['concern_id' => $duplicateConcern->id],
                            'is_read' => false,
                        ]);
                    }
                }
            }

            DB::table('audit_logs')->insert([
                'barangay_id' => $barangayId,
                'actor_id' => Auth::id(),
                'action' => 'VERIFY',
                'entity_type' => 'Mission',
                'entity_id' => $mission->id,
                'metadata' => json_encode(['details' => 'Verified mission completion and resolved associated concern along with merged duplicate reports']),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);
        });

        return back()->with('success', 'Mission verified and concern resolved.');
    }

    public function resolveConcernReviewRequest(Request $request, string $missionId, string $reviewRequestId): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot resolve concern reviews.');
        }

        $validated = $request->validate([
            'outcome' => ['required', 'in:resume,close_unverified,confirm_false_spam'],
            'decision_note' => ['required', 'string', 'min:10', 'max:1000', 'regex:/\S/'],
            'false_report_reason' => ['required_if:outcome,confirm_false_spam', 'nullable', 'in:repeated_spam,fabricated_incident,misleading_evidence,other'],
            'confirm_false_report' => ['required_if:outcome,confirm_false_spam', 'accepted_if:outcome,confirm_false_spam'],
        ]);
        $barangayId = $request->user()->barangay_id;

        $result = DB::transaction(function () use ($validated, $missionId, $reviewRequestId, $barangayId, $request) {
            $mission = Mission::query()
                ->where('barangay_id', $barangayId)
                ->lockForUpdate()
                ->findOrFail($missionId);
            $review = DB::table('concern_review_requests')
                ->where('mission_id', $mission->id)
                ->where('id', $reviewRequestId)
                ->lockForUpdate()
                ->first();

            if (! $review || $review->status !== 'pending') {
                return 'review_not_pending';
            }

            $concern = Concern::query()->whereKey($mission->concern_id)->lockForUpdate()->firstOrFail();
            $fromMissionStatus = $mission->status->value ?? $mission->status;
            $fromConcernStatus = $concern->status->value ?? $concern->status;
            $outcome = $validated['outcome'];
            $profile = $concern->reporter_id
                ? ResidentProfile::where('user_id', $concern->reporter_id)->first()
                : null;
            $reversedXp = 0;
            $penalizedXp = 0;

            if ($outcome === 'resume') {
                $reviewStatus = 'cleared';
                $mission->update(['review_hold_at' => null]);
                $statusNote = 'Administrator reviewed the concern and found insufficient evidence to classify it as false; mission resumed.';
            } else {
                $isFalseSpam = $outcome === 'confirm_false_spam';
                $reviewStatus = $isFalseSpam ? 'confirmed_false_spam' : 'closed_unverified';
                $mission->update([
                    'status' => 'cancelled',
                    'review_hold_at' => null,
                    'closed_summary' => $validated['decision_note'],
                ]);
                app(MissionLifecycleService::class)->recordStatusChange(
                    $mission,
                    $fromMissionStatus,
                    'cancelled',
                    $request->user()->id,
                    $validated['decision_note'],
                );

                $nextConcernStatus = $isFalseSpam ? 'spam' : 'closed';
                $concern->update([
                    'status' => $nextConcernStatus,
                    'closed_summary' => $validated['decision_note'],
                    'staff_reviewed_by' => $request->user()->id,
                    'staff_reviewed_at' => now(),
                ]);
                DB::table('concern_status_history')->insert([
                    'concern_id' => $concern->id,
                    'from_status' => $fromConcernStatus,
                    'to_status' => $nextConcernStatus,
                    'actor_id' => $request->user()->id,
                    'note' => $isFalseSpam
                        ? 'Post-assignment false/spam classification ('.$validated['false_report_reason'].'): '.$validated['decision_note']
                        : 'Closed as unverified with no false-report finding: '.$validated['decision_note'],
                    'created_at' => now(),
                ]);
                ConcernStatusUpdate::record(
                    $concern,
                    $fromConcernStatus,
                    $nextConcernStatus,
                    $request->user()->id,
                    $validated['decision_note'],
                );

                if ($isFalseSpam) {
                    if ($profile) {
                        $reversedXp = $profile->reverseValidReportAwardForConcern($concern->id, $barangayId);
                        $penalizedXp = $profile->penalize('report_false_spam', 5, 'concern', $concern->id, $barangayId);
                    }

                    app(ResidentReportWarningService::class)->notifyConfirmedFalseSpam(
                        $concern,
                        $concern->currentAiAnalysis,
                        $reversedXp,
                        $penalizedXp,
                        $validated['decision_note'],
                    );
                } elseif ($concern->reporter_id) {
                    Notification::create([
                        'user_id' => $concern->reporter_id,
                        'channel' => 'in_app',
                        'event_type' => 'concern_closed_unverified',
                        'title' => 'Concern Closed After Review',
                        'body' => 'Personnel could not verify the concern. The report was closed without a finding that you intentionally submitted false information and without a Civic XP deduction.',
                        'payload' => ['concern_id' => $concern->id],
                        'is_read' => false,
                        'sent_at' => now(),
                    ]);
                }
            }

            DB::table('concern_review_requests')
                ->where('id', $review->id)
                ->update([
                    'status' => $reviewStatus,
                    'reviewed_by' => $request->user()->id,
                    'decision_note' => $validated['decision_note'],
                    'updated_at' => now(),
                ]);
            $reviewDecision = match ($reviewStatus) {
                'cleared' => 'resumed',
                'closed_unverified' => 'closed as unverified',
                default => 'confirmed as false or spam',
            };
            Notification::create([
                'user_id' => $review->reported_by,
                'channel' => 'in_app',
                'event_type' => 'concern_review_decision',
                'title' => 'Concern review completed',
                'body' => 'An administrator '.$reviewDecision.' the concern review request. Note: '.$validated['decision_note'],
                'payload' => ['mission_id' => $mission->id, 'concern_id' => $concern->id],
                'is_read' => false,
                'sent_at' => now(),
            ]);
            if ($outcome !== 'resume') {
                $mission->loadMissing('personnel');
                foreach ($mission->personnel as $assignedPersonnel) {
                    if (! $assignedPersonnel->user_id || $assignedPersonnel->user_id === $review->reported_by) {
                        continue;
                    }

                    Notification::create([
                        'user_id' => $assignedPersonnel->user_id,
                        'channel' => 'in_app',
                        'event_type' => 'mission_cancelled',
                        'title' => 'Mission cancelled after review',
                        'body' => 'An administrator cancelled this mission after reviewing a concern. Open your mission list for details.',
                        'payload' => ['mission_id' => $mission->id],
                        'is_read' => false,
                        'sent_at' => now(),
                    ]);
                }
            }
            DB::table('audit_logs')->insert([
                'barangay_id' => $barangayId,
                'actor_id' => $request->user()->id,
                'action' => match ($outcome) {
                    'resume' => 'CLEAR_CONCERN_REVIEW',
                    'close_unverified' => 'CLOSE_UNVERIFIED_CONCERN',
                    default => 'CONFIRM_POST_ASSIGNMENT_FALSE_SPAM',
                },
                'entity_type' => 'Concern',
                'entity_id' => $concern->id,
                'metadata' => json_encode([
                    'review_request_id' => $review->id,
                    'kind' => $review->kind,
                    'false_report_reason' => $validated['false_report_reason'] ?? null,
                    'decision_note' => $validated['decision_note'],
                    'valid_report_xp_reversed' => $reversedXp,
                    'false_spam_xp_deducted' => $penalizedXp,
                ]),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);

            return $reviewStatus;
        });

        if ($result === 'review_not_pending') {
            return back()->with('error', 'This review request is no longer pending.');
        }

        return back()->with('success', match ($result) {
            'cleared' => 'Review cleared. The mission has resumed without an XP penalty.',
            'closed_unverified' => 'Concern closed as unverified. No false-report finding or XP deduction was recorded.',
            default => 'False/spam finding recorded, mission cancelled, and resident Civic XP ledger updated.',
        });
    }

    public function publishResolutionPost(Request $request, string $id): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot publish community updates.');
        }

        $mission = Mission::where('barangay_id', $request->user()->barangay_id)
            ->with(['concern', 'proof.media', 'resolutionPost'])
            ->findOrFail($id);

        if (
            ($mission->status->value ?? $mission->status) !== 'verified'
            || $mission->concern?->visibility !== 'public'
            || $mission->concern?->is_blotter_candidate
            || $mission->concern?->isVawcConcern()
        ) {
            return back()->withErrors(['resolution_post' => 'Only verified missions for public reports can be posted to the community feed.']);
        }

        $post = $mission->resolutionPost;
        if (! $post || $post->is_published) {
            return back()->with('error', 'This mission has no unpublished community update.');
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'min:20', 'max:5000'],
            'media_ids' => ['required', 'array', 'min:1', 'max:5'],
            'media_ids.*' => ['required', 'uuid', 'exists:mission_proof_media,id'],
        ]);

        $selectedMediaIds = $mission->proof->media()
            ->whereIn('id', $validated['media_ids'])
            ->pluck('id')
            ->all();

        if (count($selectedMediaIds) !== count(array_unique($validated['media_ids']))) {
            return back()->withErrors(['media_ids' => 'Choose only photos submitted as proof for this mission.']);
        }

        DB::transaction(function () use ($post, $mission, $validated, $selectedMediaIds, $request) {
            $post->update([
                'title' => $validated['title'],
                'body' => $validated['body'],
                'media_ids' => $selectedMediaIds,
                'is_published' => true,
                'published_at' => now(),
                'created_by' => $request->user()->id,
            ]);

            DB::table('audit_logs')->insert([
                'barangay_id' => $mission->barangay_id,
                'actor_id' => $request->user()->id,
                'action' => 'PUBLISH_MISSION_RESOLUTION',
                'entity_type' => 'MissionResolutionPost',
                'entity_id' => $post->id,
                'metadata' => json_encode(['mission_id' => $mission->id, 'title' => $validated['title']]),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);
        });

        return back()->with('success', 'Verified resolution published to the public community feed.');
    }
}
