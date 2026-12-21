<?php

namespace App\Http\Controllers\Edition;

use App\Auth\Role;
use App\Branding\Branding;
use App\Branding\BrandPictureRefused;
use App\Branding\BrandPictures;
use App\Branding\BrandSettings;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The Branding page: the product's name, the organisation on letters, its colours, font and pictures.
 * Administrators only. Defaults come from config hr.brand.
 */
class BrandingController extends Controller
{
    public function edit(Request $request, Branding $brand): View
    {
        $this->authorizeAdministrator($request);

        return view('edition.branding', [
            'values' => $brand->formValues(),
            'brand' => $brand,
            'fonts' => Branding::FONTS,
            'timezones' => timezone_identifiers_list(),
            'pictures' => [
                'logo_lockup' => ['label' => 'Logo for dark backgrounds', 'hint' => 'White or light, shown in the sidebar and on the sign-in page.', 'url' => $brand->logoLockupUrl(), 'own' => $brand->uploaded('logo_lockup') !== null, 'dark' => true],
                'logo_lockup_on_light' => ['label' => 'Logo for light backgrounds', 'hint' => 'Printed at the top of letters and shown on white pages.', 'url' => $brand->logoLockupOnLightUrl(), 'own' => $brand->uploaded('logo_lockup_on_light') !== null, 'dark' => false],
                'logo_mark' => ['label' => 'Small mark', 'hint' => 'Shown when the sidebar is folded.', 'url' => $brand->logoMarkUrl(), 'own' => $brand->uploaded('logo_mark') !== null, 'dark' => true],
                'favicon' => ['label' => 'Browser icon', 'hint' => 'Square, at least 192 pixels.', 'url' => (string) $brand->faviconUrl(), 'own' => $brand->uploaded('favicon') !== null, 'dark' => false],
            ],
        ]);
    }

    public function update(Request $request, BrandSettings $settings): RedirectResponse
    {
        $this->authorizeAdministrator($request);

        $rules = [];
        foreach (BrandSettings::TEXT as $key => $max) {
            $rules[$key] = ['nullable', 'string', 'max:'.$max];
        }
        $rules['product_name'] = ['required', 'string', 'max:'.BrandSettings::TEXT['product_name']];
        $rules['organisation_name'] = ['required', 'string', 'max:'.BrandSettings::TEXT['organisation_name']];
        $rules['website'] = ['nullable', 'string', 'max:'.BrandSettings::TEXT['website'], 'regex:/\A(https?:\/\/)?[A-Za-z0-9.\-\/]+\z/'];
        $rules['support_email'] = ['nullable', 'email', 'max:'.BrandSettings::TEXT['support_email']];
        foreach (BrandSettings::COLOURS as $colour) {
            $rules['colours.'.$colour] = ['required', 'regex:/\A#[0-9a-fA-F]{6}\z/'];
        }
        $rules['font_family'] = ['required', Rule::in(Branding::FONTS)];
        $rules['timezone'] = ['required', 'timezone:all'];
        foreach (Branding::IMAGES as $image) {
            $rules[$image] = ['nullable', 'file', 'max:'.BrandPictures::MAX_KILOBYTES, 'mimes:png,jpg,jpeg,webp', 'mimetypes:image/png,image/jpeg,image/webp'];
        }
        $rules['remove'] = ['nullable', 'array'];
        $rules['remove.*'] = [Rule::in(Branding::IMAGES)];

        $values = $request->validate($rules, [
            '*.mimes' => 'Use a PNG, JPEG or WEBP picture. SVG and other files are not accepted.',
            '*.mimetypes' => 'Use a PNG, JPEG or WEBP picture. SVG and other files are not accepted.',
            '*.max' => 'Keep this shorter, or the picture under 2 MB.',
            'colours.*.regex' => 'Choose a colour.',
            'website.regex' => 'Give the website as an address, such as example.com.',
        ]);

        $images = array_filter(
            array_map(fn (string $image): mixed => $request->file($image), array_combine(Branding::IMAGES, Branding::IMAGES)),
            fn (mixed $file): bool => $file instanceof UploadedFile,
        );

        try {
            $settings->save($values, $images, array_values((array) ($values['remove'] ?? [])), $request->user());
        } catch (BrandPictureRefused $refused) {
            throw ValidationException::withMessages([array_key_first($images) ?? 'logo_lockup' => $refused->getMessage()]);
        }

        return redirect()->route('hr.branding.edit')->with('status', 'The branding is saved. Everyone sees it on their next page.');
    }

    private function authorizeAdministrator(Request $request): void
    {
        abort_unless($request->user()?->role === Role::Administrator, 403);
    }
}
