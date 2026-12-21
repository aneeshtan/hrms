<?php

namespace App\Hr\Links;

use App\Demo\HrmsDemo;
use App\Hr\LeaveDesk;
use App\Models\HrLink;
use App\Models\HrLinkSyncLog;
use App\Models\LeaveRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends a subsidiary's data to its head office: only the datasets its switches share, pay only when the head office
 * accepts it too. A change sync sends what changed since the last successful one (by when each record was last
 * changed); a full sync, run nightly and by "Sync now", sends everything and ends each dataset with a final call so the
 * head office removes what is no longer here. Each call carries at most LinkReceiver::MAX_RECORDS records. A failure
 * stops the run, is written to the sync log with the start of its message, and leaves the cursors where they were, so
 * the next run sends the same again. It never throws: nothing an HR person does waits on it.
 */
class LinkSync
{
    /** Changes are read from this long before the last successful sync, so a change saved during it is not missed. */
    private const OVERLAP_SECONDS = 120;

    public function __construct(
        private readonly LinkClient $client,
        private readonly LinkPayloads $payloads,
    ) {}

    /**
     * @return array{sent: int, error: string|null}
     */
    public function run(HrLink $link, bool $full): array
    {
        if (HrmsDemo::active() || ! $link->isSubsidiary() || ! $link->isConnected()) {
            return ['sent' => 0, 'error' => null];
        }

        $startedAt = CarbonImmutable::now();
        $today = LeaveDesk::today();
        $cursors = (array) ($link->cursors ?? []);
        $sent = 0;
        $run = $full ? Str::lower(Str::random(16)) : null;
        $payAgreed = $link->share_pay && $link->accept_pay;

        try {
            // A call with no records tells the head office the sharing choices, and gets back whether it accepts pay.
            $this->send($link, 'organisation', false, null, [], false);
            $payAgreed = $link->share_pay && $link->accept_pay;

            foreach ($this->plan($link, $full, $cursors, $today, $payAgreed) as $dataset => $batches) {
                $count = 0;
                $last = null;

                foreach ($batches as $batch) {
                    $count += count($batch);

                    foreach (array_chunk($batch, LinkReceiver::MAX_RECORDS) as $records) {
                        $this->send($link, $dataset, $full, $run, $records, false);
                    }
                }

                if ($full) {
                    $this->send($link, $dataset, true, $run, [], true);
                }

                $sent += $count;
                $cursors[$dataset] = $startedAt->subSeconds(self::OVERLAP_SECONDS)->toIso8601String();
                HrLinkSyncLog::query()->create(['link_id' => $link->id, 'direction' => HrLinkSyncLog::SENT, 'dataset' => $dataset, 'mode' => $full ? 'full' : 'changes', 'records' => $count, 'result' => HrLinkSyncLog::OK]);
            }
        } catch (LinkCallFailed $failed) {
            return $this->failed($link, $cursors, $sent, $failed->getMessage(), $dataset ?? 'organisation', $full);
        } catch (Throwable $exception) {
            report($exception);

            return $this->failed($link, $cursors, $sent, 'The sync stopped: '.class_basename($exception).'.', $dataset ?? 'organisation', $full);
        }

        $link->forceFill(['cursors' => $cursors, 'last_sync_at' => now(), 'last_error' => null] + ($full ? ['last_full_sync_at' => now()] : []))->save();

        return ['sent' => $sent, 'error' => null];
    }

    /**
     * The datasets to send and their batches. A dataset with no cursor yet is sent whole.
     *
     * @param  array<string, string>  $cursors
     * @return iterable<string, iterable<list<array<string, mixed>>>>
     */
    private function plan(HrLink $link, bool $full, array $cursors, CarbonImmutable $today, bool $payAgreed): iterable
    {
        $chunk = LinkReceiver::MAX_RECORDS;
        $since = fn (string $dataset): ?CarbonImmutable => $full || ! isset($cursors[$dataset]) ? null : CarbonImmutable::parse($cursors[$dataset]);

        if ($link->share_org) {
            yield 'organisation' => [$this->payloads->organisation()];

            if ($full || ! isset($cursors['figures']) || CarbonImmutable::parse($cursors['figures'])->lt($today->startOfDay())) {
                yield 'figures' => [$this->payloads->figures($today)];
            }
        }

        if ($link->share_directory) {
            yield 'directory' => $this->payloads->directory($since('directory'), $chunk);
        }

        if ($link->share_leave) {
            $leaveSince = $since('leave');
            yield 'leave' => $this->payloads->leave($leaveSince, $chunk);

            $changedPeople = $leaveSince === null ? null : $this->payloads->people()
                ->whereIn('users.id', LeaveRequest::query()->where('updated_at', '>=', $leaveSince)->select('user_id'))
                ->pluck('users.id')->map(fn ($id): int => (int) $id)->all();
            yield 'balances' => $this->payloads->balances($full ? null : $changedPeople, $chunk, $today->year);
            yield 'attendance' => $this->payloads->attendance($since('attendance'), $chunk, $today);
        }

        if ($link->share_pay && $payAgreed) {
            yield 'pay_components' => $this->payloads->payComponents($since('pay_components'), $chunk, $today);
            yield 'pay_runs' => [$this->payloads->payRuns($today)];
        }
    }

    /**
     * @param  list<array<string, mixed>>  $records
     *
     * @throws LinkCallFailed
     */
    private function send(HrLink $link, string $dataset, bool $full, ?string $run, array $records, bool $final): void
    {
        $answer = $this->client->call($link, 'sync', [
            'dataset' => $dataset,
            'mode' => $full ? 'full' : 'changes',
            'run' => $run,
            'final' => $final,
            'sharing' => ['org' => $link->share_org, 'directory' => $link->share_directory, 'leave' => $link->share_leave, 'pay' => $link->share_pay],
            'records' => $records,
        ]);

        $this->takeAnswer($link, $answer);
    }

    /**
     * What the head office says back with every sync call: whether it accepts pay and which other subsidiaries a
     * person may be transferred to through it.
     *
     * @param  array<string, mixed>  $answer
     */
    public function takeAnswer(HrLink $link, array $answer): void
    {
        $siblings = [];

        foreach (array_slice(is_array($answer['siblings'] ?? null) ? $answer['siblings'] : [], 0, 200) as $sibling) {
            if (is_array($sibling) && is_string($sibling['install_id'] ?? null) && preg_match('/^[a-z0-9]{32}$/', $sibling['install_id']) === 1 && is_string($sibling['name'] ?? null)) {
                $siblings[] = ['install_id' => $sibling['install_id'], 'name' => LinkClient::clean($sibling['name'])];
            }
        }

        $link->forceFill([
            'accept_pay' => ($answer['accept_pay'] ?? false) === true,
            'siblings' => $siblings,
            'last_contact_at' => now(),
        ])->save();
    }

    /**
     * @param  array<string, string>  $cursors
     * @return array{sent: int, error: string}
     */
    private function failed(HrLink $link, array $cursors, int $sent, string $error, string $dataset, bool $full): array
    {
        $error = mb_substr($error, 0, 300);
        HrLinkSyncLog::query()->create(['link_id' => $link->id, 'direction' => HrLinkSyncLog::SENT, 'dataset' => $dataset, 'mode' => $full ? 'full' : 'changes', 'records' => 0, 'result' => HrLinkSyncLog::FAILED, 'error' => $error]);
        $link->forceFill(['cursors' => $cursors, 'last_error' => $error])->save();

        return ['sent' => $sent, 'error' => $error];
    }
}
