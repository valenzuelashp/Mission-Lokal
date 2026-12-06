<?php

use App\Http\Controllers\Personnel\CalendarController;
use App\Http\Controllers\Personnel\AttendanceController;
use App\Http\Controllers\Personnel\MissionController;
use App\Http\Controllers\Personnel\NotificationController;
use App\Http\Controllers\ExternalAgencyReferralController;
use App\Http\Controllers\MissionChecklistController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Personnel routes (Blueprint §7.2)
|--------------------------------------------------------------------------
*/

Route::prefix('personnel')->name('personnel.')->middleware(['auth', 'role:personnel'])->group(function () {
    Route::get('/calendar', [CalendarController::class, 'index'])->name('calendar');
    Route::get('/attendance', [AttendanceController::class, 'index'])->name('attendance');
    Route::post('/attendance/check-in', [AttendanceController::class, 'checkIn'])->name('attendance.check-in');
    Route::post('/attendance/check-out', [AttendanceController::class, 'checkOut'])->name('attendance.check-out');
    Route::post('/attendance/schedule-requests', [AttendanceController::class, 'requestScheduleChange'])->name('attendance.schedule-requests.store');
    Route::get('/missions', [MissionController::class, 'index'])->name('missions.index');
    Route::get('/missions/{mission}', [MissionController::class, 'show'])->name('missions.show');
    Route::post('/missions/{mission}/turnover', [MissionController::class, 'turnover'])->name('missions.turnover');
    Route::post('/missions/{mission}/review-request', [MissionController::class, 'requestConcernReview'])->name('missions.review-request');
    Route::post('/missions/{mission}/external-referrals', [ExternalAgencyReferralController::class, 'store'])->name('missions.external-referrals.store');
    Route::post('/missions/{mission}/external-referrals/{referral}/updates', [ExternalAgencyReferralController::class, 'addUpdate'])->name('missions.external-referrals.updates.store');
    Route::post('/missions/{mission}/checklist-items', [MissionChecklistController::class, 'storePolicyItem'])->name('missions.checklist-items.store');
    Route::patch('/missions/{mission}/status', [MissionController::class, 'updateStatus'])->name('missions.status');
    Route::patch('/missions/{mission}/checklist', [MissionController::class, 'toggleChecklist'])->name('missions.checklist');
    Route::get('/missions/{mission}/proof', [MissionController::class, 'proofForm'])->name('missions.proof');
    Route::get('/missions/{mission}/proof/edit', [MissionController::class, 'editProof'])->name('missions.proof.edit');
    Route::patch('/missions/{mission}/proof', [MissionController::class, 'updateProof'])->name('missions.proof.update');
    Route::get('/missions/{mission}/proof/status', [MissionController::class, 'proofStatus'])->name('missions.proof.status');
    Route::post('/missions/{mission}/proof', [MissionController::class, 'storeProof'])->name('missions.proof.store');
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
});
