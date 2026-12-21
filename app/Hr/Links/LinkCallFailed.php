<?php

namespace App\Hr\Links;

use RuntimeException;

/** A call to another install that did not get a good answer. The message is safe to show and keep: never a secret. */
final class LinkCallFailed extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}
