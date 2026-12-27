<?php

namespace App\Http\Middleware;

use Closure;
use App\Enums\PersonnelShift;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Models\Notification;
use App\Models\Personnel;
use App\Models\ResidentRegistration;
use App\Services\Missions\DepartmentMissionAccess;
use App\Services\PersonnelRosterService;
use App\Services\SessionSecurity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function handle(Request $request, Closure $next)
    {
        $locale = $request->user()?->preferred_locale
            ?? $request->cookie('mission_lokal_locale')
            ?? config('app.locale', 'en');

        App::setLocale(in_array($locale, ['en', 'fil'], true) ? $locale : 'en');

        return parent::handle($request, $next);
    }

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        $user = $request->user();

        // Dynamically count unread notifications & admin queue badges
        $unreadCount = 0;
        $recordsUnreadCount = 0;
        $pendingRegistrations = 0;
        $pendingReports = 0;
        $pendingMissions = 0;
        $pendingBlotters = 0;
        $pendingProfileEdits = 0;
        $pendingMapAlerts = 0;
        $personnelDepartment = null;
        $personnelShift = null;

        if ($user) {
            $unreadCount = Notification::where('user_id', $user->id)
                ->where('is_read', false)
                ->count();

            $roleValue = $user->role instanceof \UnitEnum ? $user->role->value : $user->role;
            if ($roleValue === 'resident') {
                $user->load('residentProfile');
                $recordsUnreadCount = Notification::query()
                    ->where('user_id', $user->id)
                    ->where('is_read', false)
                    ->where(function ($query) use ($user) {
                        $query->where(function ($concerns) use ($user) {
                            $concerns->where(function ($events) {
                                $events->where('event_type', 'like', 'concern%')
                                    ->orWhereIn('event_type', [
                                        'report_false_spam_decision',
                                        'report_possible_spam_warning',
                                        'resident_report_appeal_resolved',
                                    ]);
                            })
                                ->whereIn('payload->concern_id', DB::table('concerns')
                                    ->select('id')
                                    ->where('reporter_id', $user->id));
                        })->orWhere(function ($blotters) use ($user) {
                            $blotters->where('event_type', 'like', 'blotter%')
                                ->whereIn('payload->blotter_id', DB::table('blotters')
                                    ->select('id')
                                    ->where('complainant_id', $user->id));
                        });
                    })
                    ->count();
            }

            if ($roleValue === UserRole::Personnel->value) {
                $personnel = Personnel::query()->where('user_id', $user->id)->first();
                if ($personnel) {
                    $roster = app(PersonnelRosterService::class);
                    $schedule = $roster->scheduleFor($personnel, now(config('app.timezone'))->toDateString());
                    $shift = $personnel->hasShiftSchedule()
                        ? PersonnelShift::tryFrom($schedule?->shift_code ?? '')
                        : null;
                    $personnelDepartment = [
                        'value' => $personnel->department,
                        'label' => $personnel->department,
                        'description' => null,
                        'role' => $personnel->role,
                    ];
                    $personnelShift = [
                        'value' => $shift?->value,
                        'label' => $shift?->label(),
                        'hours' => $shift?->hours(),
                        'is_active' => (bool) ($user->is_active && $personnel->is_active),
                        'on_duty' => $roster->isOnDuty($personnel),
                        'scheduled_now' => $roster->scheduledWindowNow($personnel) !== null,
                    ];
                    $unreadCount = app(DepartmentMissionAccess::class)
                        ->visibleNotifications(
                            $personnel,
                            Notification::query()->where('user_id', $user->id)->where('is_read', false)->get()
                        )
                        ->count();
                }
            }

            if ($roleValue === 'admin' || $roleValue === 'super_admin' || $roleValue === UserRole::Admin) {
                $badgeCounts = Cache::remember(
                    'inertia:admin-badges:'.($user->barangay_id ?? 'all'),
                    now()->addSeconds(10),
                    function () use ($user): array {
                        $counts = [
                            'registrations' => ResidentRegistration::query()
                                ->when($user->barangay_id, fn ($query) => $query->where('barangay_id', $user->barangay_id))
                                ->count(),
                            'missions' => 0,
                            'blotters' => 0,
                            'profile_edits' => 0,
                            'map_alerts' => 0,
                        ];

                        try {
                            $counts['missions'] = DB::table('missions')
                                ->when($user->barangay_id, fn ($query) => $query->where('barangay_id', $user->barangay_id))
                                ->whereIn('status', ['assigned', 'acknowledged', 'in_progress'])
                                ->count();
                        } catch (\Exception $exception) {
                            Log::warning('Unable to load mission badge count for shared Inertia props.', [
                                'exception' => $exception->getMessage(),
                            ]);
                        }

                        try {
                            $counts['blotters'] = DB::table('blotters')
                                ->when($user->barangay_id, fn ($query) => $query->where('barangay_id', $user->barangay_id))
                                ->where('status', 'pending')
                                ->count();
                        } catch (\Exception $exception) {
                            Log::warning('Unable to load blotter badge count for shared Inertia props.', [
                                'exception' => $exception->getMessage(),
                            ]);
                        }

                        try {
                            $counts['profile_edits'] = DB::table('profile_edit_requests')
                                ->join('users', 'profile_edit_requests.user_id', '=', 'users.id')
                                ->when($user->barangay_id, fn ($query) => $query->where('users.barangay_id', $user->barangay_id))
                                ->where('profile_edit_requests.status', 'pending')
                                ->count();
                        } catch (\Exception $exception) {
                            Log::warning('Unable to load profile-edit badge count for shared Inertia props.', [
                                'exception' => $exception->getMessage(),
                            ]);
                        }

                        try {
                            $counts['map_alerts'] = DB::table('concerns')
                                ->when($user->barangay_id, fn ($query) => $query->where('barangay_id', $user->barangay_id))
                                ->where(fn ($query) => $query->where('is_escalated', true)->orWhere('priority', 'high'))
                                ->where('status', '!=', 'verified')
                                ->count();
                        } catch (\Exception $exception) {
                            Log::warning('Unable to load map-alert badge count for shared Inertia props.', [
                                'exception' => $exception->getMessage(),
                            ]);
                        }

                        return $counts;
                    },
                );

                $pendingReports = DB::table('concerns')
                    ->when($user->barangay_id, fn ($query) => $query->where('barangay_id', $user->barangay_id))
                    ->whereIn('status', ['submitted', 'ai_processed', 'under_review'])
                    ->count();
                $pendingRegistrations = $badgeCounts['registrations'];
                $pendingMissions = $badgeCounts['missions'];
                $pendingBlotters = $badgeCounts['blotters'];
                $pendingProfileEdits = $badgeCounts['profile_edits'];
                $pendingMapAlerts = $badgeCounts['map_alerts'];
            }
        }

        // Convert user to array and inject relation fields & is_minor status dynamically
        $userData = null;
        $showPasswordPrompt = false;
        if ($user) {
            $userData = array_merge($user->toArray(), [
                'is_minor' => $user->isMinor(),
                'civic_xp' => $user->residentProfile?->civic_xp ?? 0,
                'profile_photo_url' => $user->profilePhotoUrl(),
            ]);
            unset($userData['profile_photo_path']);

            $roleValue = $user->role instanceof \UnitEnum ? $user->role->value : $user->role;
            if ($roleValue === 'resident') {
                $status = $user->residentProfile?->verification_status;
                $isApproved = $status === VerificationStatus::Approved || $status === 'approved';
                $showPasswordPrompt = $isApproved
                    && $user->shouldShowPasswordPrompt()
                    && ! $request->session()->get('password_prompt_dismissed');
            } elseif ($roleValue === 'admin') {
                $showPasswordPrompt = $user->shouldShowPasswordPrompt()
                    && ! $request->session()->get('password_prompt_dismissed');
            }
        }

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $userData,
                'needs_password_setup' => $user ? $user->needsPasswordSetup() : false,
                'show_password_prompt' => $showPasswordPrompt,
                'session_security' => $user && $user->active_session_token ? app(SessionSecurity::class)->state($user) : null,
            ],
            'locale' => App::getLocale(),
            'available_locales' => [
                'fil' => 'Filipino',
                'en' => 'English',
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'proof_already_submitted' => fn () => (bool) $request->session()->get('proof_already_submitted', false),
                'new_credentials' => fn () => $request->session()->get('new_credentials'),
                'credentials' => fn () => $request->session()->get('credentials'),
                'new_admin_credentials' => fn () => $request->session()->get('new_admin_credentials'),
                'new_view_only_credentials' => fn () => $request->session()->get('new_view_only_credentials'),
            ],
            'unread_count' => $unreadCount,
            'records_unread_count' => $recordsUnreadCount,
            'personnel_department' => $personnelDepartment,
            'personnel_shift' => $personnelShift,
            'pending_registrations_count' => $pendingRegistrations,
            'pending_reports_count' => $pendingReports,
            'pending_missions_count' => $pendingMissions,
            'pending_blotters_count' => $pendingBlotters,
            'pending_profile_edits_count' => $pendingProfileEdits,
            'pending_map_alerts_count' => $pendingMapAlerts,
        ];
    }
}
