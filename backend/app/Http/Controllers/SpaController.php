<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * Serves the Angular build from public/app/ (`npm run build` in frontend/).
 *
 * The web server hands out the hashed JS/CSS files directly; only "page" URLs
 * (deep links such as /projects/9 or /admin/users) reach Laravel, which answers
 * with index.html so the Angular router can take over. The admin area is part
 * of the same app and is protected by role on the client and by the IsAdmin
 * middleware on /api/admin/*.
 */
class SpaController extends Controller
{
    public function __invoke(): Response
    {
        $path = public_path('app/index.html');

        if (! is_file($path)) {
            return response(
                'Frontend not built yet. Run `npm run build` in frontend/.',
                503,
                ['Content-Type' => 'text/plain']
            );
        }

        // index.html must never be cached, or a deploy keeps serving the old
        // bundle names. The hashed bundles it points at are safe to cache.
        return response(file_get_contents($path), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
        ]);
    }
}
