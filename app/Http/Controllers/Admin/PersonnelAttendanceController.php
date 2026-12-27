<?php

namespace App\Http\Controllers\Admin;

use App\Enums\PersonnelShift;
use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\Personnel;
use App\Models\PersonnelScheduleChangeRequest;
use App\Services\PersonnelRosterService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PersonnelAttendanceController extends Controller
{
    public function index(Request $request, PersonnelRosterService $roster): Response
    {
        $barangayId = $request->user()->barangay_id;
        $today = now(config('app.timezone'))->toDateString();
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
        $search = trim((string) ($validated['search'] ?? ''));
        $perPage = (int) ($validated['per_page'] ?? 25);
        $personnelPage = Personnel::with(['user', 'attendances' => fn ($query) => $query->whereDate('shift_date', $today)])
            ->whereHas('user', fn ($query) => $query->where('barangay_id', $barangayId)->where('role', 'personnel'))
            ->when($search !== '', fn ($query) => $query->whereHas('user', function ($user) use ($search) {
                $user->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('account_id', 'like', "%{$search}%");
            }))
            ->orderBy('department')
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString()
            ->through(function (Personnel $member) use ($roster, $today) {
                $duty = $roster->currentDuty($member);
                $schedule = $duty['schedule'] ?? $roster->scheduleFor($member, $today);
                $scheduledToday = $schedule && (
                    $duty !== null
                    || in_array((int) Carbon::parse($today)->dayOfWeekIso, $schedule->days_of_week ?? [], true)
                );
                $attendance = $duty['attendance'] ?? $member->attendances->first() ?? $roster->openAttendance($member);
                $active = (bool) ($member->is_active && $member->user?->is_active);
                $status = ! $active
                    ? 'Inactive'
                    : ($attendance?->checked_in_at && ! $attendance->checked_out_at
                        ? ($duty ? 'On duty' : 'Shift ended — check out')
                        : ($attendance?->checked_out_at
                            ? 'Checked out'
                            : (! $schedule ? 'No schedule' : (! $scheduledToday ? 'Rest day' : 'Not checked in'))));

                return [
                    'id' => $member->id,
                    'name' => trim(($member->user?->first_name ?? '').' '.($member->user?->last_name ?? '')),
                    'department' => $member->department,
                    'role' => $member->role,
                    'active' => $active,
                    'shift_scheduled' => $member->hasShiftSchedule(),
                    'schedule' => $schedule ? [
                        'label' => $schedule->label,
                        'shift_code' => $schedule->shift_code,
                        'days_of_week' => $schedule->days_of_week,
                        'starts_at' => substr($schedule->starts_at, 0, 5),
                        'ends_at' => substr($schedule->ends_at, 0, 5),
                        'effective_from' => $schedule->effective_from->toDateString(),
                    ] : null,
                    'schedule_history' => $member->schedules()
                        ->orderByDesc('effective_from')
                        ->limit(5)
                        ->get()
                        ->map(fn ($entry) => [
                            'label' => $entry->label,
                            'starts_at' => substr($entry->starts_at, 0, 5),
                            'ends_at' => substr($entry->ends_at, 0, 5),
                            'effective_from' => $entry->effective_from->toDateString(),
                            'effective_until' => $entry->effective_until?->toDateString(),
                        ]),
                    'status' => $status,
                    'checked_in_at' => $attendance?->checked_in_at?->timezone(config('app.timezone'))->format('g:i A'),
                    'checked_out_at' => $attendance?->checked_out_at?->timezone(config('app.timezone'))->format('g:i A'),
                ];
            });

        $requests = PersonnelScheduleChangeRequest::with(['personnel.user'])
            ->where('status', 'pending')
            ->whereHas('personnel.user', fn ($query) => $query->where('barangay_id', $barangayId))
            ->latest()
            ->limit(100)
            ->get()
            ->map(fn (PersonnelScheduleChangeRequest $change) => [
                'id' => $change->id,
                'personnel_id' => $change->personnel_id,
                'name' => trim(($change->personnel?->user?->first_name ?? '').' '.($change->personnel?->user?->last_name ?? '')),
                'department' => $change->personnel?->department,
                'role' => $change->personnel?->role,
                'label' => $change->label,
                'shift_code' => $change->shift_code,
                'days_of_week' => $change->days_of_week,
                'starts_at' => substr($change->starts_at, 0, 5),
                'ends_at' => substr($change->ends_at, 0, 5),
                'effective_from' => $change->effective_from->toDateString(),
                'reason' => $change->reason,
                'created_at' => $change->created_at?->timezone(config('app.timezone'))->format('M j, Y g:i A'),
            ]);

        return Inertia::render('Admin/Attendance/Index', [
            'personnel' => $personnelPage->getCollection()->values(),
            'requests' => $requests,
            'shift_options' => PersonnelShift::options(),
            'today' => Carbon::parse($today)->format('l, F j, Y'),
            'pagination' => [
                'current_page' => $personnelPage->currentPage(),
                'last_page' => max(1, $personnelPage->lastPage()),
                'per_page' => $personnelPage->perPage(),
                'total' => $personnelPage->total(),
            ],
            'filters' => ['search' => $search, 'per_page' => $perPage],
        ]);
    }

    public function assignSchedule(Request $request, PersonnelRosterService $roster): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify personnel schedules.');
        }

        $validated = $request->validate([
            'personnel_id' => ['required', 'string', 'exists:personnel,id'],
            'label' => ['nullable', 'string', 'max:100'],
            'shift_code' => ['nullable', Rule::enum(PersonnelShift::class)],
            'days_of_week' => ['nullable', 'array', 'min:1'],
            'days_of_week.*' => ['integer', 'between:1,7'],
            'starts_at' => ['nullable', 'date_format:H:i'],
            'ends_at' => ['nullable', 'date_format:H:i'],
            'effective_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ]);

        $personnel = Personnel::with('user')->findOrFail($validated['personnel_id']);
        abort_unless($personnel->user?->barangay_id === $request->user()->barangay_id, 403);
        abort_unless($personnel->is_active && $personnel->user?->is_active, 422, 'Only active personnel can be assigned a schedule.');

        if (! $personnel->hasShiftSchedule()) {
            $validated = array_replace($validated, $request->validate([
                'label' => ['required', 'string', 'max:100'],
                'days_of_week' => ['required', 'array', 'min:1'],
                'days_of_week.*' => ['integer', 'between:1,7'],
                'starts_at' => ['required', 'date_format:H:i'],
                'ends_at' => ['required', 'date_format:H:i'],
            ]));
        }

        if (
            $validated['effective_from'] <= now(config('app.timezone'))->toDateString()
            && $roster->scheduleFor($personnel, $validated['effective_from'])
        ) {
            throw ValidationException::withMessages([
                'effective_from' => 'An existing schedule can only be changed from a future effective date.',
            ]);
        }

        $schedule = $this->scheduleData($request, $personnel, $validated);
        DB::transaction(function () use ($personnel, $schedule, $validated, $request, $roster) {
            $lockedPersonnel = Personnel::query()->lockForUpdate()->findOrFail($personnel->id);
            $roster->applySchedule($lockedPersonnel, $schedule, $validated['effective_from'], $request->user()->id);
        });

        Notification::create([
            'user_id' => $personnel->user_id,
            'channel' => 'in_app',
            'event_type' => 'personnel_schedule_assigned',
            'title' => 'Work schedule updated',
            'body' => "Your schedule is now {$schedule['label']} starting {$validated['effective_from']}.",
            'payload' => ['effective_from' => $validated['effective_from']],
            'is_read' => false,
            'sent_at' => now(),
        ]);
        return back()->with('success', 'Schedule assigned with an effective date.');
    }

    public function resolveRequest(Request $request, string $id, PersonnelRosterService $roster): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot review schedule requests.');
        }

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'review_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $changeRequest = PersonnelScheduleChangeRequest::with('personnel.user')->findOrFail($id);
        abort_unless($changeRequest->personnel?->user?->barangay_id === $request->user()->barangay_id, 403);
        if ($changeRequest->status !== 'pending') {
            throw ValidationException::withMessages(['decision' => 'This schedule request has already been reviewed.']);
        }

        DB::transaction(function () use ($changeRequest, $validated, $request, $roster) {
            $lockedRequest = PersonnelScheduleChangeRequest::query()->lockForUpdate()->findOrFail($changeRequest->id);
            if ($lockedRequest->status !== 'pending') {
                throw ValidationException::withMessages(['decision' => 'This schedule request has already been reviewed.']);
            }

            if ($validated['decision'] === 'approve') {
                $personnel = Personnel::query()->lockForUpdate()->findOrFail($lockedRequest->personnel_id);
                if ($lockedRequest->effective_from->toDateString() < now(config('app.timezone'))->toDateString()) {
                    throw ValidationException::withMessages(['decision' => 'The requested effective date has passed. Ask the personnel member to submit a new request.']);
                }
                $shiftCode = $personnel->hasShiftSchedule()
                    ? PersonnelShift::tryFrom($lockedRequest->shift_code ?? '')
                    : null;
                if (! $personnel->hasShiftSchedule() && $lockedRequest->shift_code) {
                    throw ValidationException::withMessages(['decision' => 'This request no longer matches the personnel role.']);
                }
                if ($personnel->hasShiftSchedule() && ! $shiftCode) {
                    throw ValidationException::withMessages(['decision' => 'This Tanod request no longer matches an eligible shift.']);
                }

                $roster->applySchedule($personnel, [
                    'label' => $lockedRequest->label,
                    'shift_code' => $shiftCode?->value,
                    'days_of_week' => $shiftCode ? [1, 2, 3, 4, 5, 6, 7] : $lockedRequest->days_of_week,
                    'starts_at' => $lockedRequest->starts_at,
                    'ends_at' => $lockedRequest->ends_at,
                ], $lockedRequest->effective_from->toDateString(), $request->user()->id);
            }

            $lockedRequest->update([
                'status' => $validated['decision'] === 'approve' ? 'approved' : 'rejected',
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
                'review_note' => filled($validated['review_note'] ?? null) ? trim($validated['review_note']) : null,
            ]);
        });

        Notification::create([
            'user_id' => $changeRequest->personnel->user_id,
            'channel' => 'in_app',
            'event_type' => 'personnel_schedule_request_reviewed',
            'title' => 'Schedule request reviewed',
            'body' => $validated['decision'] === 'approve'
                ? "Your schedule request was approved for {$changeRequest->effective_from->format('M j, Y')}."
                : 'Your schedule request was not approved.',
            'payload' => ['request_id' => $changeRequest->id],
            'is_read' => false,
            'sent_at' => now(),
        ]);

        return back()->with('success', 'Schedule request reviewed.');
    }

    private function scheduleData(Request $request, Personnel $personnel, array $validated): array
    {
        if ($personnel->hasShiftSchedule()) {
            $shift = PersonnelShift::tryFrom($validated['shift_code'] ?? '');
            if (! $shift) {
                throw ValidationException::withMessages(['shift_code' => 'Select a shift for this Peace & Order Tanod.']);
            }

            [$startsAt, $endsAt] = match ($shift) {
                PersonnelShift::Morning => ['08:00', '16:00'],
                PersonnelShift::Evening => ['16:00', '00:00'],
                PersonnelShift::Overnight => ['00:00', '08:00'],
            };

            return [
                'label' => $shift->label(),
                'shift_code' => $shift->value,
                'days_of_week' => [1, 2, 3, 4, 5, 6, 7],
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
            ];
        }

        if (filled($validated['shift_code'] ?? null)) {
            throw ValidationException::withMessages(['shift_code' => 'Fixed Tanod shifts are only available to Peace & Order Tanods.']);
        }

        if (($validated['starts_at'] ?? null) === ($validated['ends_at'] ?? null)) {
            throw ValidationException::withMessages(['ends_at' => 'A schedule must have a different start and end time.']);
        }

        return [
            'label' => trim($validated['label'] ?? $personnel->role ?? 'Work schedule'),
            'shift_code' => null,
            'days_of_week' => array_values(array_unique(array_map('intval', $validated['days_of_week'] ?? []))),
            'starts_at' => $validated['starts_at'],
            'ends_at' => $validated['ends_at'],
        ];
    }
}
