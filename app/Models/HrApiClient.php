<?php

namespace App\Models;

use App\Hr\Integrations\ApiClients;
use Carbon\CarbonImmutable;
use Database\Factories\HrApiClientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A system outside the app that reads or writes HR data through the API (App\Hr\Integrations\ApiClients): a payroll
 * provider, an ERP or an identity system. Its token is kept only as a SHA-256 hash; the plain token is shown once. What
 * it may do is its `scopes`; whose data it reaches is its data scope: the whole group, one country, or one company with
 * its branches. The token, the revoke and use fields are set only through ApiClients, never from a request.
 *
 * @property int $id
 * @property string $name
 * @property string $token_hash
 * @property string $token_prefix
 * @property list<string> $scopes
 * @property string $data_level
 * @property string|null $data_country
 * @property int|null $data_company_id
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $last_used_at
 * @property string|null $last_used_ip
 * @property CarbonImmutable|null $rotated_at
 * @property CarbonImmutable|null $revoked_at
 * @property int|null $created_by
 */
class HrApiClient extends Model
{
    /** @use HasFactory<HrApiClientFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = ['name', 'scopes', 'data_level', 'data_country', 'data_company_id', 'expires_at', 'created_by'];

    /** @var list<string> */
    protected $hidden = ['token_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'data_company_id' => 'integer',
            'expires_at' => 'immutable_datetime',
            'last_used_at' => 'immutable_datetime',
            'rotated_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'created_by' => 'integer',
        ];
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function allows(string $scope): bool
    {
        return in_array($scope, $this->scopes ?? [], true) && array_key_exists($scope, ApiClients::SCOPES);
    }

    /** @return BelongsTo<HrCompany, $this> */
    public function dataCompany(): BelongsTo
    {
        return $this->belongsTo(HrCompany::class, 'data_company_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
