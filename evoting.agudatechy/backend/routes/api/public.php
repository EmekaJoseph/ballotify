<?php

/*
| Public pages (no sign-in): ballots, voting, results, nominations,
| candidate self-service, certificate checks. Loaded by routes/api.php under /api/public.
*/

use App\Http\Controllers\Api\CertificateController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\FloorBallotController;
use App\Http\Controllers\Api\NominationController;
use App\Http\Controllers\Api\VoteController;
use App\Http\Controllers\Api\VoterController;
use Illuminate\Support\Facades\Route;

Route::get('events/{token}', [EventController::class, 'publicShow'])->middleware('throttle:public');
Route::get('events/{token}/results', [EventController::class, 'results'])->middleware('throttle:public');

// Voting with a code ('voting' limiter: per-IP flood ceiling + per-code limit; wrong codes: App\Support\CodeGuard).
Route::post('events/{token}/code/validate', [VoterController::class, 'validateCode'])->middleware('throttle:voting');
Route::get('events/{token}/candidates/{candidate}/photo', [EventController::class, 'candidatePhoto'])->whereNumber('candidate')->middleware('throttle:photos');
Route::post('events/{token}/vote', [VoteController::class, 'store'])->middleware('throttle:voting');
Route::post('events/{token}/receipt', [EventController::class, 'checkReceipt'])->middleware('throttle:voting');

// Nominations
Route::get('events/{token}/nominations', [NominationController::class, 'form'])->middleware('throttle:public');
// The whole form at once (every category, several names each).
Route::post('events/{token}/nominations/batch', [NominationController::class, 'storeMany'])->middleware('throttle:20,1');

// Floor elections: the meeting state (polled by every phone), checking a code, voting.
Route::get('floor/{token}', [FloorBallotController::class, 'state'])->middleware('throttle:floor');
Route::post('floor/{token}/code', [FloorBallotController::class, 'code'])->middleware('throttle:voting');
Route::post('floor/{token}/vote', [FloorBallotController::class, 'vote'])->middleware('throttle:voting');
Route::post('floor/{token}/nominate', [FloorBallotController::class, 'nominate'])->middleware('throttle:voting');

// Results certificates
Route::get('certificates/{serial}', [CertificateController::class, 'verify'])->middleware('throttle:public');
