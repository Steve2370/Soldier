
<?php

use App\Http\Controllers\Api\AuthApiController;
use App\Http\Controllers\Api\ServicesApiController;
use App\Http\Controllers\Api\V2\ExtensionAuthController;
use App\Http\Controllers\Api\V2\VaultApiController;
use Illuminate\Support\Facades\Route;

Route::post('/auth/login', [AuthApiController::class, 'login']);
Route::post('/auth/extension/echanger-code', [AuthApiController::class, 'echangerCodeExtension'])
    ->middleware('throttle:60,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/profil', [AuthApiController::class, 'profil']);
    Route::post('/auth/logout', [AuthApiController::class, 'logout']);
    Route::get('/auth/oauth-data', [AuthApiController::class, 'oauthData'])
        ->middleware('abilities:read:services');
    Route::get('/services', [ServicesApiController::class, 'index'])
        ->middleware('abilities:read:services');
});

/*
| API v2 — zero-knowledge (docs/ZERO_KNOWLEDGE.md). Le master password n'y transite jamais :
| mot de passe du compte ou OAuth → second facteur → preuve du master password → données chiffrées.
| L'API v1 ci-dessus reste en service pour l'extension 1.x jusqu'à l'étape 5.
*/
Route::prefix('v2')->group(function () {
    Route::post('/auth/login', [ExtensionAuthController::class, 'login'])->middleware('throttle:vault-login');
    Route::post('/auth/extension/echanger-code', [ExtensionAuthController::class, 'echangerCode'])->middleware('throttle:60,1');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/auth/mfa', [ExtensionAuthController::class, 'mfa'])->middleware(['abilities:auth:mfa', 'throttle:mfa']);
        Route::post('/vault/unlock', [ExtensionAuthController::class, 'unlock'])->middleware(['abilities:vault:unlock', 'throttle:vault-unlock']);
        Route::get('/vault', [VaultApiController::class, 'index'])->middleware('abilities:read:services');
    });
});
