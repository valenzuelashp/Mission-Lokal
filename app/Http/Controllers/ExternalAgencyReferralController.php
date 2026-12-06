<?php

namespace App\Http\Controllers;

use App\Enums\ExternalAgencyReferralStatus;
use App\Models\Mission;
use App\Models\MissionExternalReferral;
use App\Models\Personnel;
use App\Services\Missions\DepartmentMissionAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ExternalAgencyReferralController extends Controller
{
    public function store(Request $request, string $missionId): RedirectResponse
    {
        $mission = $this->missionForUpdate($request, $missionId);
        $validated = $request->validate([
            'agency_name' => ['required', 'string', 'max:120'],
            'external_reference' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:1000'],
            'assessment_reasons' => ['required', 'array', 'min:1', 'max:3'],
            'assessment_reasons.*' => [
                'required',
                'string',
                'distinct',
                Rule::in(['outside_assigned_scope', 'agency_authority', 'safety_escalation']),
            ],
            'external_need_confirmed' => ['required', 'accepted'],
        ]);

        DB::transaction(function () use ($mission, $request, $validated): void {
            $referral = $mission->externalAgencyReferrals()->create([
                'agency_name' => trim($validated['agency_name']),
                'external_reference' => filled($validated['external_reference'] ?? null)
                    ? trim($validated['external_reference'])
                    : null,
                'status' => ExternalAgencyReferralStatus::Pending,
                'assessment_reasons' => $validated['assessment_reasons'],
                'created_by' => $request->user()->id,
            ]);

            $referral->updates()->create([
                'user_id' => $request->user()->id,
                'status' => ExternalAgencyReferralStatus::Pending,
                'note' => filled($validated['note'] ?? null)
                    ? trim($validated['note'])
                    : 'Referral recorded; agency contact is pending.',
            ]);
        });

        return back()->with('success', 'External agency follow-up recorded.');
    }

    public function addUpdate(Request $request, string $missionId, string $referralId): RedirectResponse
    {
        $mission = $this->missionForUpdate($request, $missionId);
        $validated = $request->validate([
            'status' => ['required', Rule::enum(ExternalAgencyReferralStatus::class)],
            'note' => ['required', 'string', 'min:3', 'max:1000'],
            'contacted_at' => ['nullable', 'date', 'before_or_equal:now'],
        ]);

        DB::transaction(function () use ($mission, $request, $validated, $referralId): void {
            $referral = MissionExternalReferral::query()
                ->where('mission_id', $mission->id)
                ->lockForUpdate()
                ->findOrFail($referralId);
            $status = ExternalAgencyReferralStatus::from($validated['status']);
            $referral->update(['status' => $status]);
            $wasContactAttempted = $status !== ExternalAgencyReferralStatus::Pending;

            $referral->updates()->create([
                'user_id' => $request->user()->id,
                'status' => $status,
                'note' => trim($validated['note']),
                'contacted_at' => $validated['contacted_at'] ?? ($wasContactAttempted ? now() : null),
            ]);
        });

        return back()->with('success', 'External agency update recorded.');
    }

    private function missionForUpdate(Request $request, string $missionId): Mission
    {
        $user = $request->user();
        $mission = Mission::query()
            ->where('barangay_id', $user->barangay_id)
            ->findOrFail($missionId);
        $role = $user->role instanceof \BackedEnum ? $user->role->value : (string) $user->role;

        if ($role === 'admin') {
            abort_unless($user->canModifySystem(), 403);

            return $mission;
        }

        abort_unless($role === 'personnel', 403);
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
            'Only assigned personnel may update external agency follow-up.',
        );

        return $mission;
    }
}
