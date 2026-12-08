<?php

use App\Http\Controllers\Api\LegacyApiController;
use App\Http\Controllers\Api\V2\ExtensionAuthController;
use App\Http\Controllers\Api\V2\VaultApiController;
use Illuminate\Support\Facades\Route;

// API v1 (extension 1.x) : fermée, elle exigeait le master password côté serveur.
Route::post('/auth/login', [LegacyApiController::class, 'gone']);
Route::post('/auth/extension/echanger-code', [LegacyApiController::class, 'gone']);
Route::get('/profil', [LegacyApiController::class, 'gone']);
Route::get('/auth/oauth-data', [LegacyApiController::class, 'gone']);
Route::get('/services', [LegacyApiController::class, 'gone']);
Route::post('/auth/logout', [LegacyApiController::class, 'logout'])->middleware('auth:sanctum');

/*
| API v2 — zero-knowledge (docs/ZERO_KNOWLEDGE.md). Le master password n'y transite jamais :
| mot de passe du compte ou OAuth → second facteur → preuve du master password → données chiffrées.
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
