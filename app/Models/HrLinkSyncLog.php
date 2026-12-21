<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One line of a link's sync log: what was sent or received, how many records, and whether it worked, with the start
 * of the error when it did not. Never the records themselves.
 *
 * @property int $id
 * @property int $link_id
 * @property string $direction
 * @property string $dataset
 * @property string $mode
 * @property int $records
 * @property string $result
 * @property string|null $error
 */
class HrLinkSyncLog extends Model
{
    public const SENT = 'sent';

    public const RECEIVED = 'received';

    public const OK = 'ok';

    public const FAILED = 'failed';

    /** @var list<string> */
    protected $fillable = ['link_id', 'direction', 'dataset', 'mode', 'records', 'result', 'error'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['link_id' => 'integer', 'records' => 'integer'];
    }
}
