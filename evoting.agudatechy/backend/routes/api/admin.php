<?php

/*
| Platform owner (Admin page). Loaded by routes/api.php inside the signed-in group,
| under the /api/admin prefix and the superadmin middleware.
*/

use App\Http\Controllers\Api\PlatformAdminController;
use Illuminate\Support\Facades\Route;

Route::get('overview', [PlatformAdminController::class, 'overview']);
Route::get('users', [PlatformAdminController::class, 'users']);
Route::post('users/{user}/suspend', [PlatformAdminController::class, 'suspend']);
Route::post('users/{user}/unsuspend', [PlatformAdminController::class, 'unsuspend']);
// New accounts can create events once approved.
Route::post('users/{user}/approval', [PlatformAdminController::class, 'setApproval']);
Route::post('users/{user}/validity', [PlatformAdminController::class, 'extendAccess']);
Route::get('events', [PlatformAdminController::class, 'events']);
// The bin: deleted events, restorable for 30 days.
Route::get('deleted-events', [PlatformAdminController::class, 'deletedEvents']);
Route::post('deleted-events/{id}/restore', [PlatformAdminController::class, 'restoreEvent'])->whereNumber('id');
Route::delete('deleted-events/{id}', [PlatformAdminController::class, 'purgeEvent'])->whereNumber('id');
Route::get('logs', [PlatformAdminController::class, 'logs']);
Route::get('health', [PlatformAdminController::class, 'health']);
Route::post('health/failed-jobs/{uuid}/retry', [PlatformAdminController::class, 'retryFailedJob']);
Route::delete('health/failed-jobs/{uuid}', [PlatformAdminController::class, 'forgetFailedJob']);
