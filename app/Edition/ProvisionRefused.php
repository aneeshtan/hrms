<?php

namespace App\Edition;

use RuntimeException;

/** Setting up an install was stopped before anything was written: the message says why and what to do. */
final class ProvisionRefused extends RuntimeException {}
