<?php

namespace App\Branding;

use App\Audit\AuditLogger;
use App\Models\User;
use App\Settings\SettingsStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Saves what an administrator chose on the Branding page into the setting "brand" (SettingsStore, which
 * writes the before and after to the audit log), and keeps the uploaded pictures. Every picture is redrawn as a PNG by
 * BrandPictures::normalise before it is stored, so what is kept is never the file as sent; SVG is never accepted.
 * The sender's address is not here: it stays in config (Branding::mailFromAddress).
 */
final class BrandSettings
{
    /** Text values the page edits, with their longest length. */
    public const TEXT = [
        'product_name' => 60,
        'short_name' => 30,
        'product_word' => 20,
        'organisation_name' => 120,
        'organisation_address' => 500,
        'letterhead_address' => 120,
        'website' => 120,
        'support_email' => 160,
        'mail_from_name' => 60,
        'tagline' => 80,
        'tagline_detail' => 160,
    ];

    /** The colours the page edits; the rest of the palette is worked out from them. */
    public const COLOURS = ['primary', 'secondary', 'accent', 'sidebar'];

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly Branding $brand,
        private readonly BrandPictures $pictures,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Saves the brand. Pictures not given keep what was saved; those named in $remove go back to the default.
     *
     * @param  array<string, mixed>  $values  Validated text values, 'colours', 'font_family' and 'timezone'.
     * @param  array<string, UploadedFile>  $images  New pictures by Branding::IMAGES key.
     * @param  list<string>  $remove  Branding::IMAGES keys to remove.
     *
     * @throws BrandPictureRefused when a picture cannot be read as a PNG, JPEG or WEBP picture.
     */
    public function save(array $values, array $images, array $remove, User $actor): void
    {
        $before = $this->brand->saved();
        $record = [];

        foreach (array_keys(self::TEXT) as $key) {
            $record[$key] = trim((string) ($values[$key] ?? ''));
        }
        $record['organisation_address'] = array_values(array_filter(array_map('trim', preg_split('/\R/', $record['organisation_address']) ?: []), fn (string $line): bool => $line !== ''));
        $record['website_url'] = $record['website'] === '' ? '' : 'https://'.preg_replace('#\Ahttps?://#i', '', $record['website']);
        $record['website'] = (string) preg_replace('#\Ahttps?://#i', '', $record['website']);
        $record['font_family'] = in_array($values['font_family'] ?? null, Branding::FONTS, true) ? $values['font_family'] : 'Asap';
        $record['timezone'] = in_array($values['timezone'] ?? null, timezone_identifiers_list(), true) ? $values['timezone'] : 'Asia/Dubai';
        $record['colours'] = self::palette((array) ($values['colours'] ?? []));

        $stored = is_array($before['images'] ?? null) ? $before['images'] : [];
        $replaced = [];
        foreach ($images as $key => $file) {
            if (! in_array($key, Branding::IMAGES, true)) {
                continue;
            }
            $png = $this->pictures->normalise((string) file_get_contents($file->getRealPath()));
            if ($png === null) {
                throw new BrandPictureRefused('This file could not be read as a picture. Save it again as PNG, JPEG or WEBP and upload that.');
            }
            $path = Branding::DIRECTORY.'/'.str_replace('_', '-', $key).'-'.Str::lower(Str::random(20)).'.png';
            Storage::disk(Branding::DISK)->put($path, $png);
            $replaced[] = $stored[$key] ?? null;
            $stored[$key] = $path;
        }
        foreach ($remove as $key) {
            if (in_array($key, Branding::IMAGES, true) && ! isset($images[$key])) {
                $replaced[] = $stored[$key] ?? null;
                unset($stored[$key]);
            }
        }
        $record['images'] = $stored;

        $this->settings->set(Branding::SETTING, $record, $actor);
        $this->audit->record('brand_saved', $actor, 'setting', Branding::SETTING, ['product_name' => $before['product_name'] ?? null], ['product_name' => $record['product_name'], 'pictures' => array_keys($stored)]);
        $this->brand->forget();

        foreach (array_filter($replaced, fn (mixed $path): bool => is_string($path) && $path !== '' && ! in_array($path, $stored, true)) as $path) {
            Storage::disk(Branding::DISK)->delete($path);
        }
    }

    /**
     * The full palette from the four colours chosen: a darker primary for pressed states, a lighter sidebar for the open
     * page, text on the primary colour that can be read, and the browser's theme colour.
     *
     * @param  array<string, mixed>  $chosen
     * @return array<string, string>
     */
    public static function palette(array $chosen): array
    {
        $defaults = ['primary' => '#5429ff', 'secondary' => '#0051ff', 'accent' => '#00d0ce', 'sidebar' => '#0d0141'];
        $colours = [];
        foreach (self::COLOURS as $key) {
            $colours[$key] = Branding::hex($chosen[$key] ?? null) ?? $defaults[$key];
        }

        $colours['primary_dark'] = self::mix($colours['primary'], '#000000', 0.15);
        $colours['sidebar_active'] = self::mix($colours['sidebar'], '#ffffff', 0.1);
        $colours['on_primary'] = self::luminance($colours['primary']) > 0.45 ? '#111827' : '#ffffff';
        $colours['theme'] = $colours['sidebar'];

        return $colours;
    }

    private static function mix(string $colour, string $with, float $share): string
    {
        [$r1, $g1, $b1] = sscanf($colour, '#%02x%02x%02x');
        [$r2, $g2, $b2] = sscanf($with, '#%02x%02x%02x');
        $blend = fn (int $a, int $b): int => (int) round($a + ($b - $a) * $share);

        return sprintf('#%02x%02x%02x', $blend($r1, $r2), $blend($g1, $g2), $blend($b1, $b2));
    }

    /** Relative luminance, 0 (black) to 1 (white). */
    private static function luminance(string $colour): float
    {
        $channels = array_map(function (int $value): float {
            $value /= 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, sscanf($colour, '#%02x%02x%02x'));

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }
}
