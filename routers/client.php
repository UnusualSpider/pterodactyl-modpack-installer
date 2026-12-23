<?php

use Illuminate\Support\Facades\Route;
use Pterodactyl\BlueprintFramework\Extensions\modpackinstaller\ModpackController;

Route::get('/providers', [ModpackController::class, 'providers']);
Route::get('/search', [ModpackController::class, 'search']);
Route::get('/project/{projectId}/versions', [ModpackController::class, 'versions']);
Route::get('/servers/{serverId}/installed', [ModpackController::class, 'installed']);
Route::get('/servers/{serverId}/status', [ModpackController::class, 'status']);
Route::post('/servers/{serverId}/install', [ModpackController::class, 'install']);
