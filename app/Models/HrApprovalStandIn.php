<?php

namespace App\Models;

use Database\Factories\HrApprovalStandInFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A decision taken in someone else's place: by their delegate (`via` delegation) or by the person an item was
 * escalated to (`via` escalation). The item's own record keeps who decided; this row says for whom.
 *
 * @property string $subject_type
 * @property int $subject_id
 * @property string $step
 * @property int $actor_id
 * @property int|null $on_behalf_of_id
 * @property string $via
 */
class HrApprovalStandIn extends Model
{
    /** @use HasFactory<HrApprovalStandInFactory> */
    use HasFactory;

    public const DELEGATION = 'delegation';

    public const ESCALATION = 'escalation';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['subject_id' => 'integer', 'actor_id' => 'integer', 'on_behalf_of_id' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @return BelongsTo<User, $this> */
    public function onBehalfOf(): BelongsTo
    {
        return $this->belongsTo(User::class, 'on_behalf_of_id');
    }
}
