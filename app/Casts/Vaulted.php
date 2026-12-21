<?php

namespace App\Casts;

use App\Security\DataVault;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Stores a string attribute encrypted with the data vault. Large content columns (email bodies) declare it as
 * Vaulted::class.':'.Vaulted::COMPRESSED to be deflated before encryption; secrets never should.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
final class Vaulted implements CastsAttributes
{
    public const COMPRESSED = 'compressed';

    public function __construct(private readonly string $storage = '') {}

    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : app(DataVault::class)->decrypt((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : app(DataVault::class)->encrypt((string) $value, $this->storage === self::COMPRESSED);
    }
}
