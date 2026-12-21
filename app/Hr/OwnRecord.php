<?php

namespace App\Hr;

use App\Models\User;

/**
 * Whether someone in HR may keep a record themselves: anyone else's, never their own. For their own file, pay,
 * documents and leave they ask for a change instead, and their reporting manager approves it.
 */
final class OwnRecord
{
    public const REFUSED = 'A change to your own file is approved by your manager. Ask for it here.';

    /** True for anyone else's record. */
    public function mayKeep(User $actor, User|int $person): bool
    {
        return $actor->id !== ($person instanceof User ? $person->id : $person);
    }
}
