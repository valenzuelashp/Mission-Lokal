<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\ResidentTemporaryPassword;
use App\Models\User;
use App\Models\ResidentProfile;
use App\Models\Notification;
use App\Services\LocalIdentifier;
use App\Services\ResidentReportWarningService;
use App\Services\GovernmentIdStorage;
use App\Support\MapHelpers;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Enums\VerificationStatus;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class ResidentController extends Controller
{
    public function civicRecognition(Request $request): Response
    {
        $validated = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
        ]);
        $barangayId = $request->user()->barangay_id;
        $currentMonth = now()->format('Y-m');
        $month = $validated['month'] ?? $currentMonth;
        abort_if($month > $currentMonth, 404);

        $firstEventAt = DB::table('civic_xp_events')
            ->where('barangay_id', $barangayId)
            ->min('created_at');
        $firstBadgeAt = DB::table('resident_badges')
            ->join('users', 'resident_badges.user_id', '=', 'users.id')
            ->where('users.barangay_id', $barangayId)
            ->min('resident_badges.earned_at');
        $firstSnapshotMonth = DB::table('civic_xp_monthly_rankings')
            ->where('barangay_id', $barangayId)
            ->min('month');
        $recordDates = array_values(array_filter([
            $firstEventAt,
            $firstBadgeAt,
            $firstSnapshotMonth ? $firstSnapshotMonth.'-01' : null,
        ]));
        $minimumSelectableMonth = now()->startOfMonth()->subMonths(11);
        $firstMonth = $recordDates === []
            ? $minimumSelectableMonth
            : Carbon::parse(min($recordDates))->startOfMonth();
        if ($firstMonth->greaterThan($minimumSelectableMonth)) {
            $firstMonth = $minimumSelectableMonth;
        }
        $months = [];
        for ($cursor = $firstMonth->copy(); $cursor <= now()->startOfMonth(); $cursor->addMonth()) {
            $months[] = [
                'value' => $cursor->format('Y-m'),
                'label' => $cursor->format('F Y'),
            ];
        }

        $ranking = app(\App\Services\CivicXpMonthlyRanking::class)
            ->recordsForBarangay($barangayId, $month);

        return Inertia::render('Admin/CivicRecognition/Index', [
            'residents' => $ranking['records'],
            'month' => $month,
            'months' => $months,
            'ranking_source' => $ranking['source'],
            'ranking_has_activity' => $ranking['has_activity'],
        ]);
    }

    public function civicCertificate(Request $request, string $userId)
    {
        $validated = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'badge_id' => ['required', 'uuid'],
        ]);
        abort_if($validated['month'] > now()->format('Y-m'), 404);

        $resident = User::query()
            ->where('barangay_id', $request->user()->barangay_id)
            ->where('role', 'resident')
            ->whereHas('residentProfile', fn ($query) => $query->where('verification_status', 'approved'))
            ->with(['residentProfile.badges', 'barangay'])
            ->findOrFail($userId);
        $badge = $resident->residentProfile?->badges
            ->first(fn ($item) => $item->id === $validated['badge_id']);
        abort_if(! $badge || $badge->earned_at?->format('Y-m') !== $validated['month'], 404);

        $pdf = Pdf::loadView('pdf.civic-certificate', [
            'residentName' => trim($resident->first_name.' '.$resident->last_name),
            'barangayName' => $resident->barangay?->name ?? 'Barangay',
            'badgeName' => $badge->name,
            'civicXp' => $badge->earned_xp,
            'issuedAt' => $badge->earned_at->format('F j, Y'),
        ])->setPaper('a4', 'landscape');

        return $pdf->download('civic-recognition-'.$resident->account_id.'.pdf');
    }

    public function index(Request $request): Response
    {
        $barangayId = $request->user()->barangay_id;
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'filter' => ['nullable', 'in:all,approved,in_progress,pending,rejected,unverified'],
            'sort' => ['nullable', 'in:civic_xp,name,joined'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);

        $search = trim((string) ($validated['search'] ?? ''));
        $filter = $validated['filter'] ?? 'all';
        $sort = $validated['sort'] ?? 'civic_xp';
        $perPage = (int) ($validated['per_page'] ?? 25);

        $query = User::where('barangay_id', $barangayId)
            ->where('role', 'resident')
            ->with(['residentProfile.badges'])
            ->withCount('concerns');

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                  ->orWhere('last_name', 'like', "%{$search}%")
                  ->orWhere('account_id', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($filter !== 'all') {
            $query->whereHas('residentProfile', function ($q) use ($filter) {
                $q->where('verification_status', $filter);
            });
        }

        if ($sort === 'name') {
            $query->orderBy('last_name')->orderBy('first_name')->orderBy('id');
        } elseif ($sort === 'joined') {
            $query->orderByDesc('created_at')->orderBy('id');
        } else {
            $query->leftJoin('resident_profiles', 'resident_profiles.user_id', '=', 'users.id')
                ->select('users.*')
                ->orderByDesc('resident_profiles.civic_xp')
                ->orderByDesc('users.created_at')
                ->orderBy('users.id');
        }

        $residentPage = $query->paginate($perPage)->withQueryString();

        $residents = $residentPage->getCollection()->map(function ($user) {
            $profileStatus = $user->residentProfile?->verification_status;
            $status = $profileStatus?->value ?? $profileStatus ?? 'unverified';
            if ($status === 'verified') {
                $status = 'approved';
            }

            $middleName = trim($user->middle_name ?? '');
            $hasMiddle = !empty($middleName) && strtoupper($middleName) !== 'N/A';
            
            $fullName = trim(
                $user->first_name . ' ' . 
                ($hasMiddle ? $middleName . ' ' : '') . 
                $user->last_name . 
                ($user->name_extension ? ' ' . $user->name_extension : '')
            );

            return [
                'id' => $user->id,
                'account_id' => $user->account_id,
                'full_name' => $fullName,
                'profile_photo_url' => $user->profilePhotoUrl(),
                'email' => $user->email ?? '—',
                'mobile' => $user->mobile ?? '—',
                'address' => $user->residentProfile?->address ?? $user->address ?? 'No address listed',
                'verification_status' => $status,
                'civic_xp' => (int)($user->residentProfile?->civic_xp ?? 0),
                'badge_count' => (int)($user->residentProfile?->badges->count() ?? 0),
                'reports_count' => (int)($user->concerns_count ?? 0),
                'joined_at' => $user->created_at ? $user->created_at->format('M d, Y') : 'Unknown',
            ];
        });

        $countBase = User::query()
            ->where('barangay_id', $barangayId)
            ->where('role', 'resident');

        if ($search) {
            $countBase->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('account_id', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $countFor = function (string $status) use ($countBase) {
            $countQuery = (clone $countBase);
            if ($status === 'all') {
                return $countQuery->count();
            }
            return $countQuery->whereHas('residentProfile', fn ($q) => $q->where('verification_status', $status))->count();
        };

        $counts = [
            'all' => $countFor('all'),
            'approved' => $countFor('approved'),
            'in_progress' => $countFor('in_progress'),
            'pending' => $countFor('pending'),
            'rejected' => $countFor('rejected'),
            'unverified' => $countFor('unverified'),
        ];

        return Inertia::render('Admin/Residents/Index', [
            'residents' => $residents->values(),
            'counts' => $counts,
            'pagination' => [
                'current_page' => $residentPage->currentPage(),
                'last_page' => max(1, $residentPage->lastPage()),
                'per_page' => $residentPage->perPage(),
                'total' => $residentPage->total(),
            ],
            'filters' => [
                'search' => $search,
                'filter' => $filter,
                'sort' => $sort,
                'per_page' => $perPage,
            ],
        ]);
    }

    public function store(Request $request)
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $request->validate([
            'first_name' => 'required|string|max:255',
            'middle_name' => 'nullable|string|max:255',
            'last_name' => 'required|string|max:255',
            'name_extension' => 'nullable|string|max:20',
            'house_street' => 'required|string|max:255',
            'barangay_name' => 'required|string|max:255',
            'city' => 'required|string|max:255',
            'province' => 'required|string|max:255',
            'birthday' => 'required|date',
            'mobile' => 'nullable|string|max:20',
            'email' => ['nullable', 'email', 'max:255', 'not_regex:/@system\\.local$/i', 'unique:users,email'],
            'government_id' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:2048',
            'parent_name' => 'nullable|string|max:255',
            'parent_contact' => 'nullable|string|max:20',
        ]);

        $barangay = $request->user()->barangay;
        $barangayId = $barangay?->id;
        $accountId = LocalIdentifier::next($barangay, LocalIdentifier::RES);
        $formattedBirthday = Carbon::parse($request->birthday)->format('Y-m-d');
        $isMinor = Carbon::parse($formattedBirthday)->age < 18;

        $email = $request->email ? strtolower(trim($request->email)) : null;

        $idPath = null;
        if ($request->hasFile('government_id')) {
            $idPath = app(GovernmentIdStorage::class)->storeEncrypted($request->file('government_id'));
        }

        $cleanLastName = preg_replace('/[^a-zA-Z0-9]/', '', (string) $request->last_name);
        $readableLastName = ucfirst(strtolower($cleanLastName ?: 'Resident'));
        $rawPassword = $accountId.'!'.$readableLastName;

        $rawMiddle = trim($request->middle_name ?? '');
        $cleanMiddle = (!empty($rawMiddle) && strtoupper($rawMiddle) !== 'N/A') ? mb_strtoupper($rawMiddle, 'UTF-8') : null;

        DB::beginTransaction();
        try {
            $user = User::create([
                'barangay_id' => $barangayId,
                'account_id' => $accountId,
                'role' => 'resident',
                'first_name' => mb_strtoupper(trim($request->first_name), 'UTF-8'),
                'middle_name' => $cleanMiddle,
                'last_name' => mb_strtoupper(trim($request->last_name), 'UTF-8'),
                'name_extension' => $request->name_extension ? mb_strtoupper(trim($request->name_extension), 'UTF-8') : null,
                'email' => $email,
                'mobile' => $request->mobile ?: null,
                'password' => $rawPassword,
                'is_active' => filled($email),
                'must_change_password' => true,
                'parent_name' => $isMinor ? mb_strtoupper(trim($request->parent_name), 'UTF-8') : null,        
                'parent_contact' => $isMinor ? $request->parent_contact : null,   
            ]);
            $user->forceFill([
                'active_session_token' => filled($email) ? Str::random(64) : null,
            ])->save();

            $user->residentProfile()->create([
                'verification_status' => VerificationStatus::Approved,
                'birthday' => $formattedBirthday,
                'house_street' => mb_strtoupper(trim($request->house_street), 'UTF-8'),
                'barangay_name' => mb_strtoupper(trim($request->barangay_name), 'UTF-8'),
                'city' => mb_strtoupper(trim($request->city), 'UTF-8'),
                'province' => mb_strtoupper(trim($request->province), 'UTF-8'),
                'address' => trim("{$request->house_street}, {$request->barangay_name}, {$request->city}, {$request->province}"),
                'government_id_storage_key' => $idPath,
                'digital_id_code' => $accountId,
            ]);

            DB::table('audit_logs')->insert([
                'barangay_id' => $barangayId,
                'actor_id' => Auth::id(),
                'action' => 'CREATE_IN_PERSON',
                'entity_type' => 'Resident',
                'entity_id' => $user->id,
                'metadata' => json_encode(['details' => 'Admin registered walk-in resident in-person: ' . $request->first_name . ' ' . $request->last_name]),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->withErrors(['error' => 'Failed to register resident in-person: ' . $e->getMessage()]);
        }

        if ($email) {
            Mail::to($email)->send(new ResidentTemporaryPassword($user, $rawPassword));
        }

        $hasMiddleClean = !empty($cleanMiddle);
        $formattedFullName = trim($user->first_name . ' ' . ($hasMiddleClean ? $cleanMiddle . ' ' : '') . $user->last_name . ($user->name_extension ? ' ' . $user->name_extension : ''));

        return redirect()->back()->with([
            'success' => $email
                ? "Resident registered. Temporary credentials were emailed to {$email}; email verification and a password change are required before portal access."
                : 'Resident record created without portal access because no verified email is available.',
            'new_credentials' => [
                'account_id' => $accountId,
                'name' => $formattedFullName,
                'username' => $email ?: 'No verified email — sign-in disabled',
                'has_email' => filled($email),
            ],
        ]);
    }

    public function importCsv(Request $request): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $request->validate([
            'file' => 'required|file|mimes:csv,txt|max:2048',
        ]);

        $barangayId = $request->user()->barangay_id;
        $file = $request->file('file');
        $path = $file->getRealPath() ?: $file->getPathname();

        DB::beginTransaction();
        try {
            $importedCount = 0;
            $handle = fopen($path, 'rb');
            if (! $handle) {
                throw new \RuntimeException('Could not open resident CSV upload.');
            }
            fgetcsv($handle);
            while (($row = fgetcsv($handle)) !== false) {
                if ($importedCount >= 1000) {
                    throw ValidationException::withMessages([
                        'file' => 'CSV imports are limited to 1,000 resident records per upload.',
                    ]);
                }
                if (count($row) < 10) continue;
                if (count($row) < 11) continue;

                $accountId = LocalIdentifier::next($request->user()->barangay, LocalIdentifier::RES);
                
                $firstName = trim($row[0]);
                $rawMiddle = trim($row[1] ?? '');
                $middleName = (!empty($rawMiddle) && strtoupper($rawMiddle) !== 'N/A') ? $rawMiddle : null;
                $lastName = trim($row[2]);
                $nameExt = trim($row[3] ?? '');
                $houseStreet = trim($row[6]);
                $barangayName = trim($row[7]);
                $city = trim($row[8]);
                $province = trim($row[9]);
                $bday = Carbon::parse(trim($row[10]))->format('Y-m-d');
                $mobile = !empty(trim($row[11] ?? '')) ? trim($row[11]) : null;

                $newUser = User::create([
                    'barangay_id' => $barangayId,
                    'account_id' => $accountId,
                    'role' => 'resident',
                    'first_name' => $firstName,
                    'middle_name' => $middleName,
                    'last_name' => $lastName,
                    'name_extension' => $nameExt,
                    'email' => null,
                    'mobile' => $mobile,
                    'password' => $accountId . '!' . ucfirst(strtolower($lastName)),
                    'is_active' => false,
                    'must_change_password' => true,
                ]);

                $newUser->residentProfile()->create([
                    'verification_status' => VerificationStatus::Approved,
                    'birthday' => $bday,
                    'house_street' => $houseStreet,
                    'barangay_name' => $barangayName,
                    'city' => $city,
                    'province' => $province,
                    'address' => trim("{$houseStreet}, {$barangayName}, {$city}, {$province}"),
                    'digital_id_code' => $accountId,
                ]);

                $importedCount++;
            }
            fclose($handle);

            DB::table('audit_logs')->insert([
                'barangay_id' => $barangayId,
                'actor_id' => Auth::id(),
                'action' => 'IMPORT',
                'entity_type' => 'ResidentBatch',
                'entity_id' => 'CSV-IMPORT',
                'metadata' => json_encode(['details' => "Batch imported {$importedCount} resident records via CSV upload."]),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);

            DB::commit();
            return redirect()->back()->with('success', 'CSV residents batch imported successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->withErrors(['file' => 'Failed to parse CSV file format. Check structure alignment: ' . $e->getMessage()]);
        }
    }

    public function show(Request $request, string $id): Response
    {
        $barangayId = $request->user()->barangay_id;

        $user = User::where('barangay_id', $barangayId)
            ->where('role', 'resident')
            ->with(['residentProfile', 'concerns' => function($q) {
                $q->latest()->limit(5);
            }])
            ->withCount('concerns')
            ->findOrFail($id);

        $coords = \App\Models\Concern::selectRaw('ST_Y(location) as lat, ST_X(location) as lng')
            ->where('reporter_id', $user->id)
            ->latest('created_at')
            ->first();
        $mapCoordinates = MapHelpers::normalizeLatLng($coords?->lat, $coords?->lng);

        $profileStatus = $user->residentProfile?->verification_status;
        $profile = $user->residentProfile;

        $birthday = $profile?->birthday ? Carbon::parse($profile->birthday) : null;
        $ageYears = $birthday ? $birthday->age : null;

        $middleName = trim($user->middle_name ?? '');
        $hasMiddle = !empty($middleName) && strtoupper($middleName) !== 'N/A';

        $fullName = trim(
            $user->first_name . ' ' . 
            ($hasMiddle ? $middleName . ' ' : '') . 
            $user->last_name . 
            ($user->name_extension ? ' ' . $user->name_extension : '')
        );

        $profileDetail = [
            'id' => $user->id,
            'account_id' => $user->account_id,
            'full_name' => $fullName,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'middle_name' => $hasMiddle ? $middleName : '',
            'email' => $user->email ?? '—',
            'mobile' => $user->mobile ?? '—',
            'parent_name' => $user->parent_name ?? null,       
            'parent_contact' => $user->parent_contact ?? null, 
            'address' => $profile?->address ?? $user->address ?? 'No physical address listed',
            'zip_code' => $user->zip_code ?? null,
            'verification_status' => $profileStatus?->value ?? $profileStatus ?? 'unverified',
            'national_id_masked' => $user->id_number ? mask_string($user->id_number) : '—',
            'citizenship_status' => $user->citizenship_status ?? 'Filipino',
            'birthday' => $birthday ? $birthday->format('M d, Y') : '—',
            'age_years' => $ageYears,
            'civic_xp' => (int)($profile?->civic_xp ?? 0),
            'possible_spam_warnings_this_month' => app(ResidentReportWarningService::class)
                ->countForCurrentMonth($user->id),
            'suspended_at' => $user->suspended_at?->format('M d, Y g:i A'),
            'suspension_reason' => $user->suspension_reason,
            'badge_count' => (int)($user->badge_count ?? 0),
            'reports_count' => (int)($user->concerns_count ?? 0),
            'map_lat' => $mapCoordinates['lat'],
            'map_lng' => $mapCoordinates['lng'],
            'emergency_contact' => $user->emergency_contact ? json_decode($user->emergency_contact, true) : null,
            'activities' => $user->concerns->map(function ($concern) {
                return [
                    'id' => $concern->id,
                    'title' => $concern->title,
                    'status' => $concern->status->value ?? $concern->status,
                    'created_at' => $concern->created_at ? $concern->created_at->format('M d, Y') : 'Just now',
                ];
            })->toArray(),
            'government_id_url' => $profile?->government_id_storage_key
                ? '/admin/view-id/resident/'.rawurlencode((string) $user->id)
                : null,
            'government_id_label' => $user->governmentIdFileLabel(),
            'government_id_is_pdf' => (bool) preg_match('/\.pdf(\.enc)?$/i', (string) ($profile?->government_id_storage_key ?? '')),
        ];

        return Inertia::render('Admin/Residents/Show', [
            'resident' => $profileDetail,
        ]);
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $barangayId = $request->user()->barangay_id;
        $user = User::where('barangay_id', $barangayId)->where('role', 'resident')->findOrFail($id);

        $request->validate([
            'first_name' => 'required|string|max:255',
            'middle_name' => 'nullable|string|max:255',
            'last_name' => 'required|string|max:255',
            'email' => ['nullable', 'email', 'max:255', 'not_regex:/@system\\.local$/i', 'unique:users,email,'.$user->id],
            'mobile' => 'nullable|string|max:20',
        ]);

        $rawMiddle = trim($request->middle_name ?? '');
        $cleanMiddle = (!empty($rawMiddle) && strtoupper($rawMiddle) !== 'N/A') ? mb_strtoupper($rawMiddle, 'UTF-8') : null;

        $newEmail = $request->email ? strtolower(trim($request->email)) : null;
        $oldEmail = strtolower(trim((string) $user->email));
        $isAddingContact = $newEmail && (! $oldEmail || str_ends_with($oldEmail, '@system.local'));
        $emailChanged = $oldEmail !== strtolower(trim((string) $newEmail));
        $userUpdates = [
            'first_name' => mb_strtoupper(trim($request->first_name), 'UTF-8'),
            'middle_name' => $cleanMiddle,
            'last_name' => mb_strtoupper(trim($request->last_name), 'UTF-8'),
            'email' => $newEmail,
            'mobile' => $request->mobile,
        ];
        $securityUpdates = [];
        $temporaryPassword = null;

        if ($emailChanged) {
            $securityUpdates['email_verified_at'] = null;
            $securityUpdates['active_session_token'] = $newEmail ? Str::random(64) : null;
            $securityUpdates['session_locked_at'] = null;
            $securityUpdates['session_away_at'] = null;
            $securityUpdates['remember_token'] = Str::random(60);

            if (! $newEmail) {
                $userUpdates['is_active'] = false;
                $userUpdates['must_change_password'] = true;
            } elseif ($isAddingContact || ! $user->is_active) {
                $userUpdates['is_active'] = true;
                $userUpdates['must_change_password'] = true;
                $userUpdates['password_prompt_snoozed_on'] = null;
                $wasLegacyPassword = $user->usesLegacyResidentPassword();
                if (! $user->password || $wasLegacyPassword) {
                    $lastName = preg_replace('/[^a-zA-Z0-9]/', '', (string) $request->last_name);
                    $temporaryPassword = $user->account_id.'!'.ucfirst(strtolower($lastName ?: 'Resident'));
                    $userUpdates['password'] = $temporaryPassword;
                }
            }
        }

        $user->update($userUpdates);
        if ($securityUpdates !== []) {
            $user->forceFill($securityUpdates)->save();
        }

        DB::table('audit_logs')->insert([
            'barangay_id' => $barangayId,
            'actor_id' => Auth::id(),
            'action' => 'UPDATE',
            'entity_type' => 'Resident',
            'entity_id' => $user->id,
            'metadata' => json_encode(['details' => 'Updated core profile properties for resident account: ' . $user->account_id]),
            'ip_address' => $request->ip(),
            'created_at' => now(),
        ]);

        if ($newEmail && $temporaryPassword) {
            Mail::to($newEmail)->send(new ResidentTemporaryPassword($user, $temporaryPassword));
        }

        return redirect()->back()->with('success', $newEmail && $emailChanged
            ? 'Resident information updated. The new email must be verified by one-time code before portal access.'
            : 'Resident information updated successfully.');
    }

    public function suspend(Request $request, string $id): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:1000', 'regex:/\S/'],
        ]);
        $barangayId = $request->user()->barangay_id;
        $result = DB::transaction(function () use ($id, $barangayId, $validated, $request) {
            $user = User::query()
                ->where('barangay_id', $barangayId)
                ->where('role', 'resident')
                ->lockForUpdate()
                ->findOrFail($id);

            if ($user->isSuspended()) {
                return 'already_suspended';
            }

            $profile = ResidentProfile::query()
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $profile->civic_xp > 25) {
                return 'xp_above_threshold';
            }

            $user->forceFill([
                'suspended_at' => now(),
                'suspension_reason' => $validated['reason'],
                'suspended_by' => Auth::id(),
                'active_session_token' => null,
                'session_locked_at' => null,
                'session_away_at' => null,
                'remember_token' => Str::random(60),
            ])->save();

            DB::table('audit_logs')->insert([
                'barangay_id' => $barangayId,
                'actor_id' => Auth::id(),
                'action' => 'SUSPEND_RESIDENT',
                'entity_type' => 'Resident',
                'entity_id' => $user->id,
                'metadata' => json_encode([
                    'details' => 'Suspended resident account: '.$user->account_id,
                    'reason' => $validated['reason'],
                    'civic_xp' => (int) $profile->civic_xp,
                ]),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);
            Notification::create([
                'user_id' => $user->id,
                'channel' => 'in_app',
                'event_type' => 'resident_account_suspended',
                'title' => 'Resident account suspended',
                'body' => 'Your account was suspended. Reason: '.$validated['reason'],
                'is_read' => false,
                'sent_at' => now(),
            ]);

            return 'suspended';
        });

        if ($result === 'xp_above_threshold') {
            return back()->withErrors(['suspension' => 'A resident can only be suspended when Civic XP is 25 or lower.']);
        }

        if ($result === 'already_suspended') {
            return back()->with('error', 'This resident account is already suspended.');
        }

        return back()->with('success', 'Resident account suspended. Existing sessions have been revoked.');
    }

    public function reinstate(Request $request, string $id): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000', 'regex:/\S/'],
        ]);
        $barangayId = $request->user()->barangay_id;

        $result = DB::transaction(function () use ($id, $barangayId, $validated, $request) {
            $user = User::query()
                ->where('barangay_id', $barangayId)
                ->where('role', 'resident')
                ->lockForUpdate()
                ->findOrFail($id);

            if (! $user->isSuspended()) {
                return 'not_suspended';
            }

            $user->forceFill([
                'suspended_at' => null,
                'suspension_reason' => null,
                'suspended_by' => null,
                'active_session_token' => null,
                'session_locked_at' => null,
                'session_away_at' => null,
                'remember_token' => Str::random(60),
            ])->save();

            DB::table('audit_logs')->insert([
                'barangay_id' => $barangayId,
                'actor_id' => Auth::id(),
                'action' => 'REINSTATE_RESIDENT',
                'entity_type' => 'Resident',
                'entity_id' => $user->id,
                'metadata' => json_encode([
                    'details' => 'Reinstated resident account: '.$user->account_id,
                    'reason' => $validated['reason'],
                ]),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);
            Notification::create([
                'user_id' => $user->id,
                'channel' => 'in_app',
                'event_type' => 'resident_account_reinstated',
                'title' => 'Resident account reinstated',
                'body' => 'Your account has been reinstated. You can sign in again.',
                'is_read' => false,
                'sent_at' => now(),
            ]);

            return 'reinstated';
        });

        if ($result === 'not_suspended') {
            return back()->with('error', 'This resident account is not suspended.');
        }

        return back()->with('success', 'Resident account reinstated. They can sign in again.');
    }

    public function message(Request $request, string $id): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $barangayId = $request->user()->barangay_id;
        $user = User::where('barangay_id', $barangayId)->where('role', 'resident')->findOrFail($id);

        $request->validate([
            'message' => 'required|string|max:1000',
        ]);

        Notification::create([
            'id' => Str::uuid()->toString(),
            'user_id' => $user->id,
            'channel' => 'in_app',
            'event_type' => 'admin_message',
            'title' => 'Message from Barangay Admin',
            'body' => $request->message,
            'is_read' => false,
            'sent_at' => now(),
        ]);

        DB::table('audit_logs')->insert([
            'barangay_id' => $barangayId,
            'actor_id' => Auth::id(),
            'action' => 'MESSAGE',
            'entity_type' => 'Resident',
            'entity_id' => $user->id,
            'metadata' => json_encode(['details' => 'Sent direct command center communication message to resident ID: ' . $user->account_id]),
            'ip_address' => $request->ip(),
            'created_at' => now(),
        ]);

        return redirect()->back()->with('success', 'Message successfully sent to resident.');
    }
}

if (!function_exists('mask_string')) {
    function mask_string($string) {
        return (strlen($string) > 4) ? str_repeat('*', strlen($string) - 4) . substr($string, -4) : $string;
    }
}