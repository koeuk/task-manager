<?php

use App\Http\Controllers\SpaController;
use Illuminate\Support\Facades\Route;

// The API lives in routes/api.php (/api/*), the API docs at /docs (Scribe) and
// the health check at /up. Every other page URL belongs to the Angular app —
// including /admin/..., which is a role-guarded area inside that same app.
// Paths owned by the backend are excluded so an unknown /api/... still gets
// Laravel's JSON 404 instead of HTML.
Route::get('/{path?}', SpaController::class)
    ->where('path', '^(?!(api|docs|sanctum|storage|up)(/|$)).*');
