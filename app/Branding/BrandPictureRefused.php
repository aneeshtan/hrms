<?php

namespace App\Branding;

use RuntimeException;

/** A picture uploaded on the Branding page that could not be read; the message is shown to the administrator. */
final class BrandPictureRefused extends RuntimeException {}
