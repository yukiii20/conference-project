<?php

use App\Http\Controllers\LegacyApiBridgeController;
use App\Http\Middleware\RunAfterResponse;
use Illuminate\Support\Facades\Route;

// This service only serves the API and /files routes. Sending every request
// through one Laravel route lets the compatibility kernel preserve Express's
// case-insensitive matching, trailing-slash behavior, route order and HTML 404.
// Port module routes into Laravel ahead of this bridge during later phases.
Route::any('/{path?}', LegacyApiBridgeController::class)
    ->where('path', '.*')
    ->middleware(RunAfterResponse::class);
