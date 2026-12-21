<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HrAssetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A company asset: in stock, issued to a person, lost or written off (App\Hr\Assets\Assets). Its value is for HR only.
 *
 * @property int $id
 * @property int $company_id
 * @property string $kind
 * @property string $tag
 * @property string|null $serial
 * @property string|null $description
 * @property string|null $value
 * @property string|null $currency
 * @property string $status
 * @property int|null $holder_id
 * @property CarbonImmutable|null $issued_on
 * @property string|null $condition
 * @property int|null $created_by
 */
class HrAsset extends Model
{
    /** @use HasFactory<HrAssetFactory> */
    use HasFactory;

    public const IN_STOCK = 'in_stock';

    public const ISSUED = 'issued';

    public const LOST = 'lost';

    public const WRITTEN_OFF = 'written_off';

    public const STATUSES = [self::IN_STOCK => 'In stock', self::ISSUED => 'Issued', self::LOST => 'Lost', self::WRITTEN_OFF => 'Written off'];

    public const CONDITIONS = ['new' => 'New', 'good' => 'Good', 'fair' => 'Fair', 'damaged' => 'Damaged', 'not_working' => 'Not working'];

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::IN_STOCK];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'holder_id' => 'integer',
            'value' => 'decimal:2',
            'issued_on' => 'immutable_date',
            'created_by' => 'integer',
        ];
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /** @return BelongsTo<HrCompany, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(HrCompany::class, 'company_id');
    }

    /** @return BelongsTo<User, $this> The person who holds it while it is issued. */
    public function holder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'holder_id');
    }

    /** @return HasMany<HrAssetEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(HrAssetEvent::class, 'asset_id');
    }
}
