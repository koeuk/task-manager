<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\FileCleanup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BrandingController extends Controller
{
    public function show()
    {
        $branding = DB::table('app_branding')->where('id', 1)->first();

        return response()->json([
            'appLogo' => $this->resolveLogoUrl($branding),
            'appName' => $branding->app_name ?? 'Task Manager',
            'accent' => $branding->accent ?? null,
            'background' => $branding->background ?? null,
        ]);
    }

    public function updateName(Request $request)
    {
        $data = $request->validate(['appName' => 'required|string|max:100']);
        DB::table('app_branding')->insertOrIgnore(['id' => 1, 'logo' => '']);
        DB::table('app_branding')->where('id', 1)->update(['app_name' => $data['appName']]);

        return $this->show();
    }

    /** Set the colors everyone sees. Either one can be sent alone. */
    public function updateColors(Request $request)
    {
        $colors = $request->validate([
            'accent' => ['required_without:background', 'string', 'regex:/^#[0-9a-f]{6}$/iD'],
            'background' => ['required_without:accent', 'string', 'regex:/^#[0-9a-f]{6}$/iD'],
        ]);
        DB::table('app_branding')->insertOrIgnore(['id' => 1, 'logo' => '']);
        DB::table('app_branding')->where('id', 1)->update($colors);

        return $this->show();
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'appLogo' => 'present|nullable|string|max:700000',
            'onlyIfUnconfigured' => 'sometimes|boolean',
        ]);
        $logo = $data['appLogo'] ?? '';
        if ($logo !== '') {
            $valid = preg_match('#^data:image/(png|jpeg|gif|webp|svg\+xml);base64,([A-Za-z0-9+/=]+)$#D', $logo, $matches);
            $bytes = $valid ? base64_decode($matches[2], true) : false;
            $valid = $bytes !== false && strlen($bytes) <= 512 * 1024;
            if ($valid && $matches[1] === 'svg+xml') {
                $valid = $this->validSvg($bytes);
            } elseif ($valid) {
                $image = @getimagesizefromstring($bytes);
                $valid = $image && $image['mime'] === 'image/'.$matches[1];
            }
            if (! $valid) {
                throw ValidationException::withMessages(['appLogo' => 'Choose a valid PNG, JPEG, GIF, WebP, or SVG logo under 512 KB.']);
            }
        }
        $onlyIfUnconfigured = $data['onlyIfUnconfigured'] ?? false;
        if ($onlyIfUnconfigured && DB::table('app_branding')->where('id', 1)->exists()) {
            return $this->show();
        }

        $disk = null;
        $path = null;
        if ($logo !== '') {
            $disk = config('uploads.logo_disk');
            $extension = $matches[1] === 'svg+xml' ? 'svg' : $matches[1];
            $path = 'logos/'.Str::uuid().'.'.$extension;
            $stored = Storage::disk($disk)->put($path, $bytes, ['visibility' => 'public', 'mimetype' => 'image/'.$matches[1]]);
            abort_unless($stored, 500, 'Could not save the logo. Please try again.');
            try {
                $logo = url(Storage::disk($disk)->url($path));
            } catch (\Throwable $error) {
                FileCleanup::schedule([$disk => [$path]]);
                throw $error;
            }
        }

        try {
            $logo = DB::transaction(function () use ($logo, $disk, $path, $onlyIfUnconfigured) {
                // Insert and lock the singleton so concurrent first uploads and
                // browser-only migrations cannot overwrite configured branding.
                $created = DB::table('app_branding')->insertOrIgnore(['id' => 1, 'logo' => '']);
                $previous = DB::table('app_branding')->where('id', 1)->lockForUpdate()->first();
                if ($onlyIfUnconfigured && ! $created) {
                    if ($disk && $path) {
                        FileCleanup::schedule([$disk => [$path]]);
                    }

                    return $this->resolveLogoUrl($previous);
                }
                DB::table('app_branding')->where('id', 1)->update(['logo' => $logo, 'disk' => $disk, 'path' => $path]);
                if ($previous->disk && $previous->path) {
                    FileCleanup::schedule([$previous->disk => [$previous->path]]);
                }

                return $logo;
            });
        } catch (\Throwable $error) {
            if ($disk && $path) {
                FileCleanup::schedule([$disk => [$path]]);
            }
            throw $error;
        }

        return response()->json(['appLogo' => $logo]);
    }

    /** Resolve the effective public URL for a stored branding row. */
    private function resolveLogoUrl(?object $branding): ?string
    {
        if (! $branding) {
            return null;
        }
        // Re-derive local public disk URLs from the active request host/port so
        // non-default ports (e.g. localhost:8000) and stale DB URLs still load.
        if ($branding->disk === 'public' && $branding->path) {
            return url(Storage::disk('public')->url($branding->path));
        }

        return $branding->logo;
    }

    private function validSvg(string $bytes): bool
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $bytes)) {
            return false;
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new \DOMDocument;
            if (! $document->loadXML($bytes, LIBXML_NONET) || $document->documentElement?->localName !== 'svg') {
                return false;
            }
            foreach ($document->getElementsByTagName('*') as $element) {
                if (in_array(strtolower($element->localName), ['script', 'foreignobject', 'style'], true)) {
                    return false;
                }
                foreach ($element->attributes as $attribute) {
                    if (str_starts_with(strtolower($attribute->localName), 'on')
                        || ($attribute->localName === 'href' && ! str_starts_with($attribute->value, '#'))
                        || preg_match('/url\(\s*[\'"]?(?!#)/i', $attribute->value)) {
                        return false;
                    }
                }
            }

            return true;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
