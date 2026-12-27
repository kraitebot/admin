<?php

declare(strict_types=1);

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Support\ShortAge;
use App\Http\Requests\System\StepClassRequest;
use App\Services\Ai\AdminChat;
use App\Services\SecretRedaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Throwable;

/**
 * Engine — "how performant is my step dispatcher?" in five seconds.
 *
 * Health strip (both fleets): backlog trend (growing = unhealthy regardless
 * of size), chew-per-minute, and NON-RECOVERED failures (failed steps whose
 * workflow never completed a resolve-exception rescue — workflow-recovered
 * cases are excluded everywhere on this page).
 *
 * Failures triage: last two weeks across live + archive tables of both
 * fleets, one row per step class, resolve-all-at-once per class, and a
 * persisted AI verdict per newest occurrence.
 *
 * @phpstan-type FailedStepRow object{
 *     id: int,
 *     class: string,
 *     error_message: string|null,
 *     error_stack_trace: string|null,
 *     arguments: string|null,
 *     canonical: string|null,
 *     queue: string,
 *     hostname: string|null,
 *     retries: int,
 *     created_at: string|null,
 *     exception_verdict: string|null
 * }
 */
final class EngineController extends Controller
{
    private const FAILED = 'StepDispatcher\\States\\Failed';

    private const RESOLVER_COMPLETED = 'StepDispatcher\\States\\Completed';

    private const TRIAGE_SYSTEM_PROMPT = <<<'PROMPT'
You are the on-call engineer for Kraite, an automated crypto trading
platform built on a step-dispatcher engine: workflows are trees of steps,
each step is a queued job with a state machine (Pending → Dispatched →
Running → Completed/Failed). Failed is terminal for the step; some
workflows carry a resolve-exception fallback step that can rescue the
workflow. You are reading ONE failed step.

Return a SHORT verdict (under 150 words, plain text, no markdown headers):
1. Root cause — what actually broke, in one or two sentences.
2. Blast radius — what this failure means for the platform (trading
   impact? data gap? cosmetic?).
3. Action — the single most useful next step for the operator.

Be concrete and honest. If the evidence is insufficient, say what is
missing instead of guessing.
PROMPT;

    /** Live steps table per fleet. Archives extend each with `_archive`. */
    private const FLEETS = [
        'default' => 'steps',
        'trading' => 'trading_steps',
    ];

    public function index(): View
    {
        return view('system.engine', [
            'engine' => [
                'gauges' => $this->rescued(fn () => $this->gauges(), $this->emptyGauges()),
                'failures' => $this->rescued(fn () => $this->failureGroups(), null),
            ],
        ]);
    }

    public function data(): JsonResponse
    {
        return response()->json([
            'gauges' => $this->rescued(fn () => $this->gauges(), $this->emptyGauges()),
        ]);
    }

    /** `failures` is null when the step tables could not be read. */
    public function failures(): JsonResponse
    {
        return response()->json([
            'failures' => $this->rescued(fn () => $this->failureGroups(), null),
        ]);
    }

    /**
     * Generate + persist an AI verdict for the NEWEST occurrence of a failed
     * step class. The verdict sticks to that step row for later re-reading;
     * it does NOT mark the failure analysed — that's the operator's call.
     */
    public function troubleshoot(StepClassRequest $request, AdminChat $chat): JsonResponse
    {
        $validated = $request->validated();

        $occurrence = $this->newestOccurrence($validated['class']);

        if ($occurrence === null) {
            return response()->json(['ok' => false, 'error' => 'No unresolved failure found for that step class.'], 404);
        }

        return $this->triageOccurrence($occurrence, $chat);
    }

    /** @param object{table: string, row: FailedStepRow} $occurrence */
    private function triageOccurrence(object $occurrence, AdminChat $chat): JsonResponse
    {
        try {
            $verdict = $chat->send(
                messages: $this->buildTriageMessages($occurrence->row),
                connection: 'step-triage',
            );

            DB::table($occurrence->table)
                ->where('id', $occurrence->row->id)
                ->update(['exception_verdict' => $verdict]);

            Cache::forget('system.engine.failures');

            return response()->json([
                'ok' => true,
                'verdict' => $verdict,
                'model' => config('ai-bridge.resolver.connections.step-triage'),
            ]);
        } catch (Throwable $e) {
            Log::error('[Engine triage] '.$e->getMessage(), ['exception' => $e::class]);

            return response()->json(['ok' => false, 'error' => 'The AI triage failed. The details are in the application log.'], 500);
        }
    }

    /**
     * Resolve EVERY unresolved failure across the board — the "clean the
     * slate" master action. No time window on purpose: the failures gauge
     * reads the live tables unwindowed, so a windowed sweep would leave the
     * gauge red after the list went empty.
     */
    public function resolveAll(): JsonResponse
    {
        $resolved = 0;
        foreach ($this->stepTables() as $table) {
            $resolved += DB::table($table)
                ->where('state', self::FAILED)
                ->where('exception_analysed', 0)
                ->update(['exception_analysed' => 1]);
        }

        Cache::forget('system.engine.failures');
        Cache::forget('system.engine.gauges');

        return response()->json(['ok' => true, 'resolved' => $resolved]);
    }

    /**
     * Resolve EVERY unresolved failure of a step class in one action — same
     * class means same root cause, so the operator analyses the newest and
     * clears the group. Sweeps live + archive tables of both fleets.
     */
    public function resolve(StepClassRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $resolved = 0;
        foreach ($this->stepTables() as $table) {
            $resolved += DB::table($table)
                ->where('class', $validated['class'])
                ->where('state', self::FAILED)
                ->where('exception_analysed', 0)
                ->update(['exception_analysed' => 1]);
        }

        // The next poll lands inside the list/gauge cache windows — without
        // the bust, resolved rows would resurrect for up to 15s.
        Cache::forget('system.engine.failures');
        Cache::forget('system.engine.gauges');

        return response()->json(['ok' => true, 'resolved' => $resolved]);
    }

    // ------------------------------------------------------------------
    // Gauges
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function gauges(): array
    {
        return Cache::remember('system.engine.gauges', 10, function (): array {
            $fleets = [];
            $combined = ['pending' => 0, 'processing' => 0, 'created_10m' => 0, 'resolved_10m' => 0, 'chew_per_min' => 0.0, 'failures' => 0];
            $minuteBuckets = [];

            foreach (self::FLEETS as $fleet => $table) {
                $this->accumulateFleetGauge($fleet, $table, $fleets, $combined, $minuteBuckets);
            }

            // Not a single fleet table exists (dev database without the
            // dispatcher) — report unknown, not a healthy-looking zero.
            if ($fleets === []) {
                return $this->emptyGauges();
            }

            $combined['peak_per_min_1h'] = $minuteBuckets === [] ? 0 : max($minuteBuckets);

            // Backlog trend: inflow vs outflow over the same 10-minute window.
            // Positive = accumulating (bad); negative/zero = draining (healthy,
            // whatever the absolute backlog size).
            $combined['flow_delta_10m'] = $combined['created_10m'] - $combined['resolved_10m'];

            return ['combined' => $combined, 'fleets' => $fleets];
        });
    }

    /**
     * @param  array<string, array<string, int|float>>  $fleets
     * @param  array<string, int|float>  $combined
     * @param  array<int|string, int>  $minuteBuckets
     */
    private function accumulateFleetGauge(string $fleet, string $table, array &$fleets, array &$combined, array &$minuteBuckets): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        [$fleets[$fleet], $buckets] = $this->fleetGauge($table);
        foreach ($buckets as $minute => $total) {
            $minuteBuckets[$minute] = ($minuteBuckets[$minute] ?? 0) + (int) $total;
        }

        foreach (['pending', 'processing', 'created_10m', 'resolved_10m', 'chew_per_min', 'failures'] as $metric) {
            $combined[$metric] += $fleets[$fleet][$metric];
        }
    }

    /** @return array{array<string, int|float>, Collection<int|string, int|string>} */
    private function fleetGauge(string $table): array
    {
        $pending = (int) DB::table($table)->where('state', 'StepDispatcher\\States\\Pending')->count();
        $processing = (int) DB::table($table)
            ->where('state', 'StepDispatcher\\States\\Running')
            ->whereNull('child_block_uuid')
            ->count();
        $created10 = (int) DB::table($table)->whereRaw('created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)')->count();
        $resolved10 = (int) DB::table($table)->whereRaw('completed_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)')->count();
        $resolved5 = (int) DB::table($table)->whereRaw('completed_at >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)')->count();
        $failures = $this->nonRecoveredFailedCount($table);
        $buckets = $this->completionBuckets($table);

        $metrics = [
            'pending' => $pending,
            'processing' => $processing,
            'created_10m' => $created10,
            'resolved_10m' => $resolved10,
            'chew_per_min' => round($resolved5 / 5, 1),
            'peak_per_min_1h' => (int) ($buckets->max() ?? 0),
            'failures' => $failures,
        ];

        return [$metrics, $buckets];
    }

    /** @return Collection<int|string, int|string> */
    private function completionBuckets(string $table): Collection
    {
        return DB::table($table)
            ->selectRaw("DATE_FORMAT(completed_at, '%Y%m%d%H%i') as minute, COUNT(*) as total")
            ->whereRaw('completed_at >= DATE_SUB(NOW(), INTERVAL 60 MINUTE)')
            ->groupBy('minute')
            ->pluck('total', 'minute');
    }

    /**
     * Failed steps whose workflow never completed a resolve-exception rescue,
     * still unresolved by the operator. Live table only — the gauge reads
     * current health; history lives in the failures tab.
     */
    private function nonRecoveredFailedCount(string $table): int
    {
        return (int) DB::table("{$table} as s")
            ->where('s.state', self::FAILED)
            ->where('s.exception_analysed', 0)
            ->whereNotExists(function ($query) use ($table): void {
                $query->select(DB::raw(1))
                    ->from("{$table} as r")
                    ->whereColumn('r.workflow_id', 's.workflow_id')
                    ->where('r.type', 'resolve-exception')
                    ->where('r.state', self::RESOLVER_COMPLETED);
            })
            ->count();
    }

    // ------------------------------------------------------------------
    // Failures triage
    // ------------------------------------------------------------------

    /**
     * One row per failed step class: occurrence count over the last two
     * weeks (live + archive, both fleets), newest first, workflow-recovered
     * and operator-resolved occurrences excluded. Each row carries its
     * newest occurrence's error snippet + persisted verdict (if any).
     *
     * Null when there is no step table to read: unknown, not "no failures".
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function failureGroups(): ?array
    {
        return Cache::remember('system.engine.failures', 15, function (): ?array {
            if ($this->stepTables() === []) {
                return null;
            }

            $now = $this->databaseNow();

            return $this->newestPerClass($now)
                ->map(fn ($group): array => $this->failureGroupRow($group, $now))
                ->values()
                ->all();
        });
    }

    /**
     * One row per failing class in a single query: its newest occurrence
     * across every step table (same tie-break as newestOccurrence()) and how
     * often it failed. Newest classes first.
     *
     * @return Collection<int, \stdClass>
     */
    private function newestPerClass(CarbonImmutable $now): Collection
    {
        $ranked = DB::query()->fromSub($this->failedStepUnion($now), 'failures')->selectRaw(
            'class, created_at as latest_at, error_message, exception_verdict, '
            .'COUNT(*) OVER (PARTITION BY class) as occurrences, '
            .'ROW_NUMBER() OVER (PARTITION BY class ORDER BY created_at DESC, table_rank, id DESC) as position'
        );

        return DB::query()->fromSub($ranked, 'ranked')
            ->where('position', 1)
            ->orderByDesc('latest_at')
            ->limit(100)
            ->get();
    }

    /**
     * The database's own clock: ingestion writes created_at in that timezone,
     * so ages and the two-week window must not be measured from PHP's.
     */
    private function databaseNow(): CarbonImmutable
    {
        return CarbonImmutable::parse((string) DB::scalar('select CURRENT_TIMESTAMP'), 'UTC');
    }

    /**
     * The failures the triage surface is about: unresolved, not rescued by
     * their workflow, and no older than two weeks.
     */
    private function unresolvedFailures(string $table, CarbonImmutable $now): Builder
    {
        return DB::table("{$table} as s")
            ->where('s.state', self::FAILED)
            ->where('s.exception_analysed', 0)
            ->whereNotNull('s.class')
            ->where('s.created_at', '>=', $now->subDays(14)->toDateTimeString())
            ->whereNotExists(function ($query) use ($table): void {
                $query->select(DB::raw(1))
                    ->from("{$table} as r")
                    ->whereColumn('r.workflow_id', 's.workflow_id')
                    ->where('r.type', 'resolve-exception')
                    ->where('r.state', self::RESOLVER_COMPLETED);
            });
    }

    private function failedStepUnion(CarbonImmutable $now): Builder
    {
        $union = null;
        foreach ($this->stepTables() as $rank => $table) {
            $query = $this->unresolvedFailures($table, $now)
                ->select('s.class', 's.created_at', 's.id', 's.error_message', 's.exception_verdict')
                ->selectRaw((int) $rank.' as table_rank');

            $union = $union === null ? $query : $union->unionAll($query);
        }

        return $union;
    }

    /** @return array<string, mixed> */
    private function failureGroupRow(\stdClass $group, CarbonImmutable $now): array
    {
        $latestAt = CarbonImmutable::parse((string) $group->latest_at, 'UTC');

        return [
            'class' => $group->class,
            'short_name' => class_basename((string) $group->class),
            'occurrences' => (int) $group->occurrences,
            'latest_at' => $group->latest_at,
            'age' => ShortAge::format(max(0, $now->getTimestamp() - $latestAt->getTimestamp())),
            'error_snippet' => mb_substr((string) ($group->error_message ?? ''), 0, 220),
            'verdict' => $group->exception_verdict,
        ];
    }

    /**
     * The newest unresolved failed occurrence of a class across every step
     * table — the row triage analyses, and the row verdicts stick to. It
     * follows the same rules as the list.
     *
     * @return object{table: string, row: FailedStepRow}|null
     */
    private function newestOccurrence(string $class, ?CarbonImmutable $now = null): ?object
    {
        $now ??= $this->databaseNow();
        $newest = null;

        foreach ($this->stepTables() as $table) {
            /** @var FailedStepRow|null $row */
            $row = $this->unresolvedFailures($table, $now)
                ->where('s.class', $class)
                ->orderByDesc('s.created_at')
                ->orderByDesc('s.id')
                ->first(['s.*']);

            if ($row !== null && ($newest === null || $row->created_at > $newest->row->created_at)) {
                $newest = (object) ['table' => $table, 'row' => $row];
            }
        }

        return $newest;
    }

    /**
     * @param  FailedStepRow  $step
     * @return array<int, array{role: string, content: string}>
     */
    private function buildTriageMessages(object $step): array
    {
        $context = [
            'step_class' => $step->class,
            'error_message' => mb_substr(SecretRedaction::text((string) ($step->error_message ?? '')), 0, 1500),
            'stack_trace_head' => mb_substr(SecretRedaction::text((string) ($step->error_stack_trace ?? '')), 0, 2500),
            'arguments' => mb_substr(SecretRedaction::text((string) ($step->arguments ?? '')), 0, 800),
            'canonical' => $step->canonical,
            'queue' => $step->queue,
            'hostname' => $step->hostname,
            'retries' => $step->retries,
            'failed_at' => $step->created_at,
        ];

        return [
            ['role' => 'system', 'content' => self::TRIAGE_SYSTEM_PROMPT],
            ['role' => 'user', 'content' => "Diagnose this failed step:\n\n".json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)],
        ];
    }

    // ------------------------------------------------------------------
    // Plumbing
    // ------------------------------------------------------------------

    /**
     * Every existing step table: live + archive, both fleets. Absent tables
     * (dev database without the trading fleet) are silently skipped.
     *
     * @return list<string>
     */
    private function stepTables(): array
    {
        return Cache::remember('system.engine.tables', 300, function (): array {
            $tables = [];
            foreach (self::FLEETS as $liveTable) {
                foreach ([$liveTable, "{$liveTable}_archive"] as $table) {
                    if (Schema::hasTable($table)) {
                        $tables[] = $table;
                    }
                }
            }

            return $tables;
        });
    }

    private function rescued(callable $callback, mixed $fallback): mixed
    {
        return rescue($callback, $fallback);
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyGauges(): array
    {
        return [
            'combined' => [
                'pending' => null, 'processing' => null, 'created_10m' => null,
                'resolved_10m' => null, 'chew_per_min' => null, 'peak_per_min_1h' => null,
                'failures' => null, 'flow_delta_10m' => null,
            ],
            'fleets' => [],
        ];
    }
}
