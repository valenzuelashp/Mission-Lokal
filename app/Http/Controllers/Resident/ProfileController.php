<?php

namespace App\Http\Controllers\Resident;

use App\Http\Controllers\Controller;
use App\Models\Concern;
use App\Models\ProfileEditRequest;
use App\Models\CivicXpEvent;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Carbon\Carbon;
use Inertia\Inertia;

class ProfileController extends Controller
{
    public function index()
    {
        $user = Auth::user();
        $user->load(['residentProfile', 'barangay']);

        $reportCount = Concern::where('reporter_id', $user->id)->count();

        $firstName = $user->first_name ?? '';
        $rawMiddle = trim($user->middle_name ?? '');
        $cleanMiddleName = (!empty($rawMiddle) && strtoupper($rawMiddle) !== 'N/A') ? $rawMiddle : '';
        $lastName = $user->last_name ?? '';
        $extension = $user->name_extension ?? '';

        $fullName = trim("{$firstName} " . ($cleanMiddleName !== '' ? "{$cleanMiddleName} " : "") . "{$lastName}" . (!empty($extension) ? " {$extension}" : ""));
        
        if (empty($fullName)) {
            $fullName = $user->account_id ?? 'Verified Resident';
        }

        $birthdayStr = '—';
        $birthdayData = $user->residentProfile->birthday ?? null;
        if (!empty($birthdayData)) {
            $birthdayStr = is_string($birthdayData) 
                ? date('Y-m-d', strtotime($birthdayData)) 
                : $birthdayData->format('Y-m-d');
        }

        $profile = $user->residentProfile;
        $addressStr = 'No address registered';
        if ($profile) {
            $parts = array_filter([
                $profile->house_street ?? null,
                $profile->barangay_name ?? null,
                $profile->city ?? null,
                $profile->province ?? null,
            ]);
            if (!empty($parts)) {
                $addressStr = implode(', ', $parts);
            }
        }

        $profileStatus = $profile?->verification_status;
        $profileStatusValue = $profileStatus instanceof \UnitEnum ? $profileStatus->value : ($profileStatus ?? 'unverified');
        if ($profileStatusValue === 'verified') {
            $profileStatusValue = 'approved';
        }

        $profileData = [
            'full_name'           => $fullName,
            'email'               => $user->email,
            'mobile'              => $user->mobile ?? '—',
            'address'             => $addressStr,
            'birthday'            => $birthdayStr,
            'verification_status' => $profileStatusValue,
            'digital_id_verification_token' => $profile?->digital_id_verification_token,
            'member_since'        => $user->created_at ? $user->created_at->format('F Y') : now()->format('F Y'),
            'report_count'        => $reportCount,
            'edit_status'         => $user->profile_edit_status ?? 'approved', 
            'is_minor'            => $user->isMinor(),
            'parent_name'         => $user->parent_name ?? '',
            'parent_contact'      => $user->parent_contact ?? '',
            'badges'              => $profile?->badges->map(fn ($badge) => [
                'id' => $badge->id,
                'name' => $badge->name,
                'threshold' => $badge->threshold,
                'earned_xp' => $badge->earned_xp,
                'earned_at' => $badge->earned_at?->format('M d, Y'),
                'certificate_url' => route('profile.civic-certificates.show', ['badgeId' => $badge->id]),
            ])->values()->all() ?? [],
        ];

        // Fetch the 10 most recent XP changes for the resident
        $xpHistory = CivicXpEvent::where('user_id', $user->id)
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get()
            ->map(function ($event) {
                return [
                    'id' => $event->id,
                    'action' => in_array($event->action, ['report_abuse', 'report_false_spam'], true)
                        ? 'False/Spam Report'
                        : ucwords(str_replace('_', ' ', $event->action)),
                    'points' => $event->points,
                    'date' => $event->created_at ? $event->created_at->format('M d, Y g:i A') : 'Unknown Date',
                    'is_positive' => $event->points > 0,
                ];
            });

        return Inertia::render('Resident/Profile/Index', [
            'profile' => $profileData,
            'xp_history' => $xpHistory,
        ]);
    }

    public function edit()
    {
        $user = Auth::user();
        
        if (($user->profile_edit_status ?? '') === 'pending_approval') {
            return redirect()->route('profile')->with('error', 'You have a modification request currently pending review.');
        }

        $user->load(['residentProfile']);
        $profile = $user->residentProfile;

        $birthdayStr = '';
        $birthdayData = $profile?->birthday;
        if (! empty($birthdayData)) {
            $birthdayStr = is_string($birthdayData)
                ? date('Y-m-d', strtotime($birthdayData))
                : $birthdayData->format('Y-m-d');
        }

        $profileData = [
            'first_name'    => $user->first_name ?? '',
            'middle_name'   => $user->middle_name ?? '',
            'last_name'     => $user->last_name ?? '',
            'name_extension'=> $user->name_extension ?? '',
            'email'         => $user->email ?? '',
            'mobile'        => $user->mobile ?? '',
            'birthday'      => $birthdayStr,
            'house_street'  => $profile?->house_street ?? '',
            'barangay_name' => $profile?->barangay_name ?? '',
            'city'          => $profile?->city ?? '',
            'province'      => $profile?->province ?? '',
            'is_minor'      => $user->isMinor(),
            'parent_name'   => $user->parent_name ?? '',
            'parent_contact'=> $user->parent_contact ?? '',
        ];

        return Inertia::render('Resident/Profile/Edit', [
            'profile' => $profileData
        ]);
    }

    public function civicCertificate(Request $request)
    {
        $user = $request->user()->loadMissing(['residentProfile.badges', 'barangay']);
        $badge = $user->residentProfile?->badges->last();

        abort_if(! $badge, 404);

        return $this->downloadCivicCertificate($user, $badge);
    }

    public function civicCertificateForBadge(Request $request, string $badgeId)
    {
        $user = $request->user()->loadMissing(['residentProfile.badges', 'barangay']);
        $badge = $user->residentProfile?->badges->firstWhere('id', $badgeId);

        abort_if(! $badge, 404);

        return $this->downloadCivicCertificate($user, $badge);
    }

    private function downloadCivicCertificate($user, $badge)
    {
        $pdf = Pdf::loadView('pdf.civic-certificate', [
            'residentName' => trim($user->first_name.' '.$user->last_name),
            'barangayName' => $user->barangay?->name ?? 'Barangay',
            'badgeName' => $badge->name,
            'civicXp' => $badge->earned_xp,
            'issuedAt' => $badge->earned_at->format('F j, Y'),
        ])->setPaper('a4', 'landscape');

        return $pdf->download('civic-recognition-'.$user->account_id.'.pdf');
    }

    public function update(Request $request)
    {
        $user = Auth::user();
        
        if (($user->profile_edit_status ?? '') === 'pending_approval') {
            return back()->with('error', 'Cannot submit parallel edits while your current request is pending administrative evaluation.');
        }

        $user->load(['barangay', 'residentProfile']);

        $minDate = Carbon::now()->subYears(12)->format('Y-m-d');

        $rules = [
            'first_name'    => 'required|string|max:255',
            'middle_name'   => 'nullable|string|max:255',
            'last_name'     => 'required|string|max:255',
            'name_extension'=> 'nullable|string|max:20',
            'birthday'      => ['required', 'date', 'before_or_equal:' . $minDate],
            'house_street'  => 'required|string|max:150',
            'barangay_name' => 'required|string|max:100',
            'city'          => 'required|string|max:100',
            'province'      => 'required|string|max:100',
            'email'         => ['required', 'email', 'max:255', 'not_regex:/@system\\.local$/i', 'unique:users,email,'.$user->id],
            'mobile'        => 'required|string|max:20',
        ];

        // Check if the NEW requested birthday makes them a minor, instead of their old birthday
        $isMinor = false;
        if ($request->filled('birthday')) {
            $isMinor = Carbon::parse($request->birthday)->age < 18;
        }

        if ($isMinor) {
            $rules['parent_name'] = 'required|string|max:255';
            $rules['parent_contact'] = 'required|string|max:20';
        }

        $validated = $request->validate($rules, [
            'birthday.before_or_equal' => 'You must be at least 12 years old.',
            'parent_name.required' => 'Parent/Guardian name is required since you are updating your age to a minor.',
            'parent_contact.required' => 'Parent/Guardian contact is required since you are updating your age to a minor.',
        ]);

        $profile = $user->residentProfile;
        $changes = [];

        if (trim($validated['first_name']) !== trim($user->first_name ?? '')) $changes['first_name'] = $validated['first_name'];
        if (trim($validated['middle_name'] ?? '') !== trim($user->middle_name ?? '')) $changes['middle_name'] = $validated['middle_name'];
        if (trim($validated['last_name']) !== trim($user->last_name ?? '')) $changes['last_name'] = $validated['last_name'];
        if (trim($validated['name_extension'] ?? '') !== trim($user->name_extension ?? '')) $changes['name_extension'] = $validated['name_extension'];
        if (trim($validated['email']) !== trim($user->email ?? '')) $changes['email'] = $validated['email'];
        if (trim($validated['mobile']) !== trim($user->mobile ?? '')) $changes['mobile'] = $validated['mobile'];

        if (trim($validated['birthday']) !== ($profile?->birthday ? $profile->birthday->format('Y-m-d') : '')) $changes['birthday'] = $validated['birthday'];
        if (trim($validated['house_street']) !== trim($profile?->house_street ?? '')) $changes['house_street'] = $validated['house_street'];
        if (trim($validated['barangay_name']) !== trim($profile?->barangay_name ?? '')) $changes['barangay_name'] = $validated['barangay_name'];
        if (trim($validated['city']) !== trim($profile?->city ?? '')) $changes['city'] = $validated['city'];
        if (trim($validated['province']) !== trim($profile?->province ?? '')) $changes['province'] = $validated['province'];

        if ($isMinor) {
            if (trim($validated['parent_name'] ?? '') !== trim($user->parent_name ?? '')) {
                $changes['parent_name'] = $validated['parent_name'];
            }
            if (trim($validated['parent_contact'] ?? '') !== trim($user->parent_contact ?? '')) {
                $changes['parent_contact'] = $validated['parent_contact'];
            }
        }

        if ($changes === []) {
            return back()->withErrors([
                'email' => 'No profile modifications were detected.',
            ])->withInput();
        }

        DB::transaction(function () use ($user, $changes) {
            ProfileEditRequest::create([
                'id' => Str::uuid()->toString(),
                'user_id' => $user->id,
                'requested_changes' => $changes,
                'status' => 'pending',
            ]);

            $user->update(['profile_edit_status' => 'pending_approval']);
         });

        return redirect()->route('profile')->with('success', 'Profile modification request submitted for admin review.');
    }
}