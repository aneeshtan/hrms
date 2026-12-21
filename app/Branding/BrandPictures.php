<?php

namespace App\Branding;

/**
 * Uploaded brand pictures redrawn with GD before they are stored: every upload becomes a plain PNG no larger than
 * MAX_SIDE on its longest side, with its transparency kept, so what is stored is never the file as sent.
 */
final class BrandPictures
{
    /** Longest side of a stored picture, in pixels. */
    public const MAX_SIDE = 600;

    /** Largest upload accepted, in kilobytes. */
    public const MAX_KILOBYTES = 2048;

    /** Largest picture GD is asked to open (width × height), so a small file cannot unpack into a huge one. */
    public const MAX_PIXELS = 16_000_000;

    /**
     * The upload redrawn as a PNG, longest side at most MAX_SIDE, transparency kept; null when it is not a PNG, JPEG or
     * WEBP picture GD can read, or is larger than MAX_PIXELS.
     */
    public function normalise(string $bytes): ?string
    {
        $info = @getimagesizefromstring($bytes);
        if ($info === false || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)
            || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
            return null;
        }

        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1.0, self::MAX_SIDE / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        $target = imagecreatetruecolor($targetWidth, $targetHeight);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, (int) imagecolorallocatealpha($target, 255, 255, 255, 127));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        ob_start();
        $written = imagepng($target, null, 9);
        $png = (string) ob_get_clean();

        return $written && $png !== '' ? $png : null;
    }
}
