<?php

namespace App\Edition;

use App\Audit\AuditLogger;
use App\Auth\Role;
use App\Hr\Access\HrScopes;
use App\Hr\Rewards\CsvSheet;
use App\Models\AuditLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reading the audit log: filtered by date, by who acted and by action, newest first. Secret-looking
 * fields were redacted when each entry was written (AuditLogger); they are redacted again here, so an entry written
 * before a rule was added is never shown in full.
 *
 * The values an entry changed (before, after and context) can carry pay figures, so only someone who sees everyone's
 * pay is shown them: an administrator, or HR for the whole group whose access opens pay. Everyone else allowed here
 * sees who did what, to which record and when.
 *
 * @phpstan-type Filters array{from: string|null, to: string|null, who: string, action: string}
 */
final class AuditTrail
{
    public const PER_PAGE = 50;

    /** The most entries one export holds; a wider export is narrowed by date. */
    public const EXPORT_LIMIT = 20000;

    public const COLUMNS = ['when_utc', 'who', 'who_email', 'action', 'record_type', 'record_id', 'ip_address', 'before', 'after', 'context'];

    public function __construct(
        private readonly AuditLogger $logger,
        private readonly HrScopes $scopes,
    ) {}

    /**
     * The entries matching the filters, newest first.
     *
     * @param  Filters  $filters
     * @return Builder<AuditLog>
     */
    public function query(array $filters): Builder
    {
        $who = trim($filters['who']);

        return AuditLog::query()
            ->with('user:id,name,email')
            ->when($filters['from'] !== null, fn (Builder $query) => $query->where('created_at', '>=', CarbonImmutable::parse($filters['from'])->startOfDay()))
            ->when($filters['to'] !== null, fn (Builder $query) => $query->where('created_at', '<=', CarbonImmutable::parse($filters['to'])->endOfDay()))
            ->when($filters['action'] !== '', fn (Builder $query) => $query->where('action', $filters['action']))
            ->when($who !== '', fn (Builder $query) => $query->whereIn('user_id', User::query()->select('id')->where(fn (Builder $people) => $people
                ->where('name', 'like', '%'.addcslashes($who, '%_\\').'%')
                ->orWhere('email', 'like', '%'.addcslashes($who, '%_\\').'%'))))
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * Every action the log holds, for the filter.
     *
     * @return list<string>
     */
    public function actions(): array
    {
        return AuditLog::query()->distinct()->orderBy('action')->pluck('action')->map(fn (mixed $action): string => (string) $action)->all();
    }

    /** Whether this person is shown the values an entry changed. */
    public function showsValues(User $viewer): bool
    {
        return $viewer->role === Role::Administrator || $this->scopes->pay($viewer)->isAll();
    }

    /**
     * The values an entry changed, redacted again.
     *
     * @return array{before: array<string, mixed>|null, after: array<string, mixed>|null, context: array<string, mixed>|null}
     */
    public function values(AuditLog $entry): array
    {
        return [
            'before' => $this->logger->redact(is_array($entry->before) ? $entry->before : null),
            'after' => $this->logger->redact(is_array($entry->after) ? $entry->after : null),
            'context' => $this->logger->redact(is_array($entry->context) ? $entry->context : null),
        ];
    }

    /** An action's name in words: "hr_company_saved" reads "hr company saved". */
    public static function actionLabel(string $action): string
    {
        return str_replace(['_', '.'], ' ', $action);
    }

    /**
     * The matching entries as a CSV file, newest first, at most EXPORT_LIMIT of them.
     *
     * @param  Filters  $filters
     */
    public function csv(array $filters, User $viewer): string
    {
        $withValues = $this->showsValues($viewer);
        $json = fn (?array $value): string => $withValues && $value !== null ? (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '';

        $rows = $this->query($filters)->lazy(500)->take(self::EXPORT_LIMIT)->map(function (AuditLog $entry) use ($json): array {
            $values = $this->values($entry);

            return [
                $entry->created_at?->utc()->format('Y-m-d H:i:s'),
                $entry->user?->name ?? 'System',
                $entry->user?->email ?? '',
                $entry->action,
                $entry->entity_type ?? '',
                $entry->entity_id ?? '',
                $entry->ip_address ?? '',
                $json($values['before']),
                $json($values['after']),
                $json($values['context']),
            ];
        });

        return CsvSheet::write(self::COLUMNS, $rows);
    }
}
