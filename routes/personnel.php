<?php

use App\Http\Controllers\Personnel\CalendarController;
use App\Http\Controllers\Personnel\MissionController;
use App\Http\Controllers\Personnel\NotificationController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Personnel routes (Blueprint §7.2)
|--------------------------------------------------------------------------
*/

Route::prefix('personnel')->name('personnel.')->middleware(['auth', 'role:personnel'])->group(function () {
    Route::get('/calendar', [CalendarController::class, 'index'])->name('calendar');
    Route::get('/missions', [MissionController::class, 'index'])->name('missions.index');
    Route::get('/missions/{mission}', [MissionController::class, 'show'])->name('missions.show');
    Route::post('/missions/{mission}/turnover', [MissionController::class, 'turnover'])->name('missions.turnover');
    Route::post('/missions/{mission}/review-request', [MissionController::class, 'requestConcernReview'])->name('missions.review-request');
    Route::patch('/missions/{mission}/status', [MissionController::class, 'updateStatus'])->name('missions.status');
    Route::patch('/missions/{mission}/checklist', [MissionController::class, 'toggleChecklist'])->name('missions.checklist');
    Route::get('/missions/{mission}/proof', [MissionController::class, 'proofForm'])->name('missions.proof');
    Route::get('/missions/{mission}/proof/status', [MissionController::class, 'proofStatus'])->name('missions.proof.status');
    Route::post('/missions/{mission}/proof', [MissionController::class, 'storeProof'])->name('missions.proof.store');
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
});
