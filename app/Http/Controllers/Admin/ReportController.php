<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ConcernCategoryCode;
use App\Enums\PersonnelShift;
use App\Http\Controllers\Controller;
use App\Jobs\SendMissionAssignmentSms;
use App\Models\BarangaySetting;
use App\Models\Concern;
use App\Models\ConcernDuplicateLink;
use App\Models\ConcernWithdrawalRequest;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\Personnel;
use App\Models\ResidentProfile;
use App\Services\AuditLogger;
use App\Services\Concerns\ConcernClassification;
use App\Services\Concerns\ConcernReanalysisService;
use App\Services\Concerns\ConcernResolutionDeadline;
use App\Services\Missions\MissionDepartmentAssignment;
use App\Services\Missions\MissionLifecycleService;
use App\Services\PersonnelRosterService;
use App\Services\ResidentReportWarningService;
use App\Support\ConcernStatusUpdate;
use App\Support\MapHelpers;
use App\Support\SensitiveMediaUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ReportController extends Controller
{
    private const MERGE_MASTER_STATUSES = ['submitted', 'ai_processed', 'active', 'under_review'];
    private const FALSE_REPORT_PENALTY_XP = 5;

    private function abortIfArchived(Concern $concern): void
    {
        abort_if($concern->archived_at !== null, 409, 'Archived reports are read-only.');
    }

    private function validateTransition(string $current, string $next): bool
    {
        $map = [
            'submitted' => ['under_review', 'rejected', 'spam'],
            'ai_processed' => ['under_review', 'rejected', 'spam', 'active', 'resolved'],
            'under_review' => ['active', 'in_progress', 'rejected', 'resolved', 'closed'],
            'in_progress' => ['resolved'],
            'active' => ['resolved', 'closed'],
            'resolved' => ['closed'],
            'rejected' => [],
        ];

        return isset($map[$current]) && in_array($next, $map[$current]);
    }

    private function calculateCategoryXp(Concern $concern, string $barangayId): int
    {
        $concern->loadMissing('category');
        $categoryName = $concern->category ? $concern->category->name : 'Unknown';

        $pointsMap = [
            'Public Safety & Order' => 5,
            'Infrastructure & Utilities' => 4,
            'Sanitation & Environment' => 3,
            'Katarungang Pambarangay' => 2,
        ];

        if (array_key_exists($categoryName, $pointsMap)) {
            return $pointsMap[$categoryName];
        }

        $settings = BarangaySetting::find($barangayId);

        return min(5, max(1, (int) ($settings?->civic_xp_per_valid_report ?? 3)));
    }

    private function notifyReporter(Concern $concern, string $eventType, string $title, string $body, array $payload = []): void
    {
        if (! $concern->reporter_id) {
            return;
        }

        Notification::create([
            'user_id' => $concern->reporter_id,
            'barangay_id' => $concern->barangay_id,
            'channel' => 'in_app',
            'event_type' => $eventType,
            'title' => $title,
            'body' => $body,
            'payload' => $payload ?: ['concern_id' => $concern->id],
            'is_read' => false,
        ]);
    }

    public function index(Request $request): Response
    {
        $barangayId = $request->user()->barangay_id;
        $archivedView = $request->boolean('archived');
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'filter' => ['nullable', 'string', 'max:30'],
            'sort' => ['nullable', 'in:priority,community'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
        $search = trim((string) ($validated['search'] ?? ''));
        $filter = $validated['filter'] ?? 'all';
        $sort = $validated['sort'] ?? 'priority';
        $perPage = (int) ($validated['per_page'] ?? 25);
        $concerns = Concern::where('barangay_id', $barangayId)
            ->when(
                $archivedView,
                fn ($query) => $query->whereNotNull('archived_at'),
                fn ($query) => $query->whereNull('archived_at'),
            )
            ->with([
                'media',
                'category',
                'currentAiAnalysis.suggestedCategory',
                'currentAiAnalysis.duplicateCandidate',
                'votes',
                'duplicates.reporter',
                'duplicateOf',
                'primaryDuplicateLinks',
                'mission',
            ])
            ->withCount([
                'clarifications',
                'clarifications as pending_clarifications_count' => fn ($query) => $query->whereNull('answered_at'),
            ])
            ->withExists([
                'withdrawalRequests as has_pending_withdrawal_request' => fn ($query) => $query->where('status', 'pending'),
            ])
            ->withCount([
                'votes as upvotes_count' => fn ($query) => $query->where('vote', 1),
            ]);

        if ($search !== '') {
            $concerns->where(function ($query) use ($search) {
                $query->where('title', 'like', "%{$search}%")
                    ->orWhere('address_text', 'like', "%{$search}%")
                    ->orWhere('id', 'like', "%{$search}%");
            });
        }

        if ($filter === 'rejected') {
            $concerns->whereIn('status', ['rejected', 'spam']);
        } elseif ($filter === 'under_review') {
            $concerns->where('status', 'under_review');
        } elseif ($filter === 'active') {
            $concerns->where('status', 'active');
        } elseif ($filter === 'ai_pending') {
            $concerns->whereIn('status', ['submitted']);
        } elseif ($filter === 'ai_processed') {
            $concerns->where('status', 'ai_processed');
        } elseif ($filter === 'analysis_missing') {
            $concerns->where('status', 'ai_processed')->whereDoesntHave('currentAiAnalysis');
        } elseif ($filter === 'candidates') {
            $concerns->whereHas('currentAiAnalysis', fn ($q) => $q->whereNotNull('duplicate_candidate_id'));
        } elseif ($filter === 'merged') {
            $concerns->whereNotNull('duplicate_of_id');
        } elseif ($filter === 'withdrawal_requests') {
            $concerns->whereHas('withdrawalRequests', fn ($q) => $q->where('status', 'pending'));
        }

        [$priorityOrderSql, $priorityOrderBindings] = $this->priorityOrderExpression();
        if ($sort === 'community') {
            $concerns->orderByDesc('upvotes_count');
        }
        $concernPage = $concerns
            ->orderByRaw($priorityOrderSql, $priorityOrderBindings)
            ->orderByDesc('created_at')
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();
        $concerns = $concernPage->getCollection();

        $rankOffset = ($concernPage->currentPage() - 1) * $concernPage->perPage();
        $reports = $concerns->values()->map(function ($c, $index) use ($rankOffset) {
            $status = $c->status->value ?? $c->status;
            $priority = $this->priorityFor($c);
            $hasAiAnalysis = $c->currentAiAnalysis !== null;

            $mergedDuplicatesCount = $c->duplicates->count();
            $isDuplicate = ! empty($c->duplicate_of_id);
            $hasDuplicateCandidate = ! empty($c->currentAiAnalysis?->duplicate_candidate_id);

            return [
                'rank' => $rankOffset + $index + 1,
                'id' => substr($c->id, 0, 8),
                'concern_id' => $c->id,
                'incident_type' => $c->title,
                'type_icon' => MapHelpers::typeIconFromText($c->title, $c->description),
                'location' => $c->locationLabel(),
                'ai_category' => $hasAiAnalysis
                    ? ($c->category?->name ?? $c->currentAiAnalysis?->suggestedCategory?->name ?? 'Uncategorized')
                    : 'Awaiting AI assessment',
                'ai_severity' => $hasAiAnalysis && $c->severity !== null ? MapHelpers::scoreFromSeverity($c->severity) : null,
                'severity' => $hasAiAnalysis ? $c->severity : null,
                'priority' => MapHelpers::priorityFromSeverity($c->severity),
                'priority_score' => $priority['score'],
                'priority_reason' => $priority['reason'],
                'upvotes_count' => $c->votes->where('vote', 1)->count(),
                'visibility' => $c->visibility,
                'category_realignment_reason' => $c->category_realignment_reason,
                'routed_department' => $c->suggestedPersonnelDepartment(),
                'scope_status' => $c->scope_status,
                'images' => $c->media->sortBy('sort_order')->map(fn ($m) => app(SensitiveMediaUrl::class)->forConcern($c, $m))->values()->all(),
                'intake_channel' => $c->intake_channel,
                'status' => $status,
                'queue_status' => match ($status) {
                    'submitted' => 'ai_pending',
                    'ai_processed' => $hasAiAnalysis ? 'ai_processed' : 'analysis_missing',
                    'under_review' => $hasAiAnalysis ? 'under_review' : 'ai_pending',
                    'rejected', 'spam' => 'rejected',
                    default => 'active',
                },
                'is_duplicate' => $isDuplicate,
                'is_merged_master' => $mergedDuplicatesCount > 0,
                'merged_duplicates_count' => $mergedDuplicatesCount,
                'duplicate_of_id' => $c->duplicate_of_id,
                'duplicate_of_title' => $c->duplicateOf?->title,
                'has_duplicate_candidate' => $hasDuplicateCandidate,
                'duplicate_candidate_id' => $c->currentAiAnalysis?->duplicate_candidate_id,
                'duplicate_candidate_title' => $c->currentAiAnalysis?->duplicateCandidate?->title,
                'duplicate_similarity' => $c->currentAiAnalysis?->duplicate_similarity,
                'submitted_at' => $c->created_at?->format('M d, g:i A') ?? 'Just now',
                'report_quality' => $c->isAwaitingStaffDecision() ? $c->currentAiAnalysis?->reportQuality() : null,
                'clarification_status' => ! $c->isAwaitingStaffDecision() ? null : ($c->pending_clarifications_count > 0
                    ? 'awaiting_reply' : ($c->clarifications_count > 0 ? 'answered' : null)),
                'archived_at' => $c->archived_at?->format('M d, Y g:i A'),
                'has_pending_withdrawal_request' => (bool) $c->has_pending_withdrawal_request,
                'mission_status' => $c->mission?->status?->value ?? $c->mission?->status,
            ];
        })->values();

        $countBase = Concern::query()
            ->where('barangay_id', $barangayId)
            ->when(
                $archivedView,
                fn ($query) => $query->whereNotNull('archived_at'),
                fn ($query) => $query->whereNull('archived_at'),
            );
        if ($search !== '') {
            $countBase->where(function ($query) use ($search) {
                $query->where('title', 'like', "%{$search}%")
                    ->orWhere('address_text', 'like', "%{$search}%")
                    ->orWhere('id', 'like', "%{$search}%");
            });
        }
        $countForStatus = function (array $statuses) use ($countBase) {
            return (clone $countBase)->whereIn('status', $statuses)->count();
        };

        return Inertia::render('Admin/Reports/Index', [
            'reports' => $reports,
            'archived_view' => $archivedView,
            'counts' => [
                'all' => (clone $countBase)->count(),
                'ai_pending' => $countForStatus(['submitted']),
                'ai_processed' => $countForStatus(['ai_processed']),
                'analysis_missing' => (clone $countBase)->where('status', 'ai_processed')->whereDoesntHave('currentAiAnalysis')->count(),
                'under_review' => $countForStatus(['under_review']),
                'active' => $countForStatus(['active']),
                'rejected' => $countForStatus(['rejected', 'spam']),
                'duplicates' => (clone $countBase)->where(fn ($q) => $q->whereNotNull('duplicate_of_id')->orWhereHas('duplicates'))->count(),
                'candidates' => (clone $countBase)->whereHas('currentAiAnalysis', fn ($q) => $q->whereNotNull('duplicate_candidate_id'))->count(),
                'merged' => (clone $countBase)->whereNotNull('duplicate_of_id')->count(),
                'withdrawal_requests' => (clone $countBase)->whereHas('withdrawalRequests', fn ($q) => $q->where('status', 'pending'))->count(),
            ],
            'pagination' => [
                'current_page' => $concernPage->currentPage(),
                'last_page' => max(1, $concernPage->lastPage()),
                'per_page' => $concernPage->perPage(),
                'total' => $concernPage->total(),
            ],
            'filters' => ['search' => $search, 'filter' => $filter, 'sort' => $sort, 'per_page' => $perPage],
        ]);
    }

    /**
     * Keep SQL pagination ordered by the same severity, safety-keyword, and wait-time score shown to staff.
     *
     * @return array{string, array<int, string>}
     */
    private function priorityOrderExpression(): array
    {
        $safetyTerms = ['fire', 'flood', 'live wire', 'electrical', 'collapse', 'injury', 'danger', 'gas leak', 'outbreak'];
        $safetyParts = array_fill(0, count($safetyTerms), "(CASE WHEN (LOWER(COALESCE(title, '')) LIKE ? OR LOWER(COALESCE(description, '')) LIKE ?) THEN 25 ELSE 0 END)");
        $safetyBindings = [];
        foreach ($safetyTerms as $term) {
            $safetyBindings[] = '%'.$term.'%';
            $safetyBindings[] = '%'.$term.'%';
        }

        $now = now()->format('Y-m-d H:i:s.u');
        $driver = DB::getDriverName();
        if ($driver === 'mysql') {
            $ageScoreSql = "CASE WHEN created_at IS NULL OR created_at > ? THEN 0 WHEN created_at <= DATE_SUB(?, INTERVAL 24 HOUR) THEN 48 ELSE TIMESTAMPDIFF(MICROSECOND, created_at, ?) / 1800000000 END";
        } elseif ($driver === 'sqlite') {
            $ageScoreSql = "CASE WHEN created_at IS NULL OR julianday(created_at) > julianday(?) THEN 0 WHEN julianday(created_at) <= julianday(?) - 1 THEN 48 ELSE (julianday(?) - julianday(created_at)) * 48 END";
        } else {
            $ageScoreSql = "CASE WHEN created_at IS NULL OR created_at > ?::timestamp THEN 0 WHEN created_at <= (?::timestamp - INTERVAL '24 hours') THEN 48 ELSE EXTRACT(EPOCH FROM (?::timestamp - created_at)) / 1800.0 END";
        }

        $bindings = [...$safetyBindings, $now, $now, $now];
        $severityScoreSql = "CASE severity WHEN 'critical' THEN 400 WHEN 'high' THEN 300 WHEN 'medium' THEN 200 WHEN 'low' THEN 100 ELSE 150 END";
        $scoreSql = "({$severityScoreSql} + ".implode(' + ', $safetyParts)." + {$ageScoreSql}) DESC";

        return [$scoreSql, $bindings];
    }

    private function priorityFor(Concern $concern): array
    {
        $severityScore = match ($concern->severity) {
            'critical' => 400,
            'high' => 300,
            'medium' => 200,
            'low' => 100,
            default => 150,
        };
        $text = strtolower($concern->title.' '.$concern->description);
        $safetyTerms = ['fire', 'flood', 'live wire', 'electrical', 'collapse', 'injury', 'danger', 'gas leak', 'outbreak'];
        $safetyMatches = collect($safetyTerms)->filter(fn ($term) => str_contains($text, $term))->count();

        $ageHours = $concern->created_at ? max(0, $concern->created_at->diffInHours(now())) : 0;
        $ageScore = min(48, $ageHours * 2);
        $score = $severityScore + ($safetyMatches * 25) + $ageScore;

        $reason = $concern->severity
            ? ucfirst($concern->severity).' AI severity'
            : 'Awaiting AI severity';
        if ($safetyMatches > 0) {
            $reason .= ' + safety keywords';
        }
        if ($ageScore > 0) {
            $reason .= ' + waiting time';
        }

        return ['score' => $score, 'reason' => $reason];
    }

    public function show(Request $request, string $id): Response
    {
        $barangayId = $request->user()->barangay_id;
        $record = Concern::where('barangay_id', $barangayId)
            ->with([
                'media',
                'currentAiAnalysis.duplicateCandidate.reporter',
                'mission.personnel.user',
                'reporter',
                'intakeLogger',
                'clarifications',
                'duplicateOf.reporter',
                'duplicates.reporter',
                'duplicates.media',
                'primaryDuplicateLinks.linkedConcern.reporter',
            ])
            ->findOrFail($id);
        $falseSpamAppeal = DB::table('resident_report_appeals')
            ->where('concern_id', $record->id)
            ->first();

        $currentStatus = $record->status->value ?? $record->status;
        if ($record->archived_at === null && ($currentStatus === 'submitted' || ($currentStatus === 'ai_processed' && $record->currentAiAnalysis !== null))) {
            $record->update([
                'status' => 'under_review',
                'staff_reviewed_by' => Auth::id(),
                'staff_reviewed_at' => now(),
            ]);

            DB::table('audit_logs')->insert([
                'barangay_id' => $barangayId,
                'actor_id' => Auth::id(),
                'action' => 'REVIEW',
                'entity_type' => 'Concern',
                'entity_id' => $id,
                'metadata' => json_encode(['details' => 'Moved report to under_review upon admin inspection']),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);
        }

        $locationData = DB::selectOne('SELECT ST_Y(location) as lat, ST_X(location) as lng FROM concerns WHERE id = ?', [$record->id]);
        $coordinates = MapHelpers::normalizeLatLng($locationData?->lat, $locationData?->lng);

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
                $fullName = trim(($personnel->user?->first_name ?? '').' '.($personnel->user?->last_name ?? ''));
                $role = $personnel->role;
                $roleName = is_string($role) ? ucfirst(str_replace('_', ' ', $role)) : (empty($role) ? 'General' : (string) $role);

                return [
                    'id' => $personnel->id,
                    'name' => $fullName ?: 'Unnamed Personnel',
                    'role' => $roleName,
                    'role_value' => $personnel->role,
                    'department' => $personnel->department,
                    'department_label' => $personnel->department,
                    'shift_label' => $personnel->hasShiftSchedule()
                        ? PersonnelShift::tryFrom($schedule?->shift_code ?? '')?->hours()
                        : null,
                ];
            });

        $existingMission = $record->mission;
        $assignedPersonnelIds = $existingMission?->personnel?->pluck('id')->values()->toArray() ?? [];
        $assignedPersonnel = $existingMission?->personnel?->map(function ($personnel) {
            $role = $personnel->role;

            return [
                'id' => $personnel->id,
                'name' => trim(($personnel->user?->first_name ?? '').' '.($personnel->user?->last_name ?? '')),
                'role' => is_string($role) ? ucfirst(str_replace('_', ' ', $role)) : (empty($role) ? 'General' : (string) $role),
            ];
        })->values()->toArray() ?? [];

        $masterCandidates = Concern::where('barangay_id', $barangayId)
            ->whereNull('archived_at')
            ->where('id', '!=', $id)
            ->whereNull('duplicate_of_id')
            ->whereIn('status', self::MERGE_MASTER_STATUSES)
            ->select('id', 'title', 'created_at', 'address_text')
            ->get()
            ->map(fn ($c) => [
                'id' => $c->id,
                'label' => $c->title.' ('.$c->locationLabel().' - '.$c->created_at->format('M d').')',
            ]);

        $record->refresh();
        $aiAnalysis = $record->currentAiAnalysis()
            ->with(['duplicateCandidate.reporter', 'suggestedSubcategory'])
            ->first();
        $record->setRelation('currentAiAnalysis', $aiAnalysis);
        $duplicateCandidate = $aiAnalysis?->duplicateCandidate;
        $duplicateReporterCount = $duplicateCandidate
            ? DB::table('concerns')
                ->leftJoin('concern_ai_analysis', function ($join) {
                    $join->on('concern_ai_analysis.concern_id', '=', 'concerns.id')
                        ->where('concern_ai_analysis.is_current', true);
                })
                ->where(function ($query) use ($duplicateCandidate) {
                    $query->where('concerns.id', $duplicateCandidate->id)
                        ->orWhere('concern_ai_analysis.duplicate_candidate_id', $duplicateCandidate->id)
                        ->orWhere('concerns.duplicate_of_id', $duplicateCandidate->id);
                })
                ->where('concerns.visibility', 'public')
                ->whereNull('concerns.archived_at')
                ->whereIn('concerns.status', ['ai_processed', 'under_review', 'active', 'resolved'])
                ->distinct()
                ->count('concerns.reporter_id')
            : null;

        $mergedDuplicates = $record->duplicates->map(function ($dup) {
            return [
                'id' => $dup->id,
                'title' => $dup->title,
                'description' => $dup->description,
                'reporter_name' => trim(($dup->reporter?->first_name ?? '').' '.($dup->reporter?->last_name ?? '')),
                'reporter_mobile' => $dup->reporter?->mobile,
                'status' => $dup->status->value ?? $dup->status,
                'submitted_at' => $dup->created_at->format('M d, Y g:i A'),
                'images' => $dup->media->map(fn ($m) => app(SensitiveMediaUrl::class)->forConcern($dup, $m))->values()->toArray(),
            ];
        });

        $reportQuality = $aiAnalysis?->reportQuality();
        $recommendedAction = null;
        $actionReason = null;

        // Clarification is supplementary: unanswered requests and optional reanalysis
        // must not replace the assessment or prevent staff from processing the report.
        if ($aiAnalysis !== null) {
            $recommendedAction = 'escalate';
            $actionReason = 'The available report supports standard triage and deployment, subject to staff approval.';

            if ($reportQuality === 'possible_spam') {
                $recommendedAction = 'spam';
                $actionReason = 'The report was flagged as possible spam. Review the evidence and confirm a false/spam finding only if intentional deception is supported.';
            } elseif ($record->scope_status !== 'in_scope') {
                $recommendedAction = 'review';
                $actionReason = 'The AI flagged the report scope for staff review. Confirm the concern is non-emergency before considering a routine mission.';
            } elseif ($aiAnalysis->duplicate_candidate_id) {
                $recommendedAction = 'merge';
                $actionReason = 'A possible duplicate was found nearby. Compare the reports before confirming a merge.';
            } elseif ($reportQuality === 'needs_clarification') {
                $recommendedAction = 'review';
                $actionReason = 'Severity has been assessed using the available information. Staff can decide now; requesting more details is optional.';
            }
        }

        $deadlinePolicy = app(ConcernResolutionDeadline::class);
        $maxDueDate = $deadlinePolicy->deadlineFor($record)->toDateString();
        $suggestedDueDate = $record->mission?->due_date?->toDateString();
        if (! $suggestedDueDate || $suggestedDueDate > $maxDueDate) {
            $suggestedDueDate = $maxDueDate;
        }

        // Use the string department safely (No ->value calls)
        $missionDepartment = $existingMission?->department ?? $record->suggestedPersonnelDepartment();
        $isVawcConcern = $record->isVawcConcern();
        $withdrawalRequest = $record->withdrawalRequests()->first();
        $terminalConcernStatuses = ['resolved', 'rejected', 'spam', 'closed'];
        $missionStatus = $existingMission?->status?->value ?? $existingMission?->status;
        $canArchive = $record->archived_at === null
            && in_array($currentStatus, $terminalConcernStatuses, true)
            && (! $existingMission || in_array($missionStatus, ['verified', 'cancelled'], true));

        $suggestedPersonnelIds = $existingMission
            ? $assignedPersonnelIds
            : ($aiAnalysis?->suggested_personnel_ids ?? []);

        $suggestedPersonnelIds = $personnelList
            ->whereIn('id', $suggestedPersonnelIds)
            ->filter(fn ($person) => $person['department'] === $missionDepartment
                && (! $isVawcConcern || in_array($person['role_value'], ['vaw_desk', 'lupon', 'Lupon', 'VAW Desk', 'VAW Desk · Confidential cases'])))
            ->pluck('id')
            ->values()
            ->all();

        $rawAiOutput = is_array($aiAnalysis?->raw_model_output) ? $aiAnalysis->raw_model_output : [];
        $reanalysis = app(ConcernReanalysisService::class)->availability($record);
        $imageAssessments = is_array($rawAiOutput['image_assessments'] ?? null)
            ? $rawAiOutput['image_assessments']
            : [];
        $imagesAnalyzedCount = max(0, (int) ($rawAiOutput['images_analyzed_count'] ?? 0));
        $imagesAnalyzedNumbers = is_array($rawAiOutput['images_analyzed_numbers'] ?? null)
            ? array_values(array_unique(array_map('intval', $rawAiOutput['images_analyzed_numbers'])))
            : ($imagesAnalyzedCount > 0 ? range(1, $imagesAnalyzedCount) : []);
        $assessedImageNumbers = collect($imageAssessments)
            ->pluck('image_number')
            ->map(fn ($number) => (int) $number)
            ->all();
        $imageReviewNeeded = $record->media->isNotEmpty() && (
            count($imagesAnalyzedNumbers) < $record->media->count()
            || collect($imagesAnalyzedNumbers)->contains(fn ($number) => ! in_array($number, $assessedImageNumbers, true))
            || collect($imageAssessments)->contains(fn ($assessment) => ($assessment['relevance'] ?? null) !== 'relevant')
        );

        return Inertia::render('Admin/Reports/Show', [
            'report' => [
                'id' => $record->id,
                'archived_at' => $record->archived_at?->format('M d, Y g:i A'),
                'archive_reason' => $record->archive_reason,
                'can_archive' => $canArchive && $request->user()->canModifySystem(),
                'withdrawal_request' => $withdrawalRequest ? [
                    'id' => $withdrawalRequest->id,
                    'status' => $withdrawalRequest->status,
                    'reason' => $withdrawalRequest->reason,
                    'decision_note' => $withdrawalRequest->decision_note,
                ] : null,
                'title' => $record->title,
                'category_realignment_reason' => $record->category_realignment_reason,
                'scope_status' => $record->scope_status,
                'scope_reason' => $record->scope_reason,
                'routed_roles' => $record->categoryDefinition()?->roles() ?? [],
                'routed_department' => $record->suggestedPersonnelDepartment(),
                'description' => $record->description,
                'intake' => $record->intake_channel && $record->intake_channel !== 'resident_portal' ? [
                    'channel' => $record->intake_channel,
                    'caller_name' => $record->intake_reporter_name,
                    'caller_phone' => $record->intake_reporter_phone,
                    'caller_address' => $record->intake_reporter_address,
                    'incident_occurred_at' => $record->incident_occurred_at?->format('M d, Y g:i A'),
                    'logged_by' => trim(($record->intakeLogger?->first_name ?? '').' '.($record->intakeLogger?->last_name ?? '')),
                ] : null,
                'status' => $record->status->value ?? $record->status,
                'ai_analysis_pending' => $aiAnalysis === null && in_array($currentStatus, ['submitted', 'under_review'], true),
                'ai_analysis_missing' => $aiAnalysis === null && $currentStatus === 'ai_processed',
                'location_label' => $record->locationLabel(),
                'severity' => $aiAnalysis !== null ? $record->severity : null,
                'deadline_days' => $deadlinePolicy->workingDaysFor($record),
                'max_due_date' => $maxDueDate,
                'due_date' => $suggestedDueDate,
                'department' => $missionDepartment,
                'is_vawc' => $isVawcConcern,
                'can_confirm_verdict' => $request->user()->canModifySystem() && $record->archived_at === null,
                'can_review_withdrawal' => $request->user()->canModifySystem(),
                'lat' => $coordinates['lat'],
                'lng' => $coordinates['lng'],
                'images' => $record->media->sortBy('sort_order')->map(fn ($m) => app(SensitiveMediaUrl::class)->forConcern($record, $m))->values()->toArray(),
                'prescriptive_steps' => $aiAnalysis?->prescriptive_steps ?? [],
                'triage_explanation' => $aiAnalysis?->triageExplanation($record),
                'assigned_personnel_ids' => $suggestedPersonnelIds,
                'image_assessments' => $imageAssessments,
                'images_analyzed_count' => $imagesAnalyzedCount,
                'images_analyzed_numbers' => $imagesAnalyzedNumbers,
                'image_review_needed' => $imageReviewNeeded,
                'report_quality' => $reportQuality,
                'missing_details' => $rawAiOutput['missing_details'] ?? [],
                'follow_up_questions' => $rawAiOutput['follow_up_questions'] ?? [],
                'clarifications' => $record->clarifications->map->toThreadEntry()->values(),
                'can_request_clarification' => $request->user()->canModifySystem() && $record->archived_at === null && $record->canRequestClarification(),
                'clarification_replies_open' => $record->archived_at === null && $record->isAwaitingStaffDecision(),
                'can_reanalyse' => $request->user()->canModifySystem() && $record->archived_at === null && $reanalysis['can_reanalyse'],
                'reanalysis_status' => $reanalysis['status'],
                'reanalysis_error' => $reanalysis['error'],
                'false_spam_appeal' => $falseSpamAppeal ? [
                    'id' => $falseSpamAppeal->id,
                    'status' => $falseSpamAppeal->status,
                    'reason' => $falseSpamAppeal->reason,
                    'submitted_at' => $falseSpamAppeal->submitted_at,
                    'resolution_note' => $falseSpamAppeal->resolution_note,
                ] : null,
                'mission' => $existingMission ? [
                    'id' => $existingMission->id,
                    'status' => $existingMission->status->value ?? $existingMission->status,
                    'due_date' => $existingMission->due_date?->format('M d, Y'),
                ] : null,
                'assigned_personnel' => $assignedPersonnel,
                'ai_recommended_action' => $recommendedAction,
                'ai_action_reason' => $actionReason,
                'ai_duplicate_id' => $aiAnalysis?->duplicate_candidate_id,
                'ai_duplicate_title' => $duplicateCandidate?->title,
                'ai_duplicate_description' => $duplicateCandidate?->description,
                'ai_duplicate_reporter' => trim(($duplicateCandidate?->reporter?->first_name ?? '').' '.($duplicateCandidate?->reporter?->last_name ?? '')),
                'ai_duplicate_similarity' => $aiAnalysis?->duplicate_similarity,
                'ai_duplicate_context' => $rawAiOutput['duplicate_context'] ?? null,
                'ai_duplicate_reporter_count' => $duplicateReporterCount,
                'ai_dismissal_reason' => $aiAnalysis?->dismissal_reason ?? 'Flagged as spam, test input, or non-actionable gibberish.',
                'duplicate_of_id' => $record->duplicate_of_id,
                'duplicate_of_title' => $record->duplicateOf?->title,
                'duplicate_of_reporter' => trim(($record->duplicateOf?->reporter?->first_name ?? '').' '.($record->duplicateOf?->reporter?->last_name ?? '')),
                'merged_duplicates' => $mergedDuplicates,
            ],
            'personnel' => $personnelList,
            'masterCandidates' => $masterCandidates,
        ]);
    }

    public function archive(Request $request, Concern $concern): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot archive reports.');
        }

        $validated = $request->validate([
            'archive_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $result = DB::transaction(function () use ($request, $concern, $validated) {
            $lockedConcern = Concern::query()
                ->where('barangay_id', $request->user()->barangay_id)
                ->whereKey($concern->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedConcern->archived_at !== null) {
                return 'already_archived';
            }

            $status = $lockedConcern->status->value ?? $lockedConcern->status;
            if (! in_array($status, ['resolved', 'rejected', 'spam', 'closed'], true)) {
                return 'not_terminal';
            }

            $mission = Mission::query()->where('concern_id', $lockedConcern->id)->lockForUpdate()->first();
            $missionStatus = $mission?->status?->value ?? $mission?->status;
            if ($mission && ! in_array($missionStatus, ['verified', 'cancelled'], true)) {
                return 'mission_not_terminal';
            }

            if ($lockedConcern->withdrawalRequests()->where('status', 'pending')->exists()) {
                return 'withdrawal_pending';
            }

            $reason = trim((string) ($validated['archive_reason'] ?? ''));
            $lockedConcern->update([
                'archived_at' => now(),
                'archive_reason' => $reason !== '' ? $reason : 'Archived by administrator.',
            ]);

            DB::table('audit_logs')->insert([
                'barangay_id' => $lockedConcern->barangay_id,
                'actor_id' => $request->user()->id,
                'action' => 'ARCHIVE_CONCERN',
                'entity_type' => 'Concern',
                'entity_id' => $lockedConcern->id,
                'metadata' => json_encode([
                    'status' => $status,
                    'mission_id' => $mission?->id,
                    'mission_status' => $missionStatus,
                    'archive_reason' => $reason !== '' ? $reason : null,
                ]),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);

            return 'archived';
        });

        return match ($result) {
            'already_archived' => back()->with('error', 'This report is already archived.'),
            'not_terminal' => back()->with('error', 'Only rejected, resolved, or closed reports can be archived.'),
            'mission_not_terminal' => back()->with('error', 'A mission must be verified or cancelled before its concern can be archived.'),
            'withdrawal_pending' => back()->with('error', 'Resolve the pending resident withdrawal request before archiving this report.'),
            default => back()->with('success', 'Report archived. Its history remains available in Archived Reports.'),
        };
    }

    public function resolveWithdrawalRequest(Request $request, string $concernId, string $withdrawalRequestId): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot resolve withdrawal requests.');
        }

        $validated = $request->validate([
            'action' => ['required', 'in:approve,deny'],
            'decision_note' => ['required', 'string', 'min:10', 'max:1000', 'regex:/\S/'],
        ]);

        $result = DB::transaction(function () use ($request, $concernId, $withdrawalRequestId, $validated) {
            $concern = Concern::query()
                ->where('barangay_id', $request->user()->barangay_id)
                ->whereKey($concernId)
                ->lockForUpdate()
                ->firstOrFail();
            $withdrawal = ConcernWithdrawalRequest::query()
                ->where('concern_id', $concern->id)
                ->whereKey($withdrawalRequestId)
                ->lockForUpdate()
                ->first();

            if (! $withdrawal || $withdrawal->status !== 'pending') {
                return 'not_pending';
            }

            $action = $validated['action'];
            $decisionNote = trim($validated['decision_note']);
            if ($action === 'approve') {
                $mission = Mission::query()->where('concern_id', $concern->id)->lockForUpdate()->first();
                if ($mission) {
                    $missionStatus = $mission->status->value ?? $mission->status;
                    if (! in_array($missionStatus, ['completed', 'verified', 'cancelled'], true)) {
                        $mission->update([
                            'status' => 'cancelled',
                            'review_hold_at' => null,
                            'closed_summary' => $decisionNote,
                        ]);
                        app(MissionLifecycleService::class)->recordStatusChange(
                            $mission,
                            $missionStatus,
                            'cancelled',
                            $request->user()->id,
                            $decisionNote,
                        );

                        $mission->loadMissing('personnel.user');
                        foreach ($mission->personnel as $personnel) {
                            if (! $personnel->user_id) {
                                continue;
                            }

                            Notification::create([
                                'user_id' => $personnel->user_id,
                                'channel' => 'in_app',
                                'event_type' => 'mission_cancelled',
                                'title' => 'Mission cancelled after resident withdrawal',
                                'body' => 'An administrator approved the resident withdrawal request and cancelled this mission.',
                                'payload' => ['mission_id' => $mission->id, 'concern_id' => $concern->id],
                                'is_read' => false,
                                'sent_at' => now(),
                            ]);
                        }
                    }
                }

                $fromStatus = $concern->status->value ?? $concern->status;
                if (! in_array($fromStatus, ['closed', 'rejected', 'spam'], true)) {
                    $concern->update([
                        'status' => 'closed',
                        'closed_summary' => 'Resident withdrawal approved: '.$decisionNote,
                    ]);
                    DB::table('concern_status_history')->insert([
                        'concern_id' => $concern->id,
                        'from_status' => $fromStatus,
                        'to_status' => 'closed',
                        'actor_id' => $request->user()->id,
                        'note' => 'Resident withdrawal approved: '.$decisionNote,
                        'created_at' => now(),
                    ]);
                    ConcernStatusUpdate::record(
                        $concern,
                        $fromStatus,
                        'closed',
                        $request->user()->id,
                        'Resident withdrawal approved: '.$decisionNote,
                    );
                }

                $concern->update([
                    'archived_at' => now(),
                    'archive_reason' => $withdrawal->reason ?: 'Resident withdrawal approved by staff.',
                ]);
            }

            $withdrawal->update([
                'status' => $action === 'approve' ? 'approved' : 'denied',
                'decided_by' => $request->user()->id,
                'decision_note' => $decisionNote,
                'decided_at' => now(),
            ]);

            if ($concern->reporter_id) {
                Notification::create([
                    'user_id' => $concern->reporter_id,
                    'channel' => 'in_app',
                    'event_type' => 'concern_withdrawal_decision',
                    'title' => $action === 'approve' ? 'Withdrawal request approved' : 'Withdrawal request not approved',
                    'body' => $action === 'approve'
                        ? 'Staff approved your request. The concern is archived and any active mission was cancelled.'
                        : 'Staff reviewed your request and decided to keep the concern active. Note: '.$decisionNote,
                    'payload' => ['concern_id' => $concern->id, 'withdrawal_request_id' => $withdrawal->id],
                    'is_read' => false,
                    'sent_at' => now(),
                ]);
            }

            DB::table('audit_logs')->insert([
                'barangay_id' => $concern->barangay_id,
                'actor_id' => $request->user()->id,
                'action' => $action === 'approve' ? 'APPROVE_CONCERN_WITHDRAWAL' : 'DENY_CONCERN_WITHDRAWAL',
                'entity_type' => 'Concern',
                'entity_id' => $concern->id,
                'metadata' => json_encode([
                    'withdrawal_request_id' => $withdrawal->id,
                    'decision_note' => $decisionNote,
                ]),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);

            return $action;
        });

        if ($result === 'not_pending') {
            return back()->with('error', 'This withdrawal request is no longer pending review.');
        }

        return back()->with('success', $result === 'approve'
            ? 'Withdrawal approved. The report was archived and any active mission was cancelled.'
            : 'Withdrawal request declined. The report remains active.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $barangayId = $request->user()->barangay_id;
        $concern = Concern::where('barangay_id', $barangayId)->findOrFail($id);
        $this->abortIfArchived($concern);
        $reasonMinLength = $request->input('status') === 'spam' ? 20 : 3;
        $validated = $request->validate([
            'status' => ['required', 'string'],
            'rejection_reason' => ['required_if:status,rejected,spam', 'nullable', 'string', 'min:'.$reasonMinLength, 'max:1000', 'regex:/\S/'],
            'false_report_reason' => ['required_if:status,spam', 'nullable', 'in:repeated_spam,fabricated_incident,misleading_evidence,other'],
            'confirm_false_report' => ['required_if:status,spam', 'accepted_if:status,spam'],
        ]);

        if (! $this->validateTransition($concern->status->value ?? $concern->status, $validated['status'])) {
            return back()->withErrors(['status' => 'Invalid status transition.']);
        }

        if ($validated['status'] === 'active' && ! $concern->mission()->exists()) {
            return back()->withErrors(['status' => 'Create and assign a mission before marking this report active.']);
        }
        if (in_array($validated['status'], ['active', 'under_review'], true)) {
            $concern->assertInScope();
        }

        $fromStatus = $concern->status->value ?? $concern->status;
        $attributes = ['status' => $validated['status'], 'staff_reviewed_by' => Auth::id()];

        if (in_array($validated['status'], ['rejected', 'spam'], true)) {
            $attributes['closed_summary'] = $validated['rejection_reason'];
        }

        DB::transaction(function () use ($concern, $attributes, $validated, $barangayId, $fromStatus, $id, $request): void {
            $concern->update($attributes);

            if ($validated['status'] === 'spam') {
                $reporterProfile = ResidentProfile::where('user_id', $concern->reporter_id)->first();
                $reversedXp = $reporterProfile
                    ? $reporterProfile->reverseValidReportAwardForConcern($concern->id, $barangayId)
                    : 0;
                $penalizedXp = $reporterProfile
                    ? $reporterProfile->penalize('report_false_spam', self::FALSE_REPORT_PENALTY_XP, 'concern', $concern->id, $barangayId)
                    : 0;
                app(ResidentReportWarningService::class)->notifyConfirmedFalseSpam(
                    $concern,
                    $concern->currentAiAnalysis,
                    $reversedXp,
                    $penalizedXp,
                    $validated['rejection_reason'],
                );
            }

            DB::table('concern_status_history')->insert([
                'concern_id' => $concern->id,
                'from_status' => $fromStatus,
                'to_status' => $validated['status'],
                'actor_id' => Auth::id(),
                'note' => $validated['status'] === 'spam'
                    ? 'False/spam classification ('.$validated['false_report_reason'].'): '.$validated['rejection_reason']
                    : ($validated['status'] === 'rejected'
                        ? 'Rejected: '.$validated['rejection_reason']
                        : 'Admin status update: '.$validated['status']),
                'created_at' => now(),
            ]);

            DB::table('audit_logs')->insert([
                'barangay_id' => $barangayId,
                'actor_id' => Auth::id(),
                'action' => 'UPDATE',
                'entity_type' => 'Concern',
                'entity_id' => $id,
                'metadata' => json_encode([
                    'details' => $validated['status'] === 'spam'
                        ? 'Classified as false/spam ('.$validated['false_report_reason'].'): '.$validated['rejection_reason']
                        : 'Updated report status to: '.$validated['status'],
                ]),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);

            if ($validated['status'] === 'active') {
                $this->notifyReporter(
                    $concern,
                    'concern_active',
                    'Concern Active',
                    'A mission has been deployed to address your report.',
                );
            } elseif ($validated['status'] === 'rejected') {
                $this->notifyReporter(
                    $concern,
                    'concern_rejected',
                    'Concern Rejected',
                    'Your report was rejected: '.$validated['rejection_reason'],
                );
            } elseif ($validated['status'] === 'resolved') {
                $this->notifyReporter(
                    $concern,
                    'concern_resolved',
                    'Concern Resolved',
                    'The barangay has resolved your concern.',
                );
            } elseif ($validated['status'] === 'closed') {
                $this->notifyReporter(
                    $concern,
                    'concern_closed',
                    'Concern Closed',
                    'The barangay has closed your concern.',
                );
            }
        });

        return back()->with('success', 'Status updated.');
    }

    public function confirmAI(Request $request, string $id): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $barangayId = $request->user()->barangay_id;
        $concern = Concern::where('barangay_id', $barangayId)->findOrFail($id);
        $this->abortIfArchived($concern);
        $concern->assertInScope();
        $previousStatus = $concern->status->value ?? $concern->status;
        $concern->update(['status' => 'under_review', 'staff_reviewed_by' => $request->user()->id, 'staff_reviewed_at' => now()]);

        if ($previousStatus !== 'under_review') {
            ConcernStatusUpdate::record(
                $concern,
                $previousStatus,
                'under_review',
                Auth::id(),
                'Barangay verified the concern for review.',
            );
        }

        DB::table('audit_logs')->insert([
            'barangay_id' => $barangayId,
            'actor_id' => Auth::id(),
            'action' => 'CONFIRM',
            'entity_type' => 'Concern',
            'entity_id' => $id,
            'metadata' => json_encode(['details' => 'Confirmed AI analysis for report: '.$concern->title]),
            'ip_address' => $request->ip(),
            'created_at' => now(),
        ]);

        return back()->with('success', 'AI verified.');
    }

    public function reviewScope(Request $request, string $id): RedirectResponse
    {
        abort_unless($request->user()->canModifySystem(), 403);
        $request->validate(['confirmed_non_emergency' => ['required', 'accepted']]);
        DB::transaction(function () use ($request, $id) {
            $concern = Concern::where('barangay_id', $request->user()->barangay_id)->lockForUpdate()->findOrFail($id);
            $this->abortIfArchived($concern);
            abort_unless(in_array($concern->scope_status, ['needs_review', 'out_of_scope'], true) && $concern->isAwaitingStaffDecision(), 409);
            if (app(ConcernClassification::class)->isActiveEmergency($concern->title.' '.$concern->description)) {
                throw ValidationException::withMessages(['confirmed_non_emergency' => ConcernClassification::EMERGENCY_NOTICE]);
            }
            $definition = $concern->categoryDefinition() ?? ConcernCategoryCode::Other;
            $concern->update(['scope_status' => 'in_scope', 'scope_reason' => 'An authorized barangay administrator reviewed and confirmed this as a non-emergency concern.', ...$definition->routing()]);
            AuditLogger::log('SCOPE_REVIEW', 'Concern', $concern->id, ['details' => 'Staff confirmed the concern is within the non-emergency scope.']);
        });

        return back()->with('success', 'Non-emergency scope confirmed.');
    }

    public function confirmAiVerdict(Request $request, string $id): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $barangayId = $request->user()->barangay_id;
        $concern = Concern::where('barangay_id', $barangayId)->findOrFail($id);
        $this->abortIfArchived($concern);
        $deadlinePolicy = app(ConcernResolutionDeadline::class);
        $maxDueDate = $deadlinePolicy->deadlineFor($concern)->toDateString();
        $action = $request->input('confirmed_action');
        $reasonMinLength = $action === 'spam' ? 20 : 3;

        $validated = $request->validate([
            'confirmed_action' => ['required', 'string', 'in:escalate,merge,dismiss,spam'],
            'personnel_ids' => ['present', 'array'],
            'personnel_ids.*' => ['exists:personnel,id'],
            'master_concern_id' => ['nullable', 'string', 'exists:concerns,id'],
            'rejection_reason' => ['required_if:confirmed_action,dismiss,spam', 'nullable', 'string', 'min:'.$reasonMinLength, 'max:1000', 'regex:/\S/'],
            'false_report_reason' => ['required_if:confirmed_action,spam', 'nullable', 'in:repeated_spam,fabricated_incident,misleading_evidence,other'],
            'confirm_false_report' => ['required_if:confirmed_action,spam', 'accepted_if:confirmed_action,spam'],
            'due_date' => ['nullable', 'date', 'before_or_equal:'.$maxDueDate],
        ], [
            'due_date.before_or_equal' => 'RA 11032 compliance: this due date exceeds the allowed resolution deadline.',
        ]);

        $action = $validated['confirmed_action'];
        $currentStatus = $concern->status->value ?? $concern->status;

        if ($action === 'spam' && ! in_array($currentStatus, ['submitted', 'ai_processed', 'under_review'], true)) {
            return back()->withErrors(['confirmed_action' => 'Only incoming or under-review reports can be classified as spam.']);
        }

        if ($concern->mission()->exists()) {
            return back()->with('error', 'A mission already exists for this report. Manage its personnel from the mission detail page.');
        }

        if ($action === 'escalate') {
            $concern->assertInScope();
            if ($validated['personnel_ids'] === []) {
                return back()->withErrors(['personnel_ids' => 'Assign at least one personnel member before deploying a mission.']);
            }

            $newlyAssignedPersonnelIds = [];
            $missionId = null;
            $lifecycle = app(MissionLifecycleService::class);
            if (! $lifecycle->areActivePersonnelInBarangay($validated['personnel_ids'], $barangayId)) {
                return back()->withErrors(['personnel_ids' => 'Select active personnel from this barangay only.']);
            }
            $department = app(MissionDepartmentAssignment::class)->departmentFor($concern, $validated['personnel_ids']);

            DB::transaction(function () use ($concern, $validated, $barangayId, $request, $deadlinePolicy, $lifecycle, $department, &$newlyAssignedPersonnelIds, &$missionId) {
                $previousConcernStatus = $concern->status->value ?? $concern->status;
                $existingMission = Mission::where('concern_id', $concern->id)->first();
                $previousStatus = $existingMission
                    ? ($existingMission->status->value ?? $existingMission->status)
                    : null;
                $mission = Mission::updateOrCreate(
                    ['concern_id' => $concern->id],
                    [
                        'barangay_id' => $barangayId,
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
                $concern->update(['status' => 'active', 'staff_reviewed_by' => Auth::id(), 'staff_reviewed_at' => now()]);
                if ($previousConcernStatus !== 'active') {
                    ConcernStatusUpdate::record(
                        $concern,
                        $previousConcernStatus,
                        'active',
                        $request->user()->id,
                        'A response mission was assigned to this concern.',
                    );

                    $points = $this->calculateCategoryXp($concern, $barangayId);

                    $reporterProfile = ResidentProfile::where('user_id', $concern->reporter_id)->first();
                    if ($reporterProfile) {
                        $reporterProfile->awardXp('valid_report', $points, 'concern', $concern->id, $barangayId);
                    }
                }

                DB::table('audit_logs')->insert([
                    'barangay_id' => $barangayId,
                    'actor_id' => Auth::id(),
                    'action' => 'CONFIRM_AI_ESCALATE',
                    'entity_type' => 'Mission',
                    'entity_id' => $mission->id,
                    'metadata' => json_encode(['details' => 'Confirmed AI verdict: Escalated report into field mission']),
                    'ip_address' => $request->ip(),
                    'created_at' => now(),
                ]);
            });

            foreach ($newlyAssignedPersonnelIds as $personnelId) {
                SendMissionAssignmentSms::dispatch($missionId, $personnelId);
            }

            $this->notifyReporter(
                $concern,
                'concern_active',
                'Concern Active',
                'A mission has been deployed to address your report based on AI triage confirmation.',
            );

            return redirect()->route('admin.reports.index')->with('success', 'AI verdict confirmed: Mission deployed.');
        }

        if ($action === 'merge') {
            $masterId = $validated['master_concern_id'] ?? $concern->currentAiAnalysis?->duplicate_candidate_id;

            if (! $masterId || $masterId === $concern->id) {
                return back()->withErrors(['master_concern_id' => 'A valid parent master concern must be specified.']);
            }

            DB::transaction(function () use ($concern, $masterId, $barangayId, $request) {
                $lockedConcern = Concern::whereKey($concern->id)->lockForUpdate()->firstOrFail();
                $masterConcern = $this->resolveMergeMaster((string) $masterId, $lockedConcern->id, $barangayId);
                $previousStatus = $lockedConcern->status->value ?? $lockedConcern->status;

                $lockedConcern->update([
                    'status' => 'resolved',
                    'duplicate_of_id' => $masterConcern->id,
                    'closed_summary' => 'Merged as duplicate into parent report: '.$masterConcern->title,
                    'staff_reviewed_by' => Auth::id(),
                    'staff_reviewed_at' => now(),
                ]);

                ConcernDuplicateLink::updateOrCreate(
                    [
                        'primary_concern_id' => $masterConcern->id,
                        'linked_concern_id' => $concern->id,
                    ],
                    [
                        'link_type' => 'merge',
                        'created_by' => Auth::id(),
                        'created_at' => now(),
                    ]
                );

                DB::table('concern_status_history')->insert([
                    'concern_id' => $concern->id,
                    'from_status' => $previousStatus,
                    'to_status' => 'resolved',
                    'actor_id' => Auth::id(),
                    'note' => 'Merged duplicate into master concern ID: '.$masterConcern->id,
                    'created_at' => now(),
                ]);

                DB::table('audit_logs')->insert([
                    'barangay_id' => $barangayId,
                    'actor_id' => Auth::id(),
                    'action' => 'CONFIRM_AI_MERGE',
                    'entity_type' => 'Concern',
                    'entity_id' => $concern->id,
                    'metadata' => json_encode([
                        'details' => 'Confirmed AI verdict: Merged duplicate report into master ID '.$masterConcern->id,
                        'master_concern_title' => $masterConcern->title,
                    ]),
                    'ip_address' => $request->ip(),
                    'created_at' => now(),
                ]);

                $this->notifyReporter(
                    $lockedConcern,
                    'concern_merged',
                    'Report Grouped with Existing Concern',
                    'Your report has been verified and combined with an ongoing community ticket: "'.$masterConcern->title.'". You will receive updates as resolution proceeds.',
                    [
                        'concern_id' => $concern->id,
                        'master_concern_id' => $masterConcern->id,
                    ],
                );
            });

            return redirect()->route('admin.reports.index')->with('success', 'AI verdict confirmed: Duplicate report successfully merged into master concern.');
        }

        if (in_array($action, ['dismiss', 'spam'], true)) {
            $currentAiAnalysis = $concern->currentAiAnalysis;
            $aiReportQuality = $currentAiAnalysis?->reportQuality();
            $isFalseSpam = $action === 'spam';
            $reason = $validated['rejection_reason'];
            $status = $isFalseSpam ? 'spam' : 'rejected';
            DB::transaction(function () use ($concern, $currentStatus, $status, $reason, $isFalseSpam, $validated, $barangayId, $currentAiAnalysis, $aiReportQuality, $id, $request): void {
                $concern->update([
                    'status' => $status,
                    'closed_summary' => $reason,
                    'staff_reviewed_by' => Auth::id(),
                    'staff_reviewed_at' => now(),
                ]);

                if ($isFalseSpam) {
                    $reporterProfile = ResidentProfile::where('user_id', $concern->reporter_id)->first();
                    $reversedXp = $reporterProfile
                        ? $reporterProfile->reverseValidReportAwardForConcern($concern->id, $barangayId)
                        : 0;
                    $penalizedXp = $reporterProfile
                        ? $reporterProfile->penalize('report_false_spam', self::FALSE_REPORT_PENALTY_XP, 'concern', $concern->id, $barangayId)
                        : 0;
                    app(ResidentReportWarningService::class)->notifyConfirmedFalseSpam(
                        $concern,
                        $currentAiAnalysis,
                        $reversedXp,
                        $penalizedXp,
                        $reason,
                    );
                }

                DB::table('concern_status_history')->insert([
                    'concern_id' => $concern->id,
                    'from_status' => $currentStatus,
                    'to_status' => $status,
                    'actor_id' => Auth::id(),
                    'note' => $isFalseSpam
                        ? 'False/spam classification ('.$validated['false_report_reason'].'): '.$reason
                        : 'Dismissed/Rejected: '.$reason,
                    'created_at' => now(),
                ]);

                DB::table('audit_logs')->insert([
                    'barangay_id' => $barangayId,
                    'actor_id' => Auth::id(),
                    'action' => $isFalseSpam ? 'CLASSIFY_FALSE_SPAM_REPORT' : 'CONFIRM_AI_DISMISS',
                    'entity_type' => 'Concern',
                    'entity_id' => $id,
                    'metadata' => json_encode([
                        'details' => $isFalseSpam
                            ? 'Classified as false/spam ('.$validated['false_report_reason'].'): '.$reason
                            : 'Dismissed report: '.$reason,
                        'ai_report_quality' => $aiReportQuality,
                    ]),
                    'ip_address' => $request->ip(),
                    'created_at' => now(),
                ]);

                if (! $isFalseSpam) {
                    $this->notifyReporter(
                        $concern,
                        'concern_rejected',
                        'Concern Rejected',
                        'Your report was dismissed: '.$reason,
                    );
                }
            });

            return redirect()->route('admin.reports.index')->with(
                'success',
                $isFalseSpam ? 'Report classified as false/spam; up to 5 Civic XP deducted.' : 'Report dismissed without a Civic XP deduction.',
            );
        }

        return back()->with('error', 'Invalid action specified.');
    }

    public function mergeDuplicate(Request $request, string $id): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $barangayId = $request->user()->barangay_id;
        $concern = Concern::where('barangay_id', $barangayId)->findOrFail($id);
        $this->abortIfArchived($concern);

        $validated = $request->validate([
            'master_concern_id' => ['required', 'string', 'exists:concerns,id'],
        ]);

        DB::transaction(function () use ($concern, $validated, $barangayId, $request) {
            $lockedConcern = Concern::whereKey($concern->id)->lockForUpdate()->firstOrFail();
            $masterConcern = $this->resolveMergeMaster($validated['master_concern_id'], $lockedConcern->id, $barangayId);
            $previousStatus = $lockedConcern->status->value ?? $lockedConcern->status;

            $lockedConcern->update([
                'status' => 'resolved',
                'duplicate_of_id' => $masterConcern->id,
                'closed_summary' => 'Merged as a duplicate into: '.$masterConcern->title,
                'staff_reviewed_by' => Auth::id(),
                'staff_reviewed_at' => now(),
            ]);

            ConcernDuplicateLink::updateOrCreate(
                [
                    'primary_concern_id' => $masterConcern->id,
                    'linked_concern_id' => $concern->id,
                ],
                [
                    'link_type' => 'merge',
                    'created_by' => Auth::id(),
                    'created_at' => now(),
                ]
            );

            DB::table('concern_status_history')->insert([
                'concern_id' => $concern->id,
                'from_status' => $previousStatus,
                'to_status' => 'resolved',
                'actor_id' => Auth::id(),
                'note' => 'Merged duplicate into master concern ID: '.$masterConcern->id,
                'created_at' => now(),
            ]);

            DB::table('audit_logs')->insert([
                'barangay_id' => $barangayId,
                'actor_id' => Auth::id(),
                'action' => 'MERGE',
                'entity_type' => 'Concern',
                'entity_id' => $concern->id,
                'metadata' => json_encode(['details' => 'Merged duplicate report into master record ID: '.$masterConcern->id]),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);

            $this->notifyReporter(
                $lockedConcern,
                'concern_merged',
                'Report Grouped with Existing Concern',
                'Your report has been verified and combined with an ongoing ticket: "'.$masterConcern->title.'".',
                [
                    'concern_id' => $concern->id,
                    'master_concern_id' => $masterConcern->id,
                ],
            );
        });

        return redirect()->route('admin.reports.index')->with('success', 'Report merged successfully into master concern.');
    }

    private function resolveMergeMaster(string $masterId, string $concernId, string $barangayId): Concern
    {
        $masterConcern = Concern::query()
            ->where('barangay_id', $barangayId)
            ->whereNull('duplicate_of_id')
            ->whereIn('status', self::MERGE_MASTER_STATUSES)
            ->lockForUpdate()
            ->find($masterId);

        if (! $masterConcern || $masterConcern->id === $concernId) {
            throw ValidationException::withMessages([
                'master_concern_id' => 'Choose an unresolved report that has not already been merged as the parent.',
            ]);
        }

        return $masterConcern;
    }

    public function rejectConcern(Request $request, string $id): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $barangayId = $request->user()->barangay_id;
        $concern = Concern::where('barangay_id', $barangayId)->findOrFail($id);
        $this->abortIfArchived($concern);
        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'min:3', 'max:1000', 'regex:/\S/'],
        ]);
        $reason = $validated['rejection_reason'];

        $concern->update(['status' => 'rejected', 'closed_summary' => $reason]);

        DB::table('concern_status_history')->insert([
            'concern_id' => $concern->id,
            'from_status' => $concern->getOriginal('status') ?? 'under_review',
            'to_status' => 'rejected',
            'actor_id' => Auth::id(),
            'note' => 'Rejected: '.$reason,
            'created_at' => now(),
        ]);

        DB::table('audit_logs')->insert([
            'barangay_id' => $barangayId,
            'actor_id' => Auth::id(),
            'action' => 'REJECT',
            'entity_type' => 'Concern',
            'entity_id' => $id,
            'metadata' => json_encode(['details' => 'Rejected report due to: '.$reason]),
            'ip_address' => $request->ip(),
            'created_at' => now(),
        ]);

        $this->notifyReporter($concern, 'concern_rejected', 'Concern Rejected', 'Your report was rejected: '.$reason);

        return redirect()->route('admin.reports.index')->with('success', 'Rejected.');
    }

    public function resolveFalseSpamAppeal(Request $request, string $concernId): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot resolve resident appeals.');
        }

        $validated = $request->validate([
            'action' => ['required', 'in:approve,reject'],
            'resolution_note' => ['required', 'string', 'min:10', 'max:1000', 'regex:/\S/'],
        ]);
        $barangayId = $request->user()->barangay_id;

        $result = DB::transaction(function () use ($validated, $concernId, $barangayId, $request) {
            $concern = Concern::query()
                ->where('barangay_id', $barangayId)
                ->whereKey($concernId)
                ->lockForUpdate()
                ->firstOrFail();
            $this->abortIfArchived($concern);
            $appeal = DB::table('resident_report_appeals')
                ->where('concern_id', $concern->id)
                ->lockForUpdate()
                ->first();

            if (! $appeal || $appeal->status !== 'pending') {
                return 'appeal_not_pending';
            }

            if ($appeal->user_id !== $concern->reporter_id) {
                abort(409, 'Appeal reporter does not match the concern reporter.');
            }

            if ($validated['action'] === 'approve' && ($concern->status->value ?? $concern->status) !== 'spam') {
                return 'concern_no_longer_spam';
            }

            $status = $validated['action'] === 'approve' ? 'approved' : 'rejected';
            DB::table('resident_report_appeals')
                ->where('id', $appeal->id)
                ->update([
                    'status' => $status,
                    'resolved_by' => $request->user()->id,
                    'resolution_note' => $validated['resolution_note'],
                    'resolved_at' => now(),
                    'updated_at' => now(),
                ]);

            $restoredXp = 0;
            if ($status === 'approved') {
                $fromStatus = $concern->status->value ?? $concern->status;
                $profile = ResidentProfile::where('user_id', $appeal->user_id)->first();
                $restoredXp = $profile
                    ? $profile->restoreFalseSpamAdjustmentsForConcern($concern->id, $barangayId)
                    : 0;

                $concern->update([
                    'status' => 'rejected',
                    'closed_summary' => 'False/spam finding overturned on appeal: '.$validated['resolution_note'],
                    'staff_reviewed_by' => $request->user()->id,
                    'staff_reviewed_at' => now(),
                ]);
                DB::table('concern_status_history')->insert([
                    'concern_id' => $concern->id,
                    'from_status' => $fromStatus,
                    'to_status' => 'rejected',
                    'actor_id' => $request->user()->id,
                    'note' => 'False/spam decision overturned on appeal: '.$validated['resolution_note'],
                    'created_at' => now(),
                ]);
            }

            DB::table('audit_logs')->insert([
                'barangay_id' => $barangayId,
                'actor_id' => $request->user()->id,
                'action' => $status === 'approved' ? 'APPROVE_FALSE_SPAM_APPEAL' : 'REJECT_FALSE_SPAM_APPEAL',
                'entity_type' => 'Concern',
                'entity_id' => $concern->id,
                'metadata' => json_encode([
                    'appeal_id' => $appeal->id,
                    'details' => $validated['resolution_note'],
                    'civic_xp_restored' => $restoredXp,
                ]),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);

            Notification::create([
                'user_id' => $appeal->user_id,
                'channel' => 'in_app',
                'event_type' => 'resident_report_appeal_resolved',
                'title' => $status === 'approved' ? 'Report Appeal Approved' : 'Report Appeal Reviewed',
                'body' => ($status === 'approved'
                    ? "Your appeal was approved. The false/spam decision was overturned and {$restoredXp} Civic XP were restored where available."
                    : 'Your appeal was reviewed and the false/spam decision remains in place.')
                    .' Administrator note: '.$validated['resolution_note'],
                'payload' => ['concern_id' => $concern->id, 'appeal_id' => $appeal->id],
                'is_read' => false,
                'sent_at' => now(),
            ]);

            return $status;
        });

        if ($result === 'appeal_not_pending') {
            return back()->with('error', 'This appeal is no longer pending review.');
        }
        if ($result === 'concern_no_longer_spam') {
            return back()->with('error', 'This concern is no longer classified as false/spam.');
        }

        return back()->with('success', $result === 'approved'
            ? 'Appeal approved; the false/spam decision was overturned.'
            : 'Appeal reviewed; the false/spam decision remains in place.');
    }

    public function createMission(Request $request, string $id): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $barangayId = $request->user()->barangay_id;
        $concern = Concern::where('barangay_id', $barangayId)->findOrFail($id);
        $this->abortIfArchived($concern);
        $deadlinePolicy = app(ConcernResolutionDeadline::class);
        $maxDueDate = $deadlinePolicy->deadlineFor($concern)->toDateString();

        $validated = $request->validate([
            'personnel_ids' => ['required', 'array', 'min:1'],
            'personnel_ids.*' => ['exists:personnel,id'],
            'mission_notes' => ['nullable', 'string'],
            'due_date' => ['nullable', 'date', 'before_or_equal:'.$maxDueDate],
        ], [
            'due_date.before_or_equal' => 'RA 11032 compliance: this due date exceeds the allowed resolution deadline.',
        ]);

        $newlyAssignedPersonnelIds = [];
        $missionId = null;
        $lifecycle = app(MissionLifecycleService::class);
        if (! $lifecycle->areActivePersonnelInBarangay($validated['personnel_ids'], $barangayId)) {
            return back()->withErrors(['personnel_ids' => 'Select active personnel from this barangay only.']);
        }
        $department = app(MissionDepartmentAssignment::class)->departmentFor($concern, $validated['personnel_ids']);

        DB::transaction(function () use ($concern, $validated, $barangayId, $request, $deadlinePolicy, $lifecycle, $department, &$newlyAssignedPersonnelIds, &$missionId) {
            $previousConcernStatus = $concern->status->value ?? $concern->status;
            $existingMission = Mission::where('concern_id', $concern->id)->first();
            $previousStatus = $existingMission
                ? ($existingMission->status->value ?? $existingMission->status)
                : null;
            $mission = Mission::updateOrCreate(
                ['concern_id' => $concern->id],
                [
                    'barangay_id' => $barangayId,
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

            $concern->update(['status' => 'active']);
            if ($previousConcernStatus !== 'active') {
                ConcernStatusUpdate::record(
                    $concern,
                    $previousConcernStatus,
                    'active',
                    $request->user()->id,
                    'A response mission was assigned to this concern.',
                );

                // ==========================================
                // DYNAMIC CATEGORY-BASED CIVIC XP
                // ==========================================
                $points = $this->calculateCategoryXp($concern, $barangayId);

                $reporterProfile = ResidentProfile::where('user_id', $concern->reporter_id)->first();
                if ($reporterProfile) {
                    $reporterProfile->awardXp('valid_report', $points, 'concern', $concern->id, $barangayId);
                }
                // ==========================================
            }

            DB::table('audit_logs')->insert([
                'barangay_id' => $barangayId,
                'actor_id' => Auth::id(),
                'action' => 'ESCALATE',
                'entity_type' => 'Mission',
                'entity_id' => $mission->id,
                'metadata' => json_encode(['details' => 'Escalated report into field mission with multiple personnel assigned']),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);
        });

        foreach ($newlyAssignedPersonnelIds as $personnelId) {
            SendMissionAssignmentSms::dispatch($missionId, $personnelId);
        }

        $this->notifyReporter($concern, 'concern_active', 'Concern Active', 'A mission has been deployed to address your report.');

        return redirect()->route('admin.reports.index')->with('success', 'Mission deployed.');
    }
}
