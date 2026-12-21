<?php

namespace App\Http\Controllers\Edition;

use App\Branding\Branding;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The brand's web app manifest and uploaded pictures, without a sign-in (the sign-in page shows them). Both addresses
 * have no file extension on purpose: a web server may answer URLs ending in .webmanifest or .png as static files and
 * never hand them to the application.
 */
class BrandAssetController extends Controller
{
    public function manifest(Branding $brand): JsonResponse
    {
        $icon = $brand->appIconUrl();
        $iconType = str_starts_with($icon, 'data:image/svg') ? 'image/svg+xml' : 'image/png';
        $home = route('hr.index');

        return response()->json([
            'id' => $home,
            'name' => $brand->productName(),
            'short_name' => $brand->shortName(),
            'description' => $brand->description(),
            'start_url' => $home,
            'scope' => url('/').'/',
            'display' => 'standalone',
            'display_override' => ['standalone', 'minimal-ui'],
            'orientation' => 'any',
            'background_color' => $brand->colours()['sidebar'] ?? '#090d16',
            'theme_color' => $brand->themeColour(),
            'categories' => ['business', 'productivity'],
            'icons' => [
                ['src' => $icon, 'sizes' => '192x192', 'type' => $iconType, 'purpose' => 'any'],
                ['src' => $icon, 'sizes' => '512x512', 'type' => $iconType, 'purpose' => 'any'],
            ],
        ], 200, ['Content-Type' => 'application/manifest+json', 'X-Content-Type-Options' => 'nosniff'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** One uploaded brand picture (Branding::IMAGES, dashed), as the PNG it was redrawn to on upload; 404 when none. */
    public function image(Request $request, Branding $brand, string $image): Response
    {
        $key = str_replace('-', '_', $image);
        abort_unless(in_array($key, Branding::IMAGES, true), 404);

        $file = $brand->uploaded($key);
        abort_if($file === null, 404);

        $response = new BinaryFileResponse($file, 200, ['Content-Type' => 'image/png', 'X-Content-Type-Options' => 'nosniff'], false);
        $response->setPublic();
        $response->setMaxAge(86400);
        $response->setEtag(sha1($file.'|'.(string) @filemtime($file)));
        $response->isNotModified($request);

        return $response;
    }
}
