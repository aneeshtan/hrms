<?php

namespace App\Team;

use RuntimeException;

/**
 * A team change that is refused on purpose, with a message written for the administrator who tried it.
 */
final class TeamActionDenied extends RuntimeException {}
