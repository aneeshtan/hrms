<?php

namespace App\Documents;

use InvalidArgumentException;

/**
 * A rejected upload. Messages are safe to show to the person uploading.
 */
final class InvalidDocument extends InvalidArgumentException
{
    public static function uploadFailed(): self
    {
        return new self('The file did not upload completely. Please try again.');
    }

    public static function empty(): self
    {
        return new self('The file is empty.');
    }

    public static function tooLarge(int $maxBytes): self
    {
        return new self(sprintf('The file is larger than %d MB.', intdiv($maxBytes, 1024 * 1024)));
    }

    public static function unsupportedType(): self
    {
        return new self('This file type is not accepted here. Use PDF, JPG or PNG; a CV can also be Word, Excel, RTF, text or CSV.');
    }

    public static function infected(): self
    {
        return new self('The virus scanner rejected this file. It was not saved.');
    }

    public static function notScanned(): self
    {
        return new self('The file could not be checked for viruses, so it was not saved. Please try again later.');
    }
}
