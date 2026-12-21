<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A one-time invitation a head office hands to a subsidiary's administrator (App\Hr\Links\LinkInvitations). Only a
 * SHA-256 hash of its token is kept. It works once, within 72 hours.
 *
 * @property int $id
 * @property string $token_hash
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $used_at
 * @property int|null $link_id
 * @property int|null $created_by
 */
class HrLinkInvitation extends Model
{
    /** @var list<string> */
    protected $fillable = ['token_hash', 'expires_at', 'created_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'used_at' => 'immutable_datetime',
            'link_id' => 'integer',
            'created_by' => 'integer',
        ];
    }

    public function isUsable(): bool
    {
        return $this->used_at === null && $this->expires_at->isFuture();
    }
}
