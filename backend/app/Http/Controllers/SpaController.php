<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * Serves the two Angular builds from public/:
 *
 *   public/app/    user app     (npm run build in frontend/user/)   -> every path not claimed below
 *   public/admin/  admin panel  (npm run build in frontend/admin/)  -> /admin/...
 *
 * The web server hands out the hashed JS/CSS files directly; only "page" URLs
 * (deep links such as /projects/9 or /admin/users) reach Laravel, which answers
 * with the app's index.html so the Angular router can take over.
 */
class SpaController extends Controller
{
    public function user(): Response
    {
        return $this->index(public_path('app/index.html'), 'frontend/user/');
    }

    public function admin(): Response
    {
        return $this->index(public_path('admin/index.html'), 'frontend/admin/');
    }

    private function index(string $path, string $sourceDir): Response
    {
        if (! is_file($path)) {
            return response(
                "Frontend not built yet. Run `npm run build` in {$sourceDir}.",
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
