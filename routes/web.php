<?php

use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Http\Controllers\Auth\AccountStatusController;
use App\Http\Controllers\Auth\AdminPersonnelLoginController;
use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LoginApprovalController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\SessionLockController;
use App\Http\Controllers\Auth\TrustedDeviceController;
use App\Http\Controllers\Auth\TemporaryPasswordController;
use App\Http\Controllers\ConcernClarificationController;
use App\Http\Controllers\LanguagePreferenceController;
use App\Http\Controllers\PrivacyPolicyController;
use App\Http\Controllers\PrivateMediaController;
use App\Http\Controllers\ProfilePhotoController;
use App\Http\Controllers\Resident\AnnouncementController;
use App\Http\Controllers\Resident\BarangayChatController;
use App\Http\Controllers\Resident\BlotterController;
use App\Http\Controllers\Resident\CalendarController;
use App\Http\Controllers\Resident\ConcernController;
use App\Http\Controllers\ResidentReportAppealController;
use App\Http\Controllers\Resident\DigitalIdVerificationController;
use App\Http\Controllers\Resident\DocumentRequestController as ResidentDocumentRequestController;
use App\Http\Controllers\Resident\LibraryController;
use App\Http\Controllers\Resident\LoginActivityController as ResidentLoginActivityController;
use App\Http\Controllers\Resident\NotificationController;
use App\Http\Controllers\Resident\ProfileController;
use App\Http\Controllers\Resident\SecurityController;
use App\Http\Controllers\SuperAdmin\BarangayManagementController;
use App\Models\Barangay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
|--------------------------------------------------------------------------
| Resident & shared routes (Blueprint §7.1)
|--------------------------------------------------------------------------
*/

Route::post('/language', [LanguagePreferenceController::class, 'update'])
    ->middleware('throttle:30,1')
    ->name('language.update');

Route::get('/', function () {
    if (! auth()->check()) {
        return Inertia::render('Home');
    }

    $user = auth()->user();

    $role = $user->role instanceof UserRole ? $user->role->value : $user->role;

    if ($role === 'super_admin' || $role === UserRole::SuperAdmin) {
        return redirect()->route('super_admin.dashboard');
    }

    if ($role === 'admin' || $role === UserRole::Admin) {
        return redirect()->route('admin.dashboard');
    }

    if ($role === 'personnel' || $role === UserRole::Personnel) {
        return redirect()->route('personnel.missions.index');
    }

    $user->loadMissing('residentProfile');
    $status = $user->residentProfile?->verification_status;
    $statusValue = $status instanceof VerificationStatus ? $status->value : ($status ?? 'unverified');

    if ($statusValue !== 'approved') {
        return redirect()->route('verification.waiting');
    }

    return redirect()->route('feed');
});

Route::get('/verify-id/{token}', [DigitalIdVerificationController::class, 'show'])
    ->middleware('throttle:30,1')
    ->name('digital-id.verify');

/*
|--------------------------------------------------------------------------
| Resident Portal Routes (Protected by Verification Middleware)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'role:resident', 'verified.resident'])->group(function () {
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
    Route::get('/feed', [ConcernController::class, 'index'])->name('feed');
    Route::get('/resolutions', [ConcernController::class, 'resolutions'])->name('resolutions.index');
    Route::get('/concerns/new', [ConcernController::class, 'create'])->name('concerns.create');

    Route::post('/concerns', [ConcernController::class, 'store'])->name('concerns.store')->middleware('throttle:30,1');

    Route::get('/concerns/archived', [ConcernController::class, 'archived'])->name('concerns.archived');
    Route::post('/concerns/{concern}/withdrawal', [ConcernController::class, 'withdraw'])->name('concerns.withdrawal');
    Route::get('/concerns/{concern}', [ConcernController::class, 'show'])->name('concerns.show');
    Route::get('/concerns/{concern}/edit', [ConcernController::class, 'edit'])->name('concerns.edit');
    Route::put('/concerns/{concern}', [ConcernController::class, 'update'])->middleware('throttle:30,1')->name('concerns.update');
    Route::post('/concerns/{concern}/clarifications/{clarification}/reply', [ConcernClarificationController::class, 'reply'])
        ->middleware('throttle:10,1')->name('concerns.clarifications.reply');
    Route::post('/concerns/{concern}/vote', [ConcernController::class, 'vote'])->name('concerns.vote');
    Route::delete('/concerns/{concern}', [ConcernController::class, 'destroy'])->name('concerns.destroy');

    Route::get('/documents', [ResidentDocumentRequestController::class, 'index'])->name('documents.index');
    Route::post('/documents/{template}', [ResidentDocumentRequestController::class, 'store'])->name('documents.store');
    Route::get('/documents/{documentRequest}', [ResidentDocumentRequestController::class, 'show'])->name('documents.show');

    Route::get('/library', [LibraryController::class, 'index'])->name('library');
    Route::get('/help', [BarangayChatController::class, 'index'])->name('help');
    Route::post('/help', [BarangayChatController::class, 'ask'])
        ->middleware('throttle:10,1')
        ->name('help.ask');
    Route::delete('/help', [BarangayChatController::class, 'clear'])
        ->middleware('throttle:10,1')->name('help.clear');
    Route::get('/announcements', [AnnouncementController::class, 'index'])->name('announcements');
    Route::get('/announcements/{announcement}', [AnnouncementController::class, 'show'])->name('announcements.show');
    Route::post('/announcements/{announcement}/volunteer', [AnnouncementController::class, 'volunteer'])->name('announcements.volunteer');
    Route::get('/calendar', [CalendarController::class, 'index'])->name('calendar');

    Route::get('/profile', [ProfileController::class, 'index'])->name('profile');
    Route::get('/profile/login-activity', [ResidentLoginActivityController::class, 'index'])->name('profile.login-activity');
    Route::get('/profile/civic-certificate', [ProfileController::class, 'civicCertificate'])->name('profile.civic-certificate');
    Route::get('/profile/civic-certificates/{badgeId}', [ProfileController::class, 'civicCertificateForBadge'])->name('profile.civic-certificates.show');
    Route::get('/profile/edit', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::post('/profile/edit', [ProfileController::class, 'update'])->name('profile.edit.store');

    Route::get('/profile/security/request', [SecurityController::class, 'showRequestOtpForm'])->name('profile.security.request.form');
    Route::post('/profile/security/request', [SecurityController::class, 'requestOtp'])->middleware('throttle:5,1')->name('profile.security.request');
    Route::get('/profile/security/verify', [SecurityController::class, 'showVerifyForm'])->name('profile.security.verify.form');
    Route::post('/profile/security/verify', [SecurityController::class, 'verifyOtp'])->middleware('throttle:5,1')->name('profile.security.verify');
    Route::get('/profile/security', [SecurityController::class, 'index'])->name('profile.security');
    Route::put('/profile/security', [SecurityController::class, 'updatePassword'])->name('profile.security.update');

    Route::get('/blotter/new', fn () => Inertia::render('Resident/Blotter/TypeSelect'))->name('blotter.create');
    Route::get('/blotter/new/{type}', fn (string $type) => Inertia::render('Resident/Blotter/Form', [
        'blotterType' => $type,
    ]))->name('blotter.form');
    Route::get('/blotters', [BlotterController::class, 'index'])->name('blotters.index');
    Route::get('/blotters/{blotter}', [BlotterController::class, 'show'])->name('blotters.show');
    Route::post('/blotter', [BlotterController::class, 'store'])->name('blotter.store');
});

/*
|--------------------------------------------------------------------------
| Account Status Search & Resubmission (Public / Unverified Access)
|--------------------------------------------------------------------------
*/
Route::get('/account-status', [AccountStatusController::class, 'search'])->name('account.status');
Route::get('/account-status/resubmit-form/{id}', [AccountStatusController::class, 'showResubmitForm'])->name('account.resubmit.form');
Route::post('/account-status/resubmit-form/{id}', [AccountStatusController::class, 'storeResubmit'])->name('account.resubmit.store');

/*
|--------------------------------------------------------------------------
| Guest Authentication Routes & Public API Lookups
|--------------------------------------------------------------------------
*/
Route::get('/privacy', [PrivacyPolicyController::class, 'show'])->name('privacy');
Route::get('/report-appeal', [ResidentReportAppealController::class, 'show'])->name('report-appeal');
Route::post('/report-appeal', [ResidentReportAppealController::class, 'store'])
    ->middleware('throttle:5,1')
    ->name('report-appeal.store');

/*
|--------------------------------------------------------------------------
| Suspension & Appeal Public Routes
|--------------------------------------------------------------------------
*/
Route::get('/node-suspended', fn () => Inertia::render('Auth/NodeSuspended'))->name('node.suspended');
Route::get('/api/suspended-barangay-options', [BarangayManagementController::class, 'getPublicBarangayOptions']);
Route::post('/node-suspended/appeal', [BarangayManagementController::class, 'storeAppeal'])
    ->middleware('throttle:5,1');

Route::get('/api/check-barangay', function (Request $request) {
    $brgyName = trim((string) $request->query('name', ''));
    $city = trim((string) $request->query('city', ''));
    if (mb_strlen($brgyName) < 2 || mb_strlen($city) < 2) {
        return response()->json(['exists' => false]);
    }

    $exists = Barangay::query()
        ->where('is_active', true)
        ->where(function ($query) use ($brgyName) {
            $query->where('name', 'like', "%{$brgyName}%")
                ->orWhere('code', 'like', "%{$brgyName}%");
        })
        ->where('city', 'like', "%{$city}%")
        ->exists();

    return response()->json(['exists' => $exists]);
});

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:login');
    Route::get('/login/confirmation', [LoginApprovalController::class, 'show'])->name('login.confirmation');
    Route::get('/login/confirmation/status', [LoginApprovalController::class, 'status'])->middleware('throttle:login-approval');
    Route::post('/login/confirmation/email-code', [LoginApprovalController::class, 'sendEmailCode'])->middleware('throttle:otp');
    Route::post('/login/confirmation/verify-email', [LoginApprovalController::class, 'verifyEmailCode'])->middleware('throttle:otp');
    Route::post('/login/confirmation/complete', [LoginApprovalController::class, 'complete'])->middleware('throttle:login-approval');

    Route::get('/admin-personnel/login', [AdminPersonnelLoginController::class, 'create'])->name('admin-personnel.login');
    Route::post('/admin-personnel/login', [AdminPersonnelLoginController::class, 'store'])->middleware('throttle:login');

    // Secure Registration Routes (strictly for guests)
    Route::get('/register', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('/register/identity', [RegisteredUserController::class, 'validateIdentity'])->name('register.identity');
    Route::post('/register', [RegisteredUserController::class, 'store'])
        ->middleware('throttle:10,1');
    Route::get('/api/location-options', [RegisteredUserController::class, 'getLocationOptions']);

    Route::get('/forgot-password', [ForgotPasswordController::class, 'showRequestForm'])->name('password.request');
    Route::post('/forgot-password/send-otp', [ForgotPasswordController::class, 'sendOtp'])->name('password.email')->middleware('throttle:otp');
    Route::post('/forgot-password/verify-otp', [ForgotPasswordController::class, 'verifyOtp'])->name('password.verify')->middleware('throttle:otp');
    Route::post('/forgot-password/reset', [ForgotPasswordController::class, 'resetPassword'])->name('password.update')->middleware('throttle:otp');
});

Route::get('/login-approval/{token}', [LoginApprovalController::class, 'showPhoneApproval'])->name('login.approval.show');
Route::post('/login-approval/{token}', [LoginApprovalController::class, 'decidePhoneApproval'])->middleware('throttle:login-approval')->name('login.approval.decide');
Route::get('/trusted-device/pair/{token}', [TrustedDeviceController::class, 'showPairing'])->name('trusted-device.pair.show');
Route::post('/trusted-device/pair/{token}', [TrustedDeviceController::class, 'register'])->middleware('throttle:login-approval')->name('trusted-device.pair.register');

Route::post('/logout', [LoginController::class, 'destroy'])->middleware('auth')->name('logout');

Route::prefix('session')->name('session.')->middleware('auth')->group(function () {
    Route::get('/trusted-devices', [TrustedDeviceController::class, 'index'])->name('trusted-devices');
    Route::post('/trusted-devices/pair', [TrustedDeviceController::class, 'createPairing'])->middleware('throttle:session-pin-setup')->name('trusted-devices.pair');
    Route::post('/trusted-devices/current', [TrustedDeviceController::class, 'registerCurrent'])->middleware('throttle:login-approval')->name('trusted-devices.register-current');
    Route::delete('/trusted-devices/{id}', [TrustedDeviceController::class, 'destroy'])->name('trusted-devices.destroy');
    Route::get('/lock', [SessionLockController::class, 'show'])->name('lock');
    Route::get('/status', [SessionLockController::class, 'status'])->name('status');
    Route::get('/events', [SessionLockController::class, 'events'])->name('events');
    Route::post('/lock', [SessionLockController::class, 'lock'])->middleware('throttle:session-lock')->name('lock.store');
    Route::post('/away', [SessionLockController::class, 'away'])->middleware('throttle:session-presence')->name('away');
    Route::post('/resume', [SessionLockController::class, 'resume'])->middleware('throttle:session-presence')->name('resume');
    Route::post('/unlock', [SessionLockController::class, 'unlock'])->middleware('throttle:session-unlock')->name('unlock');
    Route::put('/pin', [SessionLockController::class, 'setPin'])->middleware('throttle:session-pin-setup')->name('pin.update');
});

Route::middleware('auth')->group(function () {
    Route::post('/profile-photo', [ProfilePhotoController::class, 'update'])->name('profile-photo.update');
    Route::delete('/profile-photo', [ProfilePhotoController::class, 'destroy'])->name('profile-photo.destroy');
    Route::get('/private-media/concerns/{media}', [PrivateMediaController::class, 'concern'])->name('private-media.concern');
    Route::get('/private-media/proofs/{media}', [PrivateMediaController::class, 'proof'])->name('private-media.proof');
});

Route::middleware(['auth', 'role:resident,admin'])->group(function () {
    Route::get('/verification/waiting', [AccountStatusController::class, 'waiting'])->name('verification.waiting');
    Route::post('/password/custom', [TemporaryPasswordController::class, 'update'])->name('password.custom.store');
    Route::post('/password/prompt/dismiss', [TemporaryPasswordController::class, 'dismiss'])->name('password.prompt.dismiss');
});

Route::middleware(['auth', 'role:resident'])->group(function () {
    Route::get('/password/change', [TemporaryPasswordController::class, 'edit'])->name('password.custom.edit');
});

// Segmented Routing Files
require __DIR__.'/personnel.php';
require __DIR__.'/admin.php';
require __DIR__.'/superadmin.php';

Route::get('/sw.js', function () {
    $path = public_path('build/sw.js');
    if (! file_exists($path)) {
        abort(404);
    }

    return response()->file($path, [
        'Content-Type' => 'application/javascript',
        'Service-Worker-Allowed' => '/',
    ]);
});
