<?php

namespace App\Http\Controllers;

use App\Models\Mission;
use App\Models\MissionChecklistItem;
use App\Models\Personnel;
use App\Services\Missions\DepartmentMissionAccess;
use App\Services\Missions\MissionLifecycleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MissionChecklistController extends Controller
{
    public function storePolicyItem(Request $request, string $missionId): RedirectResponse
    {
        $user = $request->user();
        $mission = Mission::query()
            ->where('barangay_id', $user->barangay_id)
            ->findOrFail($missionId);
        $role = $user->role instanceof \BackedEnum ? $user->role->value : (string) $user->role;

        if ($role === 'admin') {
            abort_unless($user->canModifySystem(), 403);
        } elseif ($role === 'personnel') {
            $personnel = Personnel::query()->where('user_id', $user->id)->first()
                ?? Personnel::query()->find($user->id);
            abort_unless($personnel, 403, 'Unauthorized personnel account context.');

            app(DepartmentMissionAccess::class)->assertCanView($personnel, $mission);
            abort_unless(
                DB::table('mission_personnel')
                    ->where('mission_id', $mission->id)
                    ->where('personnel_id', $personnel->id)
                    ->exists(),
                403,
                'Only assigned personnel may add a mission checklist action.',
            );
        } else {
            abort(403);
        }

        $validated = $request->validate([
            'description' => ['required', 'string', 'min:3', 'max:500'],
            'policy_reference' => ['nullable', 'string', 'max:160'],
        ]);

        $status = $mission->status instanceof \BackedEnum
            ? $mission->status->value
            : (string) $mission->status;
        abort_unless(
            in_array($status, ['assigned', 'acknowledged', 'in_progress'], true)
                && ! $mission->review_hold_at
                && ! $mission->proof()->exists(),
            409,
            'Checklist actions cannot be changed while this mission is paused or complete.',
        );

        $mission->loadMissing('concern');
        app(MissionLifecycleService::class)->ensureChecklist($mission, $mission->concern);

        DB::transaction(function () use ($mission, $user, $validated): void {
            $lockedMission = Mission::query()->lockForUpdate()->findOrFail($mission->id);
            $status = $lockedMission->status instanceof \BackedEnum
                ? $lockedMission->status->value
                : (string) $lockedMission->status;

            abort_unless(
                in_array($status, ['assigned', 'acknowledged', 'in_progress'], true)
                    && ! $lockedMission->review_hold_at
                    && ! $lockedMission->proof()->exists(),
                409,
                'Checklist actions cannot be changed while this mission is paused or complete.',
            );

            $lastStepOrder = (int) $lockedMission->checklistItems()->max('step_order');
            abort_unless($lastStepOrder < 65535, 422, 'This mission has reached the maximum number of checklist actions.');

            MissionChecklistItem::query()->create([
                'mission_id' => $lockedMission->id,
                'step_order' => $lastStepOrder + 1,
                'description' => trim($validated['description']),
                'source' => 'barangay_policy',
                'policy_reference' => filled($validated['policy_reference'] ?? null)
                    ? trim($validated['policy_reference'])
                    : null,
                'created_by' => $user->id,
            ]);
        });

        return back()->with('success', 'Barangay policy action added to the mission checklist.');
    }
}
