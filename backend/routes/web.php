<?php

use App\Http\Controllers\SpaController;
use Illuminate\Support\Facades\Route;

// The API lives in routes/api.php (/api/*), the API docs at /docs (Scribe) and
// the health check at /up. Everything else is one of the two Angular apps.

// Admin panel: /admin and any deep link under it.
Route::get('/admin/{path?}', [SpaController::class, 'admin'])->where('path', '.*');

// User app: every remaining page URL. Paths owned by the backend are excluded
// so an unknown /api/... still gets Laravel's JSON 404 instead of HTML.
Route::get('/{path?}', [SpaController::class, 'user'])
    ->where('path', '^(?!(api|docs|sanctum|storage|up)(/|$)).*');
