<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\JournalController;
use App\Http\Controllers\Api\PassageController;
use App\Http\Controllers\Api\RdvMobileController;
use App\Http\Controllers\Api\ScanController;
use App\Http\Controllers\Api\SupervisionController;
use App\Http\Controllers\PlaceAutocompleteController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

// Autocomplete (proxy serveur vers Google Places, clé jamais exposée).
Route::get('/places/cities', [PlaceAutocompleteController::class, 'cities'])
    ->middleware('throttle:places')
    ->name('places.cities');

Route::get('/places/addresses', [PlaceAutocompleteController::class, 'addresses'])
    ->middleware('throttle:places')
    ->name('places.addresses');

// API mobile : login, scan en lecture seule et logout.
Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:10,1')
        ->name('login');
    Route::post('/mot-de-passe', [AuthController::class, 'changeProvisionalPassword'])
        ->middleware('throttle:10,1')
        ->name('password.provisional');

    Route::middleware(['auth:sanctum', 'mobile'])->group(function () {
        Route::get('/session', [AuthController::class, 'session'])
            ->middleware('throttle:60,1')
            ->name('session');
        Route::post('/password', [AuthController::class, 'changePassword'])
            ->middleware('throttle:10,1')
            ->name('password.change');
        Route::post('/scan', [ScanController::class, 'scan'])
            ->middleware('throttle:mobile-scan')
            ->name('scan');
        Route::post('/passages/{id}/events', [PassageController::class, 'store'])
            ->middleware('throttle:60,1')
            ->name('passages.events.store');
        Route::get('/rdv', [RdvMobileController::class, 'index'])
            ->middleware('throttle:60,1')
            ->name('rdv.index');
        Route::get('/supervision', [SupervisionController::class, 'index'])
            ->middleware('throttle:60,1')
            ->name('supervision.index');
        Route::get('/journal', [JournalController::class, 'index'])
            ->middleware('throttle:60,1')
            ->name('journal.index');
        Route::post('/logout', [AuthController::class, 'logout'])
            ->middleware('throttle:60,1')
            ->name('logout');
    });

    // Scan avec documents filtrés par rôle et poste : les agents de guérite
    // sont autorisés ici uniquement, pas sur les autres routes mobile.
    Route::post('/scan/documents', [ScanController::class, 'documents'])
        ->middleware(['auth:sanctum', 'mobile:admin,admin_terminal,guerite', 'throttle:mobile-scan'])
        ->name('scan.documents');
    Route::post('/scan/documents/{document}/content', [ScanController::class, 'content'])
        ->whereNumber('document')
        ->middleware(['auth:sanctum', 'mobile:admin,admin_terminal,guerite', 'throttle:60,1'])
        ->name('scan.documents.content');
});
