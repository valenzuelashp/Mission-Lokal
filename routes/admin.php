<?php

use App\Http\Controllers\Admin\AnalyticsController;
use App\Http\Controllers\Admin\AnnouncementController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\BlotterController;
use App\Http\Controllers\Admin\CalendarController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DeskConcernIntakeController;
use App\Http\Controllers\Admin\DilgReportController;
use App\Http\Controllers\Admin\DocumentController;
use App\Http\Controllers\Admin\LibraryController;
use App\Http\Controllers\Admin\LoginActivityController;
use App\Http\Controllers\Admin\MapController;
use App\Http\Controllers\Admin\MissionController;
use App\Http\Controllers\Admin\NotificationController;
use App\Http\Controllers\Admin\PersonnelController as AdminPersonnelController;
use App\Http\Controllers\Admin\PersonnelAttendanceController;
use App\Http\Controllers\Admin\ProfileEditController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\ResidentController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\VerificationController;
use App\Http\Controllers\ConcernClarificationController;
use App\Http\Controllers\ExternalAgencyReferralController;
use App\Http\Controllers\MissionChecklistController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Http\Request;

Route::prefix('admin')->name('admin.')->middleware(['auth', 'role:admin'])->group(function () {
    Route::get('/operations-status', function (Request $request) {
        abort_unless($request->user()->canModifySystem(), 403);
        $queued = Schema::hasTable('jobs') ? DB::table('jobs')->count() : null;
        $failed = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : null;
        $smsSent = Schema::hasTable('mission_personnel')
            ? DB::table('mission_personnel')->whereNotNull('sms_sent_at')->count()
            : null;

        return response()->json([
            'database' => 'healthy',
            'queued_jobs' => $queued,
            'failed_jobs' => $failed,
            'sms_sent_assignments' => $smsSent,
            'sms_driver' => config('services.sms.driver'),
        ], $failed === 0 ? 200 : 503);
    })->name('operations-status');
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/analytics', [AnalyticsController::class, 'index'])->name('analytics');
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
    Route::get('/map', [MapController::class, 'index'])->name('map.index');

    Route::get('/reports/dilg', [DilgReportController::class, 'index'])->name('reports.dilg');
    Route::get('/reports/dilg/pdf', [DilgReportController::class, 'pdf'])->name('reports.dilg.pdf');

    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/queue', [ReportController::class, 'index'])->name('reports.queue');
    Route::get('/reports/intake', [DeskConcernIntakeController::class, 'create'])->name('reports.intake.create');
    Route::post('/reports/intake', [DeskConcernIntakeController::class, 'store'])->name('reports.intake.store');
    Route::get('/reports/{concern}', [ReportController::class, 'show'])->name('reports.show');
    Route::put('/reports/{concern}', [ReportController::class, 'update'])->name('reports.update');

    Route::post('/reports/{concern}/clarifications', [ConcernClarificationController::class, 'store'])
        ->middleware('throttle:10,1')->name('reports.clarifications.store');
    Route::post('/reports/{concern}/reanalyse', [ConcernClarificationController::class, 'reanalyse'])
        ->middleware('throttle:5,1')->name('reports.reanalyse');

    Route::post('/reports/{id}/confirm-ai', [ReportController::class, 'confirmAI'])->name('reports.confirm-ai');
    Route::post('/reports/{id}/review-scope', [ReportController::class, 'reviewScope'])->name('reports.review-scope');
    Route::post('/reports/{id}/confirm-ai-verdict', [ReportController::class, 'confirmAiVerdict'])->name('reports.confirm-ai-verdict');
    Route::post('/reports/{id}/merge', [ReportController::class, 'mergeDuplicate'])->name('reports.merge');
    Route::post('/reports/{id}/reject', [ReportController::class, 'rejectConcern'])->name('reports.reject');
    Route::post('/reports/{concern}/archive', [ReportController::class, 'archive'])->name('reports.archive');
    Route::post('/reports/{concern}/withdrawal/{withdrawalRequest}/resolve', [ReportController::class, 'resolveWithdrawalRequest'])->name('reports.withdrawal.resolve');
    Route::post('/reports/{concern}/appeal/resolve', [ReportController::class, 'resolveFalseSpamAppeal'])->name('reports.appeal.resolve');
    Route::post('/reports/{id}/escalate', [ReportController::class, 'createMission'])->name('reports.escalate');

    Route::get('/missions', [MissionController::class, 'index'])->name('missions.index');
    Route::get('/mission-board', [MissionController::class, 'index'])->name('missions.board');
    Route::post('/missions', [MissionController::class, 'store'])->name('missions.store');
    Route::get('/missions/{mission}', [MissionController::class, 'show'])->name('missions.show');
    Route::post('/missions/{mission}/checklist-items', [MissionChecklistController::class, 'storePolicyItem'])->name('missions.checklist-items.store');
    Route::post('/missions/{mission}/external-referrals', [ExternalAgencyReferralController::class, 'store'])->name('missions.external-referrals.store');
    Route::post('/missions/{mission}/external-referrals/{referral}/updates', [ExternalAgencyReferralController::class, 'addUpdate'])->name('missions.external-referrals.updates.store');
    Route::post('/missions/{mission}/personnel', [MissionController::class, 'addPersonnel'])->name('missions.personnel.add');
    Route::post('/missions/{mission}/personnel/{personnel}/resend-sms', [MissionController::class, 'resendAssignmentSms'])->name('missions.personnel.resend-sms');
    Route::post('/missions/{mission}/verify', [MissionController::class, 'verifyMission'])->name('missions.verify');
    Route::post('/missions/{mission}/review-requests/{reviewRequest}/resolve', [MissionController::class, 'resolveConcernReviewRequest'])->name('missions.review-requests.resolve');
    Route::post('/missions/{mission}/resolution-post', [MissionController::class, 'publishResolutionPost'])->name('missions.resolution-post.publish');

    Route::get('/departments', [AdminPersonnelController::class, 'departments'])->name('departments.index');
    Route::post('/departments', [AdminPersonnelController::class, 'storeDepartment'])->name('departments.store');

    Route::get('/personnel', [AdminPersonnelController::class, 'index'])->name('personnel.index');
    Route::get('/attendance', [PersonnelAttendanceController::class, 'index'])->name('attendance.index');
    Route::post('/attendance/schedules', [PersonnelAttendanceController::class, 'assignSchedule'])->name('attendance.schedules.assign');
    Route::post('/attendance/requests/{id}/resolve', [PersonnelAttendanceController::class, 'resolveRequest'])->name('attendance.requests.resolve');
    Route::post('/personnel', [AdminPersonnelController::class, 'store'])->name('personnel.store');
    Route::patch('/personnel/{id}/role', [AdminPersonnelController::class, 'updateRole'])->name('personnel.role.update');
    Route::patch('/personnel/{id}/information', [AdminPersonnelController::class, 'updateInformation'])->name('personnel.information.update');
    Route::patch('/personnel/{id}/archive', [AdminPersonnelController::class, 'archive'])->name('personnel.archive');

    Route::get('/view-id/registration/{registration}', [VerificationController::class, 'viewRegistrationId'])
        ->name('view-registration-id');
    Route::get('/view-id/resident/{resident}', [VerificationController::class, 'viewResidentId'])
        ->name('view-resident-id');

    Route::prefix('verifications')->name('verifications.')->group(function () {
        Route::get('/', [VerificationController::class, 'index'])->name('index');
        Route::get('/{user}', [VerificationController::class, 'show'])->name('show');
        Route::post('/{user}/approve', [VerificationController::class, 'approve'])->name('approve');
        Route::post('/{user}/reject', [VerificationController::class, 'reject'])->name('reject');
    });

    Route::get('/profile-edits', [ProfileEditController::class, 'index'])->name('profile-edits.index');
    Route::post('/profile-edits/{id}/approve', [ProfileEditController::class, 'approve'])->name('profile-edits.approve');
    Route::post('/profile-edits/{id}/reject', [ProfileEditController::class, 'reject'])->name('profile-edits.reject');

    Route::get('/residents', [ResidentController::class, 'index'])->name('residents.index');
    Route::get('/civic-recognition', [ResidentController::class, 'civicRecognition'])->name('civic-recognition.index');
    Route::get('/civic-recognition/{userId}/certificate', [ResidentController::class, 'civicCertificate'])->name('civic-recognition.certificate');
    Route::post('/residents', [ResidentController::class, 'store'])->name('residents.store');
    Route::post('/residents/import-csv', [ResidentController::class, 'importCsv'])->name('residents.import-csv');
    Route::get('/residents/{user}', [ResidentController::class, 'show'])->name('residents.show');
    Route::put('/residents/{user}', [ResidentController::class, 'update'])->name('residents.update');
    Route::post('/residents/{user}/suspend', [ResidentController::class, 'suspend'])->name('residents.suspend');
    Route::post('/residents/{user}/reinstate', [ResidentController::class, 'reinstate'])->name('residents.reinstate');
    Route::post('/residents/{user}/message', [ResidentController::class, 'message'])->name('residents.message');
    Route::post('/residents/{user}/documents', [ResidentController::class, 'uploadDocument'])->name('residents.documents.upload');

    Route::get('/blotters', [BlotterController::class, 'index'])->name('blotters.index');
    Route::get('/blotters/{blotter}', [BlotterController::class, 'show'])->name('blotters.show');
    Route::post('/blotters/{blotter}/approve', [BlotterController::class, 'approve'])->name('blotters.approve');

    Route::get('/calendar', [CalendarController::class, 'index'])->name('calendar');

    Route::get('/announcements', [AnnouncementController::class, 'index'])->name('announcements.index');
    Route::get('/announcements/create', [AnnouncementController::class, 'create'])->name('announcements.create');
    Route::post('/announcements', [AnnouncementController::class, 'store'])->name('announcements.store');
    Route::get('/announcements/{announcement}/edit', [AnnouncementController::class, 'edit'])->name('announcements.edit');
    Route::put('/announcements/{announcement}', [AnnouncementController::class, 'update'])->name('announcements.update');
    Route::delete('/announcements/{announcement}', [AnnouncementController::class, 'destroy'])->name('announcements.destroy');

    Route::get('/documents', [DocumentController::class, 'index'])->name('documents.index');
    Route::post('/documents/signature', [DocumentController::class, 'storeSignature'])->name('documents.signature');
    Route::get('/documents/templates/create', [DocumentController::class, 'create'])->name('documents.create');
    Route::post('/documents/templates', [DocumentController::class, 'store'])->name('documents.store');
    Route::get('/documents/templates/{template}/edit', [DocumentController::class, 'edit'])->name('documents.edit');
    Route::put('/documents/templates/{template}', [DocumentController::class, 'update'])->name('documents.update');
    Route::delete('/documents/templates/{template}', [DocumentController::class, 'destroy'])->name('documents.destroy');
    Route::get('/documents/requests/{documentRequest}', [DocumentController::class, 'show'])->name('documents.requests.show');
    Route::post('/documents/requests/{documentRequest}/status', [DocumentController::class, 'updateStatus'])->name('documents.requests.status');

    Route::get('/library', [LibraryController::class, 'index'])->name('library.index');
    Route::post('/library', [LibraryController::class, 'store'])->name('library.store');
    Route::get('/library/{id}/edit', [LibraryController::class, 'edit'])->name('library.edit');
    Route::put('/library/{id}', [LibraryController::class, 'update'])->name('library.update');
    Route::delete('/library/{id}', [LibraryController::class, 'destroy'])->name('library.destroy');

    Route::get('/audit', [AuditLogController::class, 'index'])->name('audit');
    Route::get('/login-activity', [LoginActivityController::class, 'index'])->name('login-activity');
    Route::get('/audit-logs', [AuditLogController::class, 'index'])->name('audit-logs');

    Route::get('/settings', [SettingsController::class, 'edit'])->name('settings');
    Route::put('/settings/profile', [SettingsController::class, 'updateProfile'])->name('settings.profile');

    Route::post('/settings/security/request-otp', [SettingsController::class, 'sendOtp'])->name('settings.security.request_otp');
    Route::post('/settings/security/request-clearance', [SettingsController::class, 'requestClearanceKey'])->name('settings.security.request_clearance');

    Route::put('/settings/security', [SettingsController::class, 'updateSecurity'])->name('settings.security');
});
