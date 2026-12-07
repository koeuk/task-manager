<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BrandingController extends Controller
{
    public function show()
    {
        return response()->json(['appLogo' => DB::table('app_branding')->where('id', 1)->value('logo')]);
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
        if ($data['onlyIfUnconfigured'] ?? false) {
            DB::table('app_branding')->insertOrIgnore(['id' => 1, 'logo' => $logo]);

            return $this->show();
        }
        DB::table('app_branding')->updateOrInsert(['id' => 1], ['logo' => $logo]);

        return response()->json(['appLogo' => $logo]);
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
