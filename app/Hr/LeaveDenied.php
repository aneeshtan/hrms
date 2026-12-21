<?php

namespace App\Hr;

use RuntimeException;

/** A leave or HR action that was refused; the message is written for the person who tried it. */
final class LeaveDenied extends RuntimeException {}
