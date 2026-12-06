<?php

namespace App\Http\Controllers\Personnel;

use App\Enums\PersonnelShift;
use App\Http\Controllers\Controller;
use App\Models\Notification;
use App\Models\Personnel;
use App\Models\PersonnelAttendance;
use App\Models\PersonnelScheduleChangeRequest;
use App\Services\PersonnelRosterService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AttendanceController extends Controller
{
    public function index(Request $request, PersonnelRosterService $roster): Response
    {
        $personnel = $this->personnel($request);
        $today = now(config('app.timezone'))->toDateString();
        $duty = $roster->currentDuty($personnel);
        $schedule = $duty['schedule'] ?? $roster->scheduleFor($personnel, $today);
        $openAttendance = $roster->openAttendance($personnel);
        $attendance = $duty['attendance'] ?? $personnel->attendances()
            ->whereDate('shift_date', $today)
            ->with('schedule')
            ->first() ?? $openAttendance;
        $attendance?->loadMissing('schedule');

        $requests = $personnel->scheduleChangeRequests()
            ->latest()
            ->limit(10)
            ->get()
            ->map(fn (PersonnelScheduleChangeRequest $change) => [
                'id' => $change->id,
                'label' => $change->label,
                'starts_at' => substr($change->starts_at, 0, 5),
                'ends_at' => substr($change->ends_at, 0, 5),
                'effective_from' => $change->effective_from->toDateString(),
                'status' => $change->status,
                'reason' => $change->reason,
                'review_note' => $change->review_note,
            ]);

        return Inertia::render('Personnel/Attendance', [
            'schedule' => $schedule ? [
                'label' => $schedule->label,
                'shift_code' => $schedule->shift_code,
                'days_of_week' => $schedule->days_of_week,
                'starts_at' => substr($schedule->starts_at, 0, 5),
                'ends_at' => substr($schedule->ends_at, 0, 5),
                'effective_from' => $schedule->effective_from->toDateString(),
            ] : null,
            'attendance' => $attendance ? [
                'shift_date' => $attendance->shift_date->toDateString(),
                'checked_in_at' => $attendance->checked_in_at?->timezone(config('app.timezone'))->format('g:i A'),
                'checked_out_at' => $attendance->checked_out_at?->timezone(config('app.timezone'))->format('g:i A'),
                'schedule_label' => $attendance->schedule?->label,
            ] : null,
            'requests' => $requests,
            'today' => Carbon::parse($today)->format('l, F j, Y'),
            'can_request_shift' => $personnel->hasShiftSchedule(),
            'has_schedule' => $schedule !== null,
            'shift_options' => PersonnelShift::options(),
            'minimum_effective_from' => now(config('app.timezone'))->addDay()->toDateString(),
            'can_check_in' => $roster->scheduledWindowNow($personnel) !== null,
            'has_open_attendance' => $openAttendance !== null,
            'is_on_duty' => $roster->isOnDuty($personnel),
            'open_mission_count' => $personnel->missions()
                ->whereIn('missions.status', ['assigned', 'acknowledged', 'in_progress'])
                ->count(),
            'is_scheduled_today' => $schedule
                && in_array((int) Carbon::parse($today)->dayOfWeekIso, $schedule->days_of_week ?? [], true),
        ]);
    }

    public function checkIn(Request $request, PersonnelRosterService $roster): RedirectResponse
    {
        $personnel = $this->personnel($request);
        abort_unless($personnel->is_active && $request->user()->is_active, 403, 'Inactive personnel cannot check in.');
        $now = now(config('app.timezone'));
        $window = $roster->scheduledWindowNow($personnel, $now);
        if (! $window) {
            throw ValidationException::withMessages([
                'attendance' => 'Check-in is available only during your assigned work hours.',
            ]);
        }

        DB::transaction(function () use ($personnel, $window, $now) {
            Personnel::query()->lockForUpdate()->findOrFail($personnel->id);
            $openAttendance = PersonnelAttendance::query()
                ->where('personnel_id', $personnel->id)
                ->whereNotNull('checked_in_at')
                ->whereNull('checked_out_at')
                ->lockForUpdate()
                ->first();
            if ($openAttendance) {
                throw ValidationException::withMessages([
                    'attendance' => 'Check out from your previous shift before checking in again.',
                ]);
            }

            $existing = PersonnelAttendance::query()
                ->where('personnel_id', $personnel->id)
                ->whereDate('shift_date', $window['shift_date'])
                ->lockForUpdate()
                ->first();

            if ($existing?->checked_in_at) {
                throw ValidationException::withMessages(['attendance' => 'You are already checked in for this shift.']);
            }

            PersonnelAttendance::query()->create([
                'id' => (string) Str::uuid(),
                'personnel_id' => $personnel->id,
                'personnel_schedule_id' => $window['schedule']->id,
                'shift_date' => $window['shift_date'],
                'checked_in_at' => $now,
            ]);
        });

        return back()->with('success', 'You are checked in and marked on duty.');
    }

    public function checkOut(Request $request): RedirectResponse
    {
        $personnel = $this->personnel($request);
        $attendance = $personnel->attendances()
            ->whereNotNull('checked_in_at')
            ->whereNull('checked_out_at')
            ->orderByDesc('shift_date')
            ->first();

        if (! $attendance) {
            throw ValidationException::withMessages(['attendance' => 'There is no open attendance record to check out from.']);
        }

        $now = now(config('app.timezone'));
        if ($now->lt($attendance->checked_in_at)) {
            throw ValidationException::withMessages(['attendance' => 'Check-out cannot be before check-in.']);
        }

        DB::transaction(function () use ($attendance, $now) {
            $lockedAttendance = PersonnelAttendance::query()->lockForUpdate()->findOrFail($attendance->id);
            if ($lockedAttendance->checked_out_at) {
                throw ValidationException::withMessages(['attendance' => 'This shift has already been checked out.']);
            }
            $lockedAttendance->update(['checked_out_at' => $now]);
        });

        return back()->with('success', 'You are checked out.');
    }

    public function requestScheduleChange(Request $request): RedirectResponse
    {
        $personnel = $this->personnel($request);
        abort_unless($personnel->is_active && $request->user()->is_active, 403, 'Inactive personnel cannot request a schedule change.');

        $validated = $request->validate([
            'label' => ['nullable', 'string', 'max:100'],
            'shift_code' => ['nullable', 'in:morning,evening,overnight'],
            'days_of_week' => ['nullable', 'array', 'min:1'],
            'days_of_week.*' => ['integer', 'between:1,7'],
            'starts_at' => ['nullable', 'date_format:H:i'],
            'ends_at' => ['nullable', 'date_format:H:i'],
            'effective_from' => ['required', 'date_format:Y-m-d', 'after:today'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        if ($personnel->hasShiftSchedule()) {
            $shift = PersonnelShift::tryFrom($validated['shift_code'] ?? '');
            if (! $shift) {
                throw ValidationException::withMessages(['shift_code' => 'Select a shift for your Peace & Order Tanod schedule.']);
            }
            [$startsAt, $endsAt] = match ($shift) {
                PersonnelShift::Morning => ['08:00', '16:00'],
                PersonnelShift::Evening => ['16:00', '00:00'],
                PersonnelShift::Overnight => ['00:00', '08:00'],
            };
            $schedule = [
                'label' => $shift->label(),
                'shift_code' => $shift->value,
                'days_of_week' => [1, 2, 3, 4, 5, 6, 7],
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
            ];
        } else {
            if (filled($validated['shift_code'] ?? null)) {
                throw ValidationException::withMessages(['shift_code' => 'Fixed Tanod shifts are not available for your role.']);
            }
            if (($validated['starts_at'] ?? null) === ($validated['ends_at'] ?? null)) {
                throw ValidationException::withMessages(['ends_at' => 'A schedule must have a different start and end time.']);
            }
            if (empty($validated['days_of_week']) || empty($validated['starts_at']) || empty($validated['ends_at'])) {
                throw ValidationException::withMessages(['schedule' => 'Select workdays and enter both schedule times.']);
            }
            $schedule = [
                'label' => trim($validated['label'] ?? $personnel->role ?? 'Work schedule'),
                'shift_code' => null,
                'days_of_week' => array_values(array_unique(array_map('intval', $validated['days_of_week'] ?? []))),
                'starts_at' => $validated['starts_at'],
                'ends_at' => $validated['ends_at'],
            ];
        }

        $changeRequest = DB::transaction(function () use ($personnel, $schedule, $validated) {
            Personnel::query()->lockForUpdate()->findOrFail($personnel->id);
            if ($personnel->scheduleChangeRequests()->where('status', 'pending')->exists()) {
                throw ValidationException::withMessages(['reason' => 'You already have a pending schedule-change request.']);
            }

            return $personnel->scheduleChangeRequests()->create([
                ...$schedule,
                'effective_from' => $validated['effective_from'],
                'reason' => trim($validated['reason']),
                'status' => 'pending',
            ]);
        });

        Notification::notifyBarangayAdmins(
            $request->user()->barangay_id,
            'personnel_schedule_change_requested',
            'Personnel schedule-change request',
            'A personnel member submitted a schedule-change request for review.',
            ['request_id' => $changeRequest->id],
        );

        return back()->with('success', 'Schedule-change request submitted for admin approval.');
    }

    private function personnel(Request $request): Personnel
    {
        $personnel = Personnel::query()->where('user_id', $request->user()->id)->first();
        abort_unless($personnel, 403, 'Personnel account context was not found.');

        return $personnel;
    }
}
