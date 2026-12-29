<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Enums\PersonnelRole;
use App\Enums\PersonnelShift;
use App\Models\Department;
use App\Models\Personnel;
use App\Models\User;
use App\Models\Notification;
use App\Services\LocalIdentifier;
use App\Services\PersonnelRosterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Http\RedirectResponse;

class PersonnelController extends Controller
{
    private function getDepartmentRoleOptions(string $barangayId): array
    {
        $roleOptions = [];
        $roleLabels = [];

        foreach (PersonnelRole::cases() as $role) {
            $roleLabels[$role->value] = $role->label();
            $option = ['value' => $role->value, 'label' => $role->label()];
            foreach ($role->department()->names() as $name) {
                $roleOptions[$name][$role->value] = $option;
            }
        }

        Personnel::query()
            ->whereHas('user', fn ($query) => $query
                ->where('barangay_id', $barangayId)
                ->where('role', 'personnel'))
            ->whereNotNull('department')
            ->where('department', '!=', '')
            ->whereNotNull('role')
            ->where('role', '!=', '')
            ->get(['department', 'role'])
            ->each(function (Personnel $personnel) use (&$roleOptions, $roleLabels) {
                $department = $personnel->department;
                $role = $personnel->role;

                if (! is_string($department) || ! is_string($role)) {
                    return;
                }

                $roleOptions[$department][$role] = [
                    'value' => $role,
                    'label' => $roleLabels[$role] ?? ucwords(str_replace('_', ' ', $role)),
                ];
            });

        foreach ($roleOptions as &$roles) {
            uasort($roles, fn (array $left, array $right) => strcasecmp($left['label'], $right['label']));
            $roles = array_values($roles);
        }
        unset($roles);

        return $roleOptions;
    }

    private function getAvailableDepartments(string $barangayId): array
    {
        $legacyMapping = [
            'traffic_management' => 'Traffic Management',
            'environmental' => 'Environmental',
            'peace_order' => 'Peace & Order',
            'utility_infrastructure' => 'Utility & Infrastructure',
            'tambo_animal_response' => 'Animal Response Team',
            'maintenance' => 'Maintenance',
        ];

        foreach ($legacyMapping as $old =>$new) {
            Personnel::whereHas('user', function ($q) use ($barangayId) {
                $q->where('barangay_id',$barangayId);
            })->where('department', $old)->update(['department' =>$new]);
        }

        $defaultDepartments = [
            'Traffic Management',
            'Environmental',
            'Peace & Order',
            'Utility & Infrastructure',
            'Animal Response Team',
            'Maintenance'
        ];

        $existingDepartments = Personnel::whereHas('user', function ($q) use ($barangayId) {
                $q->where('barangay_id',$barangayId);
            })
            ->whereNotNull('department')
            ->where('department', '!=', '')
            ->pluck('department')
            ->toArray();

        $registeredDepartments = Department::query()
            ->where('barangay_id', $barangayId)
            ->orderBy('name')
            ->pluck('name')
            ->toArray();

        $allDepartments = array_unique(array_merge($defaultDepartments, $registeredDepartments, $existingDepartments));
        sort($allDepartments);
        
        return $allDepartments;
    }

    public function departments(Request $request): Response
    {
        $barangayId =$request->user()->barangay_id;
        $allDepartments = $this->getAvailableDepartments($barangayId);

        $departmentsData = [];
        foreach ($allDepartments as $deptName) {$count = Personnel::whereHas('user', function($q) use ($barangayId) {
                $q->where('barangay_id',$barangayId)->where('is_active', true);
            })->where('department', $deptName)->count();

            $departmentsData[] = [
                'name' => $deptName,
                'personnel_count' => $count
            ];
        }

        $totalPersonnel = Personnel::whereHas('user', function($q) use ($barangayId) {
            $q->where('barangay_id',$barangayId)->where('is_active', true);
        })->count();

        $barangay =$request->user()->barangay;
        $nextAccountId = LocalIdentifier::next($barangay, LocalIdentifier::PER);

        return Inertia::render('Admin/Personnel/Departments', [
            'departments' => $departmentsData,
            'department_roles' => $this->getDepartmentRoleOptions($barangayId),
            'total_personnel' => $totalPersonnel,
            'next_account_id' => $nextAccountId,
        ]);
    }

    public function storeDepartment(Request $request): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $barangayId = $request->user()->barangay_id;
        $name = preg_replace('/\s+/', ' ', trim((string) $request->input('name')));
        $request->merge(['name' => $name]);

        $existing = collect($this->getAvailableDepartments($barangayId))
            ->contains(fn (string $department) => strcasecmp($department, $name) === 0);
        if ($existing) {
            return back()->withErrors(['name' => 'This department already exists.'])->withInput();
        }

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:50',
                Rule::unique('departments', 'name')
                    ->where(fn ($query) => $query->where('barangay_id', $barangayId)),
            ],
        ]);

        DB::transaction(function () use ($validated, $barangayId, $request) {
            $department = Department::create([
                'barangay_id' => $barangayId,
                'name' => $validated['name'],
            ]);

            DB::table('audit_logs')->insert([
                'barangay_id' => $barangayId,
                'actor_id' => Auth::id(),
                'action' => 'CREATE',
                'entity_type' => 'Department',
                'entity_id' => $department->id,
                'metadata' => json_encode(['details' => 'Created department: '.$department->name]),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);
        });

        return back()->with('success', 'Department created successfully.');
    }

    public function index(Request $request): Response
    {
        $barangayId =$request->user()->barangay_id;
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'department' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);
        $search = trim((string) ($validated['search'] ?? ''));
        $perPage = (int) ($validated['per_page'] ?? 25);

        $personnelUsers = User::where('barangay_id',$barangayId)->where('role', 'personnel')->get();
        foreach ($personnelUsers as$user) {
            Personnel::firstOrCreate(['user_id' => $user->id], ['is_active' =>$user->is_active]);
        }

        $barangay =$request->user()->barangay;
        $nextAccountId = LocalIdentifier::next($barangay, LocalIdentifier::PER);

        $query = Personnel::with('user')
            ->whereHas('user', function ($q) use ($barangayId) {
                $q->where('barangay_id',$barangayId)->where('role', 'personnel');
            });

        if ($request->filled('department')) {
            $query->where('department',$request->department);
        }
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('department', 'like', "%{$search}%")
                    ->orWhere('role', 'like', "%{$search}%")
                    ->orWhereHas('user', function ($user) use ($search) {
                        $user->where('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%")
                            ->orWhere('account_id', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('mobile', 'like', "%{$search}%");
                    });
            });
        }

        $currentShift = PersonnelShift::current();
        $roster = app(PersonnelRosterService::class);
        $today = now(config('app.timezone'))->toDateString();
        $activePersonnelCount = (clone $query)
            ->whereHas('user', fn ($user) => $user->where('is_active', true))
            ->count();
        $personnelPage = $query->orderByDesc('created_at')->orderBy('id')->paginate($perPage)->withQueryString();
        $personnel = $personnelPage->getCollection()->map(function ($p) use ($roster, $today) {
            $middle = trim($p->user?->middle_name ?? '');
            $cleanMiddle = (!empty($middle) && strtoupper($middle) !== 'N/A') ? $middle : '';$fullName = trim(sprintf('%s %s %s %s', $p->user?->first_name ?? '', $cleanMiddle, $p->user?->last_name ?? '', $p->user?->name_extension ?? ''));
            $isActive = (bool) ($p->user?->is_active ?? $p->is_active);
            $hasShiftSchedule = $p->hasShiftSchedule();
            $schedule = $roster->scheduleFor($p, $today);
            $shift = $hasShiftSchedule ? PersonnelShift::tryFrom($schedule?->shift_code ?? '') : null;
            $scheduledNow = $hasShiftSchedule && $roster->scheduledWindowNow($p) !== null;

            return [
                'id' => $p->id,
                'account_id' => $p->user?->account_id,
                'role' => $p->role,
                'department' => $p->department,
                'first_name' => $p->user?->first_name,
                'middle_name' => $p->user?->middle_name,
                'last_name' => $p->user?->last_name,
                'name_extension' => $p->user?->name_extension,
                'name' => preg_replace('/\s+/', ' ', $fullName),
                'birthday' => $p->birthday?->format('M d, Y'),
                'email' => $p->user?->email,
                'mobile' => $p->user?->mobile,
                'is_active' => $isActive,
                'shift' => $hasShiftSchedule ? $schedule?->shift_code : null,
                'shift_label' => $shift?->hours(),
                'is_on_shift' => $scheduledNow && $isActive,
                'is_on_duty' => $hasShiftSchedule && $isActive && $roster->isOnDuty($p),
                'created_at' => $p->user?->created_at?->format('M d, Y') ?? $p->created_at->format('M d, Y'),
            ];
        });

        $departments = $this->getAvailableDepartments($barangayId);

        return Inertia::render('Admin/Personnel/Index', [
            'personnel' => $personnel,
            'departments' => $departments,
            'department_roles' => $this->getDepartmentRoleOptions($barangayId),
            'shift_options' => PersonnelShift::options(),
            'current_shift' => PersonnelShift::current()->value,
            'next_account_id' => $nextAccountId,
            'current_department' => $request->department,
            'counts' => ['active' => $activePersonnelCount],
            'pagination' => [
                'current_page' => $personnelPage->currentPage(),
                'last_page' => max(1, $personnelPage->lastPage()),
                'per_page' => $personnelPage->perPage(),
                'total' => $personnelPage->total(),
            ],
            'filters' => ['search' => $search, 'department' => $validated['department'] ?? null, 'per_page' => $perPage],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $validated =$request->validate([
            'account_id' => ['required', 'string', 'max:64', 'unique:users,account_id'],
            'first_name' => ['required', 'string', 'max:255'],
            'middle_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'name_extension' => ['nullable', 'string', 'max:20'],
            'birthday' => ['nullable', 'date'],
            'email' => ['nullable', 'email', 'max:255'],
            'mobile' => ['nullable', 'string', 'max:20'],
            'password' => ['required', 'string', 'min:6'],
            'department' => ['required', 'string', 'max:50'],
            'role' => ['required', 'string', 'max:255'],
            'shift' => ['nullable', Rule::enum(PersonnelShift::class), 'required_if:role,tanod'],
        ]);
        $validated['department'] = preg_replace('/\s+/', ' ', trim($validated['department']));
        $validated['role'] = trim($validated['role']);

        $barangayId =$request->user()->barangay_id;
        if (! collect($this->getDepartmentRoleOptions($barangayId)[$validated['department']] ?? [])
            ->contains('value', $validated['role'])) {
            return back()->withErrors(['role' => 'Select a role already registered for this department.'])->withInput();
        }

        DB::transaction(function () use ($validated,$barangayId, $request) {$user = User::create([
                'barangay_id' => $barangayId,
                'account_id' => $validated['account_id'],
                'role' => 'personnel',
                'first_name' => $validated['first_name'],
                'middle_name' => $validated['middle_name'] ?? null,
                'last_name' => $validated['last_name'],
                'name_extension' => $validated['name_extension'] ?? null,
                'email' => $validated['email'] ?? null,
                'mobile' => $validated['mobile'] ?? null,
                'password' => Hash::make($validated['password']),
                'is_active' => 1,
            ]);

            $personnel = Personnel::create([
                'id' => (string) Str::uuid(),
                'user_id' => $user->id,
                'birthday' => $validated['birthday'] ?? null,
                'role' => $validated['role'],
                'department' => $validated['department'],
                'shift' => $validated['role'] === 'tanod'
                    && in_array(strtolower($validated['department']), ['peace_order', 'peace & order'], true)
                        ? $validated['shift']
                        : null,
                'is_active' => 1,
            ]);
            if ($personnel->hasShiftSchedule()) {
                $shift = PersonnelShift::tryFrom($personnel->shift ?? '');
                if ($shift) {
                    [$startsAt, $endsAt] = match ($shift) {
                        PersonnelShift::Morning => ['08:00', '16:00'],
                        PersonnelShift::Evening => ['16:00', '00:00'],
                        PersonnelShift::Overnight => ['00:00', '08:00'],
                    };
                    app(PersonnelRosterService::class)->applySchedule($personnel, [
                        'label' => $shift->label(),
                        'shift_code' => $shift->value,
                        'days_of_week' => [1, 2, 3, 4, 5, 6, 7],
                        'starts_at' => $startsAt,
                        'ends_at' => $endsAt,
                    ], now(config('app.timezone'))->toDateString(), Auth::id());
                }
            }
            Department::firstOrCreate([
                'barangay_id' => $barangayId,
                'name' => trim(preg_replace('/\s+/', ' ', $validated['department'])),
            ]);

            $fullName = trim("{$validated['first_name']} {$validated['last_name']}");

            DB::table('audit_logs')->insert([
                'barangay_id' => $barangayId,
                'actor_id' => Auth::id(),
                'action' => 'CREATE',
                'entity_type' => 'Personnel',
                'entity_id' => $personnel->id,
                'metadata' => json_encode(['details' => 'Created personnel account: ' . $fullName]),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);

            Notification::create([
                'user_id' => $user->id,
                'channel' => 'in_app',
                'event_type' => 'personnel_account_created',
                'title' => 'Personnel account created',
                'body' => "Your personnel account is active in {$validated['department']} as {$validated['role']}.",
                'is_read' => false,
                'sent_at' => now(),
            ]);
        });

        return back()->with('success', 'Personnel account successfully created!');
    }

    public function updateRole(Request $request, string$id): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $validated =$request->validate([
            'role' => ['required', 'string', 'max:255'],
            'department' => ['required', 'string', 'max:50'],
        ]);
        $validated['department'] = preg_replace('/\s+/', ' ', trim($validated['department']));
        $validated['role'] = trim($validated['role']);

        $personnel = Personnel::with('user')->findOrFail($id);

        if ($personnel->user->barangay_id !==$request->user()->barangay_id) {
            abort(403);
        }

        if (! collect($this->getDepartmentRoleOptions($request->user()->barangay_id)[$validated['department']] ?? [])
            ->contains('value', $validated['role'])) {
            return back()->withErrors(['role' => 'Select a role already registered for this department.'])->withInput();
        }

        if (
            ($personnel->role !== $validated['role'] || $personnel->department !== $validated['department'])
            && $this->hasOpenAssignments($personnel)
        ) {
            return back()->withErrors(['role' => "Reassign or close this personnel member's active missions before changing their role."]);
        }

        $assignmentChanged = $personnel->role !== $validated['role']
            || $personnel->department !== $validated['department'];
        $personnel->update([
            'role' => $validated['role'],
            'department' => $validated['department'],
            'shift' => $validated['role'] === 'tanod'
                && in_array(strtolower(trim($validated['department'])), ['peace_order', 'peace & order'], true)
                    ? $personnel->shift
                    : null,
        ]);

        if ($assignmentChanged) {
            Notification::create([
                'user_id' => $personnel->user_id,
                'channel' => 'in_app',
                'event_type' => 'personnel_assignment_updated',
                'title' => 'Personnel role updated',
                'body' => "Your role is now {$validated['role']} in {$validated['department']}.",
                'is_read' => false,
                'sent_at' => now(),
            ]);
        }

        return back()->with('success', 'Personnel role updated successfully.');
    }

    public function updateInformation(Request $request, string$id): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $validated =$request->validate([
            'department' => ['required', 'string', 'max:50'],
            'role' => ['required', 'string', 'max:255'],
            'shift' => ['nullable', Rule::enum(PersonnelShift::class), 'required_if:role,tanod'],
            'birthday' => ['nullable', 'date'],
            'email' => ['nullable', 'email', 'max:255'],
            'mobile' => ['nullable', 'string', 'max:20'],
            'status' => ['required', 'in:active,inactive'],
        ]);
        $validated['department'] = preg_replace('/\s+/', ' ', trim($validated['department']));
        $validated['role'] = trim($validated['role']);
        $shift = $validated['role'] === 'tanod'
            && in_array(strtolower($validated['department']), ['peace_order', 'peace & order'], true)
                ? $validated['shift']
                : null;

        $personnel = Personnel::with('user')->findOrFail($id);

        if ($personnel->user->barangay_id !==$request->user()->barangay_id) {
            abort(403);
        }

        $currentSchedule = app(PersonnelRosterService::class)
            ->scheduleFor($personnel, now(config('app.timezone'))->toDateString());
        $currentShift = $currentSchedule?->shift_code ?? $personnel->shift;

        if (
            $validated['role'] === 'tanod'
            && in_array(strtolower(trim($validated['department'])), ['peace_order', 'peace & order'], true)
            && $shift !== $currentShift
        ) {
            return back()->withErrors([
                'shift' => 'Use Attendance & schedules to assign a shift with an effective date.',
            ]);
        }

        if (! collect($this->getDepartmentRoleOptions($request->user()->barangay_id)[$validated['department']] ?? [])
            ->contains('value', $validated['role'])) {
            return back()->withErrors(['role' => 'Select a role already registered for this department.'])->withInput();
        }

        if (
            ($personnel->role !== $validated['role'] || $personnel->department !== $validated['department'])
            && $this->hasOpenAssignments($personnel)
        ) {
            return back()->withErrors([
                'role' => "Reassign or close this personnel member's active missions before changing their department or role.",
            ]);
        }

        $previousRole = $personnel->role;
        $previousDepartment = $personnel->department;
        $wasActive = (bool) $personnel->is_active;

        DB::transaction(function () use ($personnel, $validated, $shift) {
            Department::firstOrCreate([
                'barangay_id' => $personnel->user->barangay_id,
                'name' => trim(preg_replace('/\s+/', ' ', $validated['department'])),
            ]);

            $personnel->update([
                'role' => $validated['role'],
                'department' => $validated['department'],
                'shift' => $shift,
                'birthday' => $validated['birthday'] ?? null,
                'is_active' => $validated['status'] === 'active',
            ]);

            $personnel->user->update([
                'email' => $validated['email'] ?? null,
                'mobile' => $validated['mobile'] ?? null,
                'is_active' => $validated['status'] === 'active',
            ]);
        });

        if (
            $previousRole !== $personnel->role
            || $previousDepartment !== $personnel->department
            || $wasActive !== (bool) $personnel->is_active
        ) {
            $eventType = $wasActive !== (bool) $personnel->is_active
                ? ((bool) $personnel->is_active ? 'personnel_account_activated' : 'personnel_account_deactivated')
                : 'personnel_assignment_updated';
            Notification::create([
                'user_id' => $personnel->user_id,
                'channel' => 'in_app',
                'event_type' => $eventType,
                'title' => 'Personnel account updated',
                'body' => $eventType === 'personnel_assignment_updated'
                    ? "Your assignment is now {$validated['role']} in {$validated['department']}."
                    : ((bool) $personnel->is_active
                        ? 'Your personnel account has been reactivated.'
                        : 'Your personnel account has been deactivated. Contact your administrator if you need more information.'),
                'is_read' => false,
                'sent_at' => now(),
            ]);
        }

        return back()->with('success', 'Personnel information updated successfully.');
    }

    private function hasOpenAssignments(Personnel $personnel): bool
    {
        return $personnel->missions()
            ->whereIn('missions.status', ['assigned', 'acknowledged', 'in_progress'])
            ->exists();
    }

    public function archive(Request $request, string$id): RedirectResponse
    {
        if (! $request->user()->canModifySystem()) {
            return back()->with('error', 'Your account has view-only access and cannot modify system records.');
        }

        $barangayId =$request->user()->barangay_id;
        $personnel = Personnel::with('user')->findOrFail($id);

        if ($personnel->user->barangay_id !==$barangayId) {
            abort(403);
        }

        if ($this->hasOpenAssignments($personnel)) {
            return back()->with('error', "Cannot archive: This personnel member has active mission assignments.");
        }

        DB::transaction(function () use ($personnel,$barangayId, $request) {$name = trim(($personnel->user->first_name ?? '') . ' ' . ($personnel->user->last_name ?? ''));
            
            // Set both the user and personnel to inactive instead of deleting
            $personnel->update(['is_active' => false]);$personnel->user->update(['is_active' => false]);

            DB::table('audit_logs')->insert([
                'barangay_id' => $barangayId,
                'actor_id' => Auth::id(),
                'action' => 'UPDATE',
                'entity_type' => 'Personnel',
                'entity_id' => $personnel->id,
                'metadata' => json_encode(['details' => 'Archived personnel account: ' . $name]),
                'ip_address' => $request->ip(),
                'created_at' => now(),
            ]);
        });

        return back()->with('success', 'Personnel account successfully archived.');
    }
}