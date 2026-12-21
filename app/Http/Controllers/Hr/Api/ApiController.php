<?php

namespace App\Http\Controllers\Hr\Api;

use App\Hr\Access\Scope;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateHrApiClient;
use App\Models\HrApiClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * What every HR API endpoint shares: the client and data scope the token gave, page and per_page (per_page at most
 * MAX_PER_PAGE), and the updated_since filter. A list answers {"data": [...], "meta": {page, per_page, total,
 * last_page}}.
 */
abstract class ApiController extends Controller
{
    public const DEFAULT_PER_PAGE = 50;

    public const MAX_PER_PAGE = 200;

    protected function client(Request $request): HrApiClient
    {
        $client = $request->attributes->get(AuthenticateHrApiClient::CLIENT);
        abort_unless($client instanceof HrApiClient, 401);

        return $client;
    }

    protected function dataScope(Request $request): Scope
    {
        $scope = $request->attributes->get(AuthenticateHrApiClient::SCOPE);

        return $scope instanceof Scope ? $scope : Scope::nobody();
    }

    /**
     * Checks the query parameters every list takes, and those the endpoint adds.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    protected function query(Request $request, array $rules = []): array
    {
        return $request->validate($rules + [
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'integer', 'min:1'],
            'updated_since' => ['sometimes', 'string', 'max:40'],
        ]);
    }

    /** The updated_since filter as a time, or null when not given. */
    protected function updatedSince(Request $request): ?CarbonImmutable
    {
        $value = $request->query('updated_since');

        if ($value === null || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse((string) $value)->utc();
        } catch (Throwable) {
            throw ValidationException::withMessages(['updated_since' => 'Give a date or an ISO 8601 time, such as 2027-01-31T08:00:00Z.']);
        }
    }

    /**
     * One page of a query, ordered by id.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @return LengthAwarePaginator<int, mixed>
     */
    protected function page(Request $request, Builder $query, string $idColumn = 'id'): LengthAwarePaginator
    {
        return $query->orderBy($idColumn)->paginate($this->perPage($request), ['*'], 'page', (int) $request->query('page', 1));
    }

    protected function perPage(Request $request): int
    {
        return min(self::MAX_PER_PAGE, max(1, (int) $request->query('per_page', self::DEFAULT_PER_PAGE)));
    }

    /**
     * @param  LengthAwarePaginator<int, mixed>  $page
     * @return array{page: int, per_page: int, total: int, last_page: int}
     */
    protected function meta(LengthAwarePaginator $page): array
    {
        return ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()];
    }
}
