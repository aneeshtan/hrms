<?php

namespace App\Casts;

use App\Security\DataVault;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Stores a JSON-serializable attribute (usually an array) encrypted with the data vault. Large content declares it as
 * VaultedJson::class.':'.Vaulted::COMPRESSED to be deflated before encryption; secrets never should.
 *
 * @implements CastsAttributes<mixed, mixed>
 */
final class VaultedJson implements CastsAttributes
{
    public function __construct(private readonly string $storage = '') {}

    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null) {
            return null;
        }

        return json_decode(app(DataVault::class)->decrypt((string) $value), true, 512, JSON_THROW_ON_ERROR);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return app(DataVault::class)->encrypt(json_encode($value, JSON_THROW_ON_ERROR), $this->storage === Vaulted::COMPRESSED);
    }
}
