<?php

declare(strict_types=1);

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use StepDispatcher\Support\Steps;

/**
 * Per-fleet step pivot read by the Engine page's fleet tabs.
 */
final class StepDispatcherController extends Controller
{
    /**
     * Slug → MaintenanceMode prefix. `default` is the unprefixed
     * `steps_*` fleet (calculation churn — klines, indicators,
     * BSCS, balances). `trading` is the `trading_steps_*` fleet
     * (trade-critical — opens, sync, close, WAP, drift heals).
     */
    private const PREFIX_MAP = [
        'default' => '',
        'trading' => 'trading',
    ];

    public function data(string $prefix): JsonResponse
    {
        $this->assertPrefix($prefix);

        $table = $this->stepsTable($prefix);

        $rows = $this->stepCountRows($prefix, $table);

        $pivot = $this->stepStatePivot($rows);

        $healthRows = $this->stepHealthRows($prefix, $table);

        $parentClasses = array_flip($this->parentClasses($prefix));

        $totals = $this->stepStateTotals($rows);

        return response()->json([
            'rows' => $this->stepDataRows($pivot, $healthRows, $parentClasses),
            'totals' => $totals,
        ]);
    }

    /**
     * @param  array<string, array<string, int>>  $pivot
     * @param  array<string, array<string, mixed>>  $healthRows
     * @param  array<string, int>  $parentClasses
     * @return array<int, array<string, mixed>>
     */
    private function stepDataRows(array $pivot, array $healthRows, array $parentClasses): array
    {
        $result = [];
        foreach ($pivot as $class => $states) {
            $health = $healthRows[$class] ?? null;
            $result[] = [
                'class' => $class,
                'short_name' => class_basename($class),
                'is_parent' => isset($parentClasses[$class]),
                'states' => $states,
                'max_retries' => $health ? (int) $health['max_retries'] : 0,
                'oldest_running_sec' => $health && $health['oldest_running_sec'] !== null
                    ? (int) $health['oldest_running_sec']
                    : null,
            ];
        }

        return $result;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, array<string, int>>
     */
    private function stepStatePivot(array $rows): array
    {
        $pivot = [];
        foreach ($rows as $row) {
            $class = $row['class'] ?? '(no class)';
            $state = $this->displayState(class_basename($row['state']), $row['is_throttled']);
            if (! isset($pivot[$class])) {
                $pivot[$class] = [];
            }
            $pivot[$class][$state] = ($pivot[$class][$state] ?? 0) + (int) $row['total'];
        }
        ksort($pivot);

        return $pivot;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private function stepStateTotals(array $rows): array
    {
        $totals = [];
        foreach ($rows as $row) {
            $state = $this->displayState(class_basename($row['state']), $row['is_throttled']);
            $totals[$state] = ($totals[$state] ?? 0) + (int) $row['total'];
        }

        return $totals;
    }

    /** @return array<int, array<string, mixed>> */
    private function stepCountRows(string $prefix, string $table): array
    {
        return Cache::remember("system.steps.{$prefix}.counts", 3, static function () use ($table) {
            return DB::table($table)
                ->select('class', 'state', 'is_throttled', DB::raw('COUNT(*) as total'))
                ->groupBy('class', 'state', 'is_throttled')
                ->get()
                ->map(static fn (object $row): array => (array) $row)
                ->all();
        });
    }

    /** @return array<string, array<string, mixed>> */
    private function stepHealthRows(string $prefix, string $table): array
    {
        return Cache::remember("system.steps.{$prefix}.health", 3, fn (): array => $this->queryStepHealthRows($table));
    }

    /** @return array<string, array<string, mixed>> */
    private function queryStepHealthRows(string $table): array
    {
        $activeStates = [
            'StepDispatcher\\States\\Pending',
            'StepDispatcher\\States\\Dispatched',
            'StepDispatcher\\States\\Running',
            'StepDispatcher\\States\\Failed',
        ];

        return DB::table($table)
            ->select(
                'class',
                DB::raw('MAX(retries) as max_retries'),
                DB::raw("MAX(CASE WHEN state = 'StepDispatcher\\\\States\\\\Running' THEN TIMESTAMPDIFF(SECOND, started_at, NOW()) END) as oldest_running_sec")
            )
            ->whereIn('state', $activeStates)
            ->groupBy('class')
            ->get()
            ->keyBy('class')
            ->map(static fn (object $row): array => (array) $row)
            ->all();
    }

    private function assertPrefix(string $prefix): void
    {
        if (! array_key_exists($prefix, self::PREFIX_MAP)) {
            abort(404);
        }
    }

    private function stepsTable(string $prefix): string
    {
        return Steps::normalise(self::PREFIX_MAP[$prefix]).'steps';
    }

    private function displayState(string $state, mixed $isThrottled): string
    {
        if ($state === 'Pending' && $isThrottled) {
            return 'Throttled';
        }

        return $state;
    }

    /**
     * Classes that have ever spawned children, detected from the
     * prefix-scoped steps table itself. A class is "parent" if ANY
     * of its rows has `child_block_uuid` set — catches runtime
     * parents that only declare their child block at execution time.
     *
     * @return array<int, string>
     */
    private function parentClasses(string $prefix): array
    {
        $table = $this->stepsTable($prefix);

        return Cache::remember("system.steps.{$prefix}.parent-classes", 15, static function () use ($table): array {
            return DB::table($table)
                ->whereNotNull('child_block_uuid')
                ->distinct()
                ->pluck('class')
                ->all();
        });
    }
}
