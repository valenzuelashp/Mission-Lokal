<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use App\Models\ResidentRegistration;
use App\Models\ResidentProfile;
use App\Enums\VerificationStatus;
use App\Mail\VerificationApproved;
use App\Mail\VerificationRejected;
use App\Models\Notification;
use App\Services\LocalIdentifier;
use Inertia\Inertia;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Carbon\Carbon;

class VerificationController extends Controller
{
    public function index(Request $request)
    {
        $barangayId = $request->user()->barangay_id;

        $registrations = ResidentRegistration::query()
            ->when($barangayId, fn ($query) => $query->where('barangay_id', $barangayId))
            ->orderBy('created_at', 'asc')
            ->get();

        $emails = $registrations->pluck('email')->filter()->all();
        $profilesByEmail = User::query()
            ->whereIn('email', $emails)
            ->with('residentProfile')
            ->get()
            ->keyBy(fn (User $user) => strtolower((string) $user->email));

        $queue = $registrations->map(function ($reg) use ($profilesByEmail) {
            $user = $profilesByEmail->get(strtolower((string) $reg->email));
            $status = $user?->residentProfile?->verification_status;
            $statusValue = $status instanceof VerificationStatus ? $status->value : ($status ?? 'pending');

            return [
                'id' => $reg->id,
                'account_id' => $user?->account_id ?? 'PENDING',
                'first_name' => $reg->first_name,
                'last_name' => $reg->last_name,
                'email' => $reg->email,
                'mobile' => $reg->mobile,
                'verification_status' => $statusValue,
                'created_at' => $reg->created_at ? $reg->created_at->toISOString() : null,
                'can_decide' => true,
            ];
        });

        $openEmails = $queue
            ->map(fn (array $row) => strtolower((string) ($row['email'] ?? '')))
            ->filter()
            ->all();
        $approvedUserIds = DB::table('audit_logs')
            ->where('action', 'APPROVE')
            ->where('entity_type', 'ResidentRegistration')
            ->pluck('entity_id')
            ->map(fn ($id) => (string) $id);

        $decided = User::query()
            ->where('role', 'resident')
            ->when($barangayId, fn ($query) => $query->where('barangay_id', $barangayId))
            ->whereHas('residentProfile', fn ($query) => $query->whereIn('verification_status', [
                VerificationStatus::Approved->value,
                VerificationStatus::Rejected->value,
            ]))
            ->with('residentProfile')
            ->orderByDesc('created_at')
            ->get()
            ->filter(function (User $user) use ($openEmails, $approvedUserIds) {
                if (in_array(strtolower((string) $user->email), $openEmails, true)) {
                    return false;
                }

                $status = $user->residentProfile?->verification_status;
                $statusValue = $status instanceof VerificationStatus ? $status->value : $status;

                return $statusValue === VerificationStatus::Rejected->value
                    || $approvedUserIds->contains((string) $user->id);
            })
            ->map(function (User $user) {
                $status = $user->residentProfile?->verification_status;
                $statusValue = $status instanceof VerificationStatus ? $status->value : $status;

                return [
                    'id' => $user->id,
                    'account_id' => $user->account_id ?? 'PENDING',
                    'first_name' => $user->first_name,
                    'last_name' => $user->last_name,
                    'email' => $user->email,
                    'mobile' => $user->mobile,
                    'verification_status' => $statusValue,
                    'created_at' => $user->created_at?->toISOString(),
                    'can_decide' => false,
                ];
            });

        $waiting = $queue
            ->filter(fn (array $row) => ! in_array($row['verification_status'], ['approved', 'rejected'], true))
            ->values();
        $alreadyDecided = $queue
            ->filter(fn (array $row) => in_array($row['verification_status'], ['approved', 'rejected'], true))
            ->map(fn (array $row) => [...$row, 'can_decide' => false]);

        return Inertia::render('Admin/Verifications/Index', [
            'queue' => $waiting,
            'decided' => $alreadyDecided->concat($decided)->values(),
        ]);
    }

    public function show(Request $request, string $id)
    {
        if (! ctype_digit($id)) {
            return $this->showDecidedResident($request, $id);
        }

        $registration = $this->registrationForAdmin($request, $id);
        $userAccount = User::where('email', $registration->email)->first();

        if ($userAccount?->residentProfile) {
            $current = $userAccount->residentProfile->verification_status;
            $currentValue = $current instanceof VerificationStatus ? $current->value : $current;
            if ($currentValue === VerificationStatus::Pending->value || $currentValue === 'pending') {
                $userAccount->residentProfile()->update([
                    'verification_status' => VerificationStatus::InProgress,
                ]);
            }
        }

        $parsedBirthday = Carbon::parse($registration->birthday)->format('Y-m-d');

        $residentData = [
            'id' => $registration->id,
            'account_id' => $userAccount->account_id ?? 'PENDING',
            'first_name' => $registration->first_name,
            'middle_name' => $registration->middle_name ?? '',
            'last_name' => $registration->last_name,
            'name_extension' => $registration->name_extension ?? '',
            'birthday' => $parsedBirthday,
            'house_street' => $registration->house_street,
            'barangay_name' => $registration->barangay_name,
            'city' => $registration->city,
            'province' => $registration->province,
            'email' => $registration->email,
            'mobile' => $registration->mobile,
            'parent_name' => $registration->parent_name,
            'parent_contact' => $registration->parent_contact,
            'is_minor' => Carbon::parse($registration->birthday)->age < 18,
            'guardian_consent_attested_at' => $registration->guardian_consent_attested_at,
            'resident_profile' => [
                'government_id_storage_key' => $registration->government_id_path,
            ],
        ];

        return Inertia::render('Admin/Verifications/Show', [
            'resident' => $residentData,
            'censusData' => null,
            'canDecide' => true,
        ]);
    }

    private function showDecidedResident(Request $request, string $id): \Inertia\Response
    {
        $user = User::query()
            ->whereKey($id)
            ->where('role', 'resident')
            ->when($request->user()->barangay_id, fn ($query) => $query->where('barangay_id', $request->user()->barangay_id))
            ->with('residentProfile')
            ->firstOrFail();

        $profile = $user->residentProfile;
        $status = $profile?->verification_status;
        $statusValue = $status instanceof VerificationStatus ? $status->value : $status;
        if (! in_array($statusValue, [VerificationStatus::Approved->value, VerificationStatus::Rejected->value], true)) {
            abort(404);
        }

        $birthday = $profile?->birthday;
        $address = trim((string) ($profile?->address ?? ''));

        return Inertia::render('Admin/Verifications/Show', [
            'resident' => [
                'id' => $user->id,
                'account_id' => $user->account_id ?? 'PENDING',
                'first_name' => $user->first_name,
                'middle_name' => $user->middle_name ?? '',
                'last_name' => $user->last_name,
                'name_extension' => $user->name_extension ?? '',
                'birthday' => $birthday ? Carbon::parse($birthday)->format('Y-m-d') : '',
                'house_street' => $profile?->house_street ?: $address,
                'barangay_name' => $profile?->barangay_name ?? '',
                'city' => $profile?->city ?? '',
                'province' => $profile?->province ?? '',
                'email' => $user->email,
                'mobile' => $user->mobile,
                'parent_name' => $user->parent_name,
                'parent_contact' => $user->parent_contact,
                'resident_profile' => [
                    'government_id_storage_key' => $profile?->government_id_storage_key,
                ],
            ],
            'censusData' => null,
            'canDecide' => false,
            'decision' => $statusValue,
            'rejectionReason' => $profile?->rejection_reason,
        ]);
    }

    public function approve(Request $request, string $id)
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $validated = $this->validatedResidentFields($request);
        $barangayId = $request->user()->barangay_id;
        $registration = $this->registrationForAdmin($request, $id);
        $isMinor = Carbon::parse($registration->birthday)->age < 18;
        if ($isMinor) {
            $request->validate([
                'guardian_consent_verified' => ['accepted'],
                'guardian_consent_verification_method' => ['required', 'in:phone_call,email,in_person'],
            ]);
        }
        $verificationEmail = $registration->email;

        DB::beginTransaction();
        try {
            $userAccount = User::where('email', $registration->email)->first();
            $accountId = $userAccount?->account_id ?? LocalIdentifier::next($request->user()->barangay, LocalIdentifier::RES);
            
            $cleanLastName = preg_replace('/[^a-zA-Z0-9]/', '', (string) $validated['last_name']);
            $readableLastName = ucfirst(strtolower($cleanLastName ?: 'Resident'));
            $shouldSetTemporaryPassword = ! $userAccount
                || ! $userAccount->password
                || $userAccount->usesLegacyResidentPassword();
            $rawPassword = $shouldSetTemporaryPassword
                ? $accountId.'!'.$readableLastName
                : null;

            $parentUserId = null;
            if (! empty($registration->parent_contact)) {
                $parentMatch = User::where('barangay_id', $barangayId ?? $registration->barangay_id)
                    ->where(function ($q) use ($registration) {
                        $q->where('mobile', $registration->parent_contact)
                            ->orWhere('email', $registration->parent_contact);
                    })->first();

                if ($parentMatch) {
                    $parentUserId = $parentMatch->id;
                }
            }

            $userAttributes = [
                'barangay_id' => $barangayId ?? $registration->barangay_id,
                'account_id' => $accountId,
                'role' => 'resident',
                'first_name' => $validated['first_name'],
                'middle_name' => $validated['middle_name'],
                'last_name' => $validated['last_name'],
                'name_extension' => $validated['name_extension'],
                'mobile' => $validated['mobile'],
                'email_verified_at' => null,
                'is_active' => filled($verificationEmail),
                'parent_name' => $registration->parent_name,
                'parent_contact' => $registration->parent_contact,
                'parent_user_id' => $parentUserId,
            ];
            if ($rawPassword !== null) {
                $userAttributes['password'] = $rawPassword;
                $userAttributes['must_change_password'] = true;
                $userAttributes['password_prompt_snoozed_on'] = null;
            }

            $user = User::updateOrCreate(['email' => $registration->email], $userAttributes);
            $user->forceFill([
                'active_session_token' => filled($verificationEmail) ? Str::random(64) : null,
                'session_locked_at' => null,
                'session_away_at' => null,
                'remember_token' => Str::random(60),
            ])->save();

            ResidentProfile::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'verification_status' => VerificationStatus::Approved,
                    'rejection_reason' => null,
                    'birthday' => Carbon::parse($validated['birthday'])->format('Y-m-d'),
                    'house_street' => $validated['house_street'],
                    'barangay_name' => $validated['barangay_name'],
                    'city' => $validated['city'],
                    'province' => $validated['province'],
                    'government_id_storage_key' => $registration->government_id_path,
                    'digital_id_code' => $accountId,
                    'guardian_consent_attested_at' => $isMinor ? $registration->guardian_consent_attested_at : null,
                    'guardian_consent_verified_at' => $isMinor ? now() : null,
                    'guardian_consent_verification_method' => $isMinor ? $request->guardian_consent_verification_method : null,
                ]
            );

            $registration->delete();

            DB::table('audit_logs')->insert([
                'barangay_id' => $barangayId ?? $user->barangay_id,
                'actor_id' => Auth::id(),
                'action' => 'APPROVE',
                'entity_type' => 'ResidentRegistration',
                'entity_id' => $user->id,
                'metadata' => json_encode([
                    'details' => 'Approved resident account registration for: '.$validated['first_name'].' '.$validated['last_name'],
                ]),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);

            Notification::create([
                'user_id' => $user->id,
                'channel' => 'in_app',
                'event_type' => 'verification_approved',
                'title' => 'Your account was approved',
                'body' => $rawPassword
                    ? 'Your registration was verified. Sign in with the emailed temporary password, verify your email with a code, and set a new password.'
                    : 'Your registration was verified. Use your existing password, then verify your email with a sign-in code.',
                'payload' => ['account_id' => $user->account_id],
                'is_read' => false,
                'sent_at' => now(),
            ]);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            return redirect()->back()->withErrors(['error' => 'Approval transaction failed: '.$e->getMessage()]);
        }

        if ($verificationEmail) {
            try {
                Mail::to($verificationEmail)->send(new VerificationApproved($user, $rawPassword));
            } catch (\Throwable $exception) {
                report($exception);

                return redirect()->route('admin.verifications.index')
                    ->with('error', 'Resident was approved, but the account email could not be sent. Verify mail delivery before asking the resident to sign in.');
            }
        }

        return redirect()->route('admin.verifications.index')
            ->with('success', $verificationEmail
                ? ($rawPassword
                    ? "Resident verified. Temporary credentials were emailed to {$verificationEmail}."
                    : "Resident verified. Their existing password was preserved; sign-in verification was emailed to {$verificationEmail}.")
                : 'Resident verified, but portal access remains disabled until a verified email is added.');
    }

    public function reject(Request $request, string $id)
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $registration = $this->registrationForAdmin($request, $id);

        $request->validate([
            'rejection_reason' => 'required|string|max:255',
        ]);

        $email = $registration->email;
        $firstName = $registration->first_name;
        $lastName = $registration->last_name;

        $userAccount = $this->userAccountForRegistration($registration);
        if ($userAccount) {
            $userAccount->residentProfile()->updateOrCreate(
                ['user_id' => $userAccount->id],
                [
                    'verification_status' => VerificationStatus::Rejected,
                    'rejection_reason' => $request->rejection_reason,
                    'birthday' => Carbon::parse($registration->birthday)->format('Y-m-d'),
                    'house_street' => $registration->house_street,
                    'barangay_name' => $registration->barangay_name,
                    'city' => $registration->city,
                    'province' => $registration->province,
                    'government_id_storage_key' => $registration->government_id_path,
                ]
            );
            Notification::create([
                'user_id' => $userAccount->id,
                'channel' => 'in_app',
                'event_type' => 'verification_rejected',
                'title' => 'Registration needs correction',
                'body' => 'Your resident registration was not approved. Reason: '.$request->rejection_reason,
                'payload' => ['account_id' => $userAccount->account_id],
                'is_read' => false,
                'sent_at' => now(),
            ]);
        }

        $registration->delete();

        DB::table('audit_logs')->insert([
            'barangay_id' => $request->user()->barangay_id,
            'actor_id' => Auth::id(),
            'action' => 'REJECT',
            'entity_type' => 'ResidentRegistration',
            'entity_id' => $id,
            'metadata' => json_encode([
                'details' => 'Rejected resident registration for: '.$firstName.' '.$lastName.' due to: '.$request->rejection_reason,
            ]),
            'ip_address' => $request->ip(),
            'created_at' => now(),
        ]);

        if ($email) {
            $recipient = $userAccount ?? new User(['email' => $email, 'first_name' => $firstName]);
            Mail::to($email)->send(new VerificationRejected($recipient, $request->rejection_reason));
        }

        return redirect()->route('admin.verifications.index')
            ->with('success', 'Registration rejected and applicant notified.');
    }

    public function viewRegistrationId(Request $request, string $registration)
    {
        $record = ResidentRegistration::query()->whereKey($registration)->firstOrFail();
        $this->authorizeBarangayRecord($request, $record->barangay_id);

        return $this->streamGovernmentId($record->government_id_path);
    }

    public function viewResidentId(Request $request, string $resident)
    {
        $user = User::query()->whereKey($resident)->where('role', 'resident')->firstOrFail();
        $this->authorizeBarangayRecord($request, $user->barangay_id);
        $profile = $user->residentProfile()->firstOrFail();

        return $this->streamGovernmentId($profile->government_id_storage_key);
    }

    private function authorizeBarangayRecord(Request $request, ?string $recordBarangayId): void
    {
        $adminBarangayId = $request->user()?->barangay_id;
        if ($adminBarangayId && $recordBarangayId !== $adminBarangayId) {
            abort(404);
        }
    }

    private function streamGovernmentId(?string $path)
    {
        if (! $path || str_contains($path, '..')) {
            abort(404);
        }

        $disk = Storage::disk('local');
        if (! $disk->exists($path)) {
            abort(404);
        }

        $fileContent = $disk->get($path);
        if (Str::endsWith($path, '.enc')) {
            $fileContent = Crypt::decrypt($fileContent);
        }

        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($fileContent);
        return response($fileContent, 200)
            ->header('Content-Type', $type)
            ->header('Content-Disposition', 'inline')
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Pragma', 'no-cache')
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('X-Frame-Options', 'DENY')
            ->header('Referrer-Policy', 'no-referrer');
    }

    private function registrationForAdmin(Request $request, string $id): ResidentRegistration
    {
        $query = ResidentRegistration::query()->whereKey($id);
        if ($request->user()->barangay_id) {
            $query->where('barangay_id', $request->user()->barangay_id);
        }

        return $query->firstOrFail();
    }

    private function validatedResidentFields(Request $request): array
    {
        return $request->validate([
            'first_name' => 'required|string|max:255',
            'middle_name' => 'nullable|string|max:255',
            'last_name' => 'required|string|max:255',
            'name_extension' => 'nullable|string|max:20',
            'birthday' => 'required|date',
            'house_street' => 'required|string',
            'barangay_name' => 'required|string',
            'city' => 'required|string',
            'province' => 'required|string',
            'mobile' => 'nullable|string',
        ]);
    }

    private function userAccountForRegistration(ResidentRegistration $registration): ?User
    {
        $email = strtolower(trim((string) $registration->email));
        if ($email !== '') {
            $byEmail = User::whereRaw('LOWER(TRIM(email)) = ?', [$email])->first();
            if ($byEmail) {
                return $byEmail;
            }
        }

        $firstName = strtolower(trim((string) $registration->first_name));
        $lastName = strtolower(trim((string) $registration->last_name));

        return User::where('role', 'resident')
            ->whereRaw('LOWER(TRIM(first_name)) = ?', [$firstName])
            ->whereRaw('LOWER(TRIM(last_name)) = ?', [$lastName])
            ->whereHas('residentProfile', function ($profileQuery) use ($registration) {
                $profileQuery->whereDate('birthday', Carbon::parse($registration->birthday)->toDateString());
            })
            ->first();
    }
}