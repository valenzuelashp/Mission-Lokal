<?php

namespace App\Services;

use App\Models\Personnel;
use App\Models\PersonnelAttendance;
use App\Models\PersonnelSchedule;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

class PersonnelRosterService
{
    public function scheduleFor(Personnel $personnel, CarbonInterface|string $date): ?PersonnelSchedule
    {
        $date = $date instanceof CarbonInterface ? $date->toDateString() : $date;

        return $personnel->schedules()
            ->whereDate('effective_from', '<=', $date)
            ->where(function ($query) use ($date) {
                $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $date);
            })
            ->orderByDesc('effective_from')
            ->first();
    }

    public function currentDuty(Personnel $personnel, ?CarbonInterface $now = null): ?array
    {
        $now = ($now ?? now(config('app.timezone')))->copy()->setTimezone(config('app.timezone'));
        $window = $this->scheduledWindowNow($personnel, $now);
        if (! $window) {
            return null;
        }

        return [
            ...$window,
            'attendance' => PersonnelAttendance::query()
                ->where('personnel_id', $personnel->id)
                ->whereDate('shift_date', $window['shift_date'])
                ->first(),
        ];
    }

    public function scheduledWindowNow(Personnel $personnel, ?CarbonInterface $now = null): ?array
    {
        $now = ($now ?? now(config('app.timezone')))->copy()->setTimezone(config('app.timezone'));

        foreach ([$now->toDateString(), $now->copy()->subDay()->toDateString()] as $date) {
            $schedule = $this->scheduleFor($personnel, $date);
            if (! $schedule || ! in_array((int) Carbon::parse($date)->dayOfWeekIso, $schedule->days_of_week ?? [], true)) {
                continue;
            }

            $startsAt = Carbon::parse($date.' '.$schedule->starts_at, config('app.timezone'));
            $endsAt = Carbon::parse($date.' '.$schedule->ends_at, config('app.timezone'));
            if ($endsAt->lessThanOrEqualTo($startsAt)) {
                $endsAt->addDay();
            }

            if ($now->greaterThanOrEqualTo($startsAt) && $now->lessThan($endsAt)) {
                return ['schedule' => $schedule, 'shift_date' => $date];
            }
        }

        return null;
    }

    public function assertScheduleDoesNotOverlap(Personnel $personnel, string $effectiveFrom, ?string $excludeScheduleId = null): void
    {
        $query = $personnel->schedules()->whereDate('effective_from', '>=', $effectiveFrom);

        if ($excludeScheduleId) {
            $query->where('id', '!=', $excludeScheduleId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'effective_from' => 'This date conflicts with an existing scheduled assignment. Resolve the existing schedule first.',
            ]);
        }
    }

    public function applySchedule(
        Personnel $personnel,
        array $data,
        string $effectiveFrom,
        ?string $assignedBy,
    ): PersonnelSchedule {
        $previousSchedule = $personnel->schedules()
            ->whereDate('effective_from', '<', $effectiveFrom)
            ->where(function ($query) use ($effectiveFrom) {
                $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $effectiveFrom);
            })
            ->orderByDesc('effective_from')
            ->lockForUpdate()
            ->first();

        if ($previousSchedule && $personnel->missions()
            ->whereIn('missions.status', ['assigned', 'acknowledged', 'in_progress'])
            ->exists()) {
            throw ValidationException::withMessages([
                'effective_from' => 'Reassign or turn over active missions before changing this schedule.',
            ]);
        }

        $this->assertScheduleDoesNotOverlap($personnel, $effectiveFrom, $previousSchedule?->id);

        if ($previousSchedule) {
            $previousSchedule->update([
                'effective_until' => Carbon::parse($effectiveFrom)->subDay()->toDateString(),
            ]);
        }

        $schedule = $personnel->schedules()->create([
            ...$data,
            'effective_from' => $effectiveFrom,
            'effective_until' => null,
            'assigned_by' => $assignedBy,
        ]);

        return $schedule;
    }

    public function isOnDuty(Personnel $personnel, ?CarbonInterface $now = null): bool
    {
        $duty = $this->currentDuty($personnel, $now);
        $attendance = $duty['attendance'] ?? null;
        $personnel->loadMissing('user');

        return $personnel->is_active
            && (bool) $personnel->user?->is_active
            && $attendance !== null
            && $attendance->checked_in_at !== null
            && $attendance->checked_out_at === null;
    }

    public function openAttendance(Personnel $personnel, ?PersonnelSchedule $schedule = null): ?PersonnelAttendance
    {
        $personnel->loadMissing('user');
        if (! $personnel->is_active || ! $personnel->user?->is_active) {
            return null;
        }

        return $personnel->attendances()
            ->whereNotNull('checked_in_at')
            ->whereNull('checked_out_at')
            ->when($schedule, fn ($query) => $query->where('personnel_schedule_id', $schedule->id))
            ->orderByDesc('shift_date')
            ->first();
    }
}
