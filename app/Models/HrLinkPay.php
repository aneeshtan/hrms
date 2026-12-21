<?php

namespace App\Models;

use App\Casts\VaultedJson;
use Illuminate\Database\Eloquent\Model;

/**
 * Pay received from a subsidiary, where both installs agreed to share it: a person's current pay components, or the
 * totals of one approved pay run. Encrypted, and shown only to people here who see pay for the whole group.
 *
 * @property int $link_id
 * @property string $kind
 * @property string $external_id
 * @property array<string, mixed> $data
 */
class HrLinkPay extends Model
{
    public const COMPONENTS = 'components';

    public const RUN = 'run';

    protected $table = 'hr_link_pay';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['link_id' => 'integer', 'data' => VaultedJson::class];
    }
}
