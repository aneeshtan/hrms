<?php

namespace App\Hr\Reports\Builder;

use RuntimeException;

/** A report built on data the person running it may not use: a dataset closed to them, or one no longer offered. */
final class ReportUnavailable extends RuntimeException {}
