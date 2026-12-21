<?php

namespace App\Documents;

use App\Branding\Branding;

/**
 * The company letterhead on every official PDF: the brand's logo at the top left, a large pale mark behind the lower half
 * of the page, and along the foot the softened mark with its pale turquoise bar carrying the office address, as on the
 * company's own letterhead. It repeats on every page. A document puts styles() in its head and marks() first in its body, and keeps its text
 * inside the page margins the letterhead sets (A4). The images are embedded, so nothing is fetched while printing.
 *
 * The pictures, the footer address and the logo's alt text follow the brand (App\Branding\Branding), read at each call;
 * a brand without one of the pictures prints without it.
 */
final class Letterhead
{
    /** The page margins, in millimetres, that leave room for the logo above and the bar below. */
    public const MARGINS = ['top' => 36, 'right' => 20, 'bottom' => 32, 'left' => 20];

    private const IMAGES = ['logo', 'mark', 'bar', 'watermark'];

    /**
     * Embedded pictures by file path and modification time, so each file is read once per process; the brand decides
     * which file is asked for at each call.
     *
     * @var array<string, string>
     */
    private static array $images = [];

    /**
     * The @page margins and the styles of the letterhead's parts.
     *
     * @param  array{top?: int, right?: int, bottom?: int, left?: int}  $margins  A document that needs other margins; the parts keep their place on the page.
     */
    public static function styles(array $margins = []): string
    {
        ['top' => $top, 'right' => $right, 'bottom' => $bottom, 'left' => $left] = $margins + self::MARGINS;
        $mm = fn (float $value): string => round($value, 2).'mm';

        // Fixed parts are placed from the page's content box, so each offset reaches back out through the margin.
        return '@page { margin: '.$top.'mm '.$right.'mm '.$bottom.'mm '.$left.'mm; }'
            .'.lh-watermark { position: fixed; z-index: -1; left: '.$mm(-$left - 4).'; bottom: '.$mm(-$bottom).'; width: 218mm; }'
            .'.lh-logo { position: fixed; top: '.$mm(-$top + 14).'; left: 0; width: 56mm; }'
            .'.lh-mark { position: fixed; left: '.$mm(-$left + 12).'; bottom: '.$mm(-$bottom + 9).'; width: 24mm; }'
            .'.lh-bar { position: fixed; left: '.$mm(-$left + 27).'; bottom: '.$mm(-$bottom + 13.3).'; width: 152mm; height: 6.9mm; }'
            .'.lh-address { position: fixed; left: '.$mm(-$left + 43).'; bottom: '.$mm(-$bottom + 14.6).'; width: 130mm; height: 4.4mm; font-family: \'DejaVu Sans\', sans-serif; font-size: 10pt; line-height: 4.4mm; color: #807aac; white-space: nowrap; }';
    }

    /**
     * The letterhead's parts, to place first in the body so the pale mark sits behind the text. The mark comes after the
     * bar so its right arm covers the bar's start, as on the printed letterhead. A document with its own
     * line of company details along the foot leaves the address out of the bar.
     */
    public static function marks(bool $address = true): string
    {
        $brand = app(Branding::class);
        $image = fn (string $name, string $class, string $alt = ''): string => ($source = self::image($name)) === ''
            ? ''
            : '<img class="'.$class.'" src="'.$source.'" alt="'.e($alt).'">';

        return $image('watermark', 'lh-watermark')
            .$image('logo', 'lh-logo', mb_strtoupper($brand->organisationName()))
            .$image('bar', 'lh-bar')
            .$image('mark', 'lh-mark')
            .($address ? '<div class="lh-address">'.e($brand->letterheadAddress()).'</div>' : '');
    }

    /** A letterhead image of the brand as a data URI; empty when the brand has no such picture. */
    public static function image(string $name): string
    {
        if (! in_array($name, self::IMAGES, true)) {
            return '';
        }

        $file = app(Branding::class)->letterheadFile($name);
        if ($file === null) {
            return '';
        }

        return self::$images[$file.'|'.@filemtime($file)] ??= 'data:'.(@mime_content_type($file) ?: 'image/png').';base64,'.base64_encode((string) @file_get_contents($file));
    }
}
