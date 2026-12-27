<?php

declare(strict_types=1);

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Support\ExchangeMonogram;
use App\Support\ShortAge;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\ExchangeSymbol;
use Kraite\Core\Models\MarketRegimeSnapshot;
use Kraite\Core\Support\Fleet\FleetMetricsCollector;
use Kraite\Core\Support\Fleet\FleetMetricsRepository;
use Kraite\Core\Support\MaintenanceMode;
use Kraite\Core\Support\MarketRegime\Bscs;

final class DashboardController extends Controller
{
    public function index(): View
    {
        return view('system.dashboard', ['overview' => $this->overview()]);
    }

    /**
     * The full overview payload the dashboard polls. Same shape as the
     * server-side seed so the Alpine state swaps wholesale on every tick.
     */
    public function data(): JsonResponse
    {
        return response()->json($this->overview());
    }

    /**
     * Everything on the overview page in one payload. Ingestion writes its
     * timestamps in its own APP_TIMEZONE while admin runs UTC, so every age /
     * window comparison against ingestion-written rows happens at the DB level
     * with MySQL's NOW() — never PHP's now().
     *
     * @return array<string, mixed>
     */
    private function overview(): array
    {
        // A section that failed is null, never an empty list: the page must
        // say "unavailable", not "nothing there".
        $fleet = $this->section(fn () => app(FleetMetricsRepository::class)->all(), null);

        return [
            'kpis' => $this->kpis(),
            'regime' => $this->section(fn () => $this->regime(), $this->emptyRegime()),
            'deploy' => $fleet === null ? null : $this->deploy($fleet),
            'revenue' => $this->section(fn () => $this->revenue(), [
                'mrr' => null,
                'topups_today' => null,
                'topups_count' => null,
                'wallet_float' => null,
            ]),
            'venues' => $this->section(fn () => $this->venues(), null),
            'incidents' => $this->section(fn () => $this->incidents(), null),
            'fleet' => $fleet,
        ];
    }

    /** @return array<string, mixed> */
    private function emptyRegime(): array
    {
        return [
            'score' => null,
            'band' => null,
            'is_stale' => true,
            'posture' => 'No signal yet',
            'unavailable' => true,
            'sparkline' => [],
        ];
    }

    /**
     * Overview sections degrade to a placeholder instead of taking the whole
     * page down — the dashboard must stay coherent when half the back-end is
     * missing (dev database without core tables, mid-deploy outages). The
     * failure still reports to the log so a broken section is not silent.
     */
    private function section(callable $callback, mixed $fallback): mixed
    {
        return rescue($callback, $fallback);
    }

    /**
     * @return array<string, mixed>
     */
    private function kpis(): array
    {
        return [
            'traders' => $this->section(fn () => $this->tradersKpi(), [
                'count' => null,
                'signups_24h' => null,
                'delta_pct' => null,
            ]),
            'tradeable' => $this->section(
                fn () => Cache::remember('system.dashboard.kpi.tradeable', 60, fn () => $this->tradeableKpi()),
                ['total' => null, 'longs' => null, 'shorts' => null, 'exchanges' => []],
            ),
            'capital' => $this->section(
                fn () => Cache::remember('system.dashboard.kpi.capital', 60, fn () => $this->capitalKpi()),
                ['aum' => null, 'delta_pct' => null, 'accounts' => null],
            ),
            'throughput' => $this->section(fn () => $this->throughputKpi(), ['fleets' => []]),
            'open_positions' => $this->section(
                fn () => (int) DB::table('positions')->where('is_open', 1)->count(),
                null,
            ),
        ];
    }

    /**
     * @return array{count: int, signups_24h: int, delta_pct: float|null}
     */
    private function tradersKpi(): array
    {
        // A "trader" is an active user with at least one active trading
        // account — sysadmins and half-finished signups never count.
        $tradersWithActiveAccount = static function ($query): void {
            $query->where('users.is_active', true)
                ->whereExists(static function ($accounts): void {
                    $accounts->from('accounts')
                        ->whereColumn('accounts.user_id', 'users.id')
                        ->where('accounts.is_active', true)
                        ->whereNull('accounts.deleted_at');
                });
        };

        // Users are written by the web apps (UTC frame), so a PHP-side window
        // is safe here — and it keeps this query portable across drivers.
        $count = (int) DB::table('users')->where($tradersWithActiveAccount)->count();
        $signups = (int) DB::table('users')
            ->where($tradersWithActiveAccount)
            ->where('created_at', '>=', now()->subDay())
            ->count();
        $previous = $count - $signups;

        return [
            'count' => $count,
            'signups_24h' => $signups,
            // A flat day renders no badge rather than a noisy "+0.0%".
            'delta_pct' => ($previous > 0 && $signups > 0) ? round(($signups / $previous) * 100, 1) : null,
        ];
    }

    /**
     * Total tradeable tokens per exchange, split by direction. Delegated to
     * the ExchangeSymbol::tradeable() scope so the tile always matches the
     * live trader's exact tradeable definition.
     *
     * @return array<string, mixed>
     */
    private function tradeableKpi(): array
    {
        $rows = ExchangeSymbol::query()
            ->tradeable()
            ->join('api_systems', 'api_systems.id', '=', 'exchange_symbols.api_system_id')
            ->where('api_systems.is_exchange', true)
            ->select(
                'api_systems.name as exchange',
                'exchange_symbols.direction',
                DB::raw('COUNT(*) as total'),
            )
            ->groupBy('api_systems.name', 'exchange_symbols.direction')
            ->get();

        $exchanges = $this->groupTradeableExchanges($rows);

        $longs = array_sum(array_column($exchanges, 'longs'));
        $shorts = array_sum(array_column($exchanges, 'shorts'));

        return [
            'total' => $longs + $shorts,
            'longs' => $longs,
            'shorts' => $shorts,
            'exchanges' => array_values($exchanges),
        ];
    }

    /**
     * @param  Collection<int, ExchangeSymbol>  $rows
     * @return array<string, array{name: string, mono: string, longs: int, shorts: int}>
     */
    private function groupTradeableExchanges(Collection $rows): array
    {
        $exchanges = [];
        foreach ($rows as $row) {
            $name = (string) $row->exchange;
            $exchanges[$name] ??= ['name' => $name, 'mono' => ExchangeMonogram::for($name), 'longs' => 0, 'shorts' => 0];
            if ($row->direction === 'LONG') {
                $exchanges[$name]['longs'] += (int) $row->total;
            } elseif ($row->direction === 'SHORT') {
                $exchanges[$name]['shorts'] += (int) $row->total;
            }
        }

        return $exchanges;
    }

    /**
     * Dispatcher throughput per fleet: steps genuinely processing (Running
     * leaf steps — orchestrator rows excluded) against the pending backlog.
     * Same definitions as the Engine page's tiles.
     *
     * @return array{fleets: array<string, array{processing: int, pending: int}>}
     */
    private function throughputKpi(): array
    {
        return Cache::remember('system.dashboard.kpi.throughput', 10, function (): array {
            $fleets = [];

            foreach (['default' => 'steps', 'trading' => 'trading_steps'] as $fleet => $table) {
                if (! Schema::hasTable($table)) {
                    continue;
                }

                $fleets[$fleet] = [
                    'processing' => (int) DB::table($table)
                        ->where('state', 'StepDispatcher\\States\\Running')
                        ->whereNull('child_block_uuid')
                        ->count(),
                    'pending' => (int) DB::table($table)
                        ->where('state', 'StepDispatcher\\States\\Pending')
                        ->count(),
                ];
            }

            return ['fleets' => $fleets];
        });
    }

    /**
     * AUM = latest exchange-reported wallet balance per active account,
     * summed. Delta compares against the same sum anchored 24h back.
     *
     * @return array{aum: float, delta_pct: float|null}
     */
    private function capitalKpi(): array
    {
        $aum = $this->balanceSumAt(false);
        $dayAgo = $this->balanceSumAt(true);

        $deltaPct = $dayAgo > 0
            ? round((($aum - $dayAgo) / $dayAgo) * 100, 1)
            : null;

        return [
            'aum' => $aum,
            // A flat day renders no badge rather than a noisy "+0.0%" —
            // same convention as the traders tile.
            'delta_pct' => $deltaPct === 0.0 ? null : $deltaPct,
            'accounts' => (int) Account::query()->toBase()
                ->where('is_active', true)
                ->count(),
        ];
    }

    private function balanceSumAt(bool $previousDay): float
    {
        $latestIds = DB::table('account_balance_history')
            ->select(DB::raw('MAX(id)'))
            ->when($previousDay, fn ($q) => $q->whereRaw('created_at <= DATE_SUB(NOW(), INTERVAL 24 HOUR)'))
            ->groupBy('account_id');

        $sum = DB::table('account_balance_history as abh')
            ->join('accounts', 'accounts.id', '=', 'abh.account_id')
            ->where('accounts.is_active', true)
            ->whereNull('accounts.deleted_at')
            ->whereIn('abh.id', $latestIds)
            ->sum('abh.total_wallet_balance');

        return (float) $sum;
    }

    /**
     * Real BSCS state: score 0-100 into the four core regime bands, plus the
     * posture each band drives. There is no manual override: an armed
     * cooldown cannot be bypassed.
     *
     * @return array<string, mixed>
     */
    private function regime(): array
    {
        // Accessors instead of toArray(): the lossless dump also computes
        // portfolio risk, which this panel doesn't render — no point paying
        // its queries on every poll.
        $index = Bscs::current();
        $band = $index->band()?->value;

        return [
            'score' => $index->score(),
            'band' => $band,
            'is_stale' => $index->isStale(),
            'posture' => $this->regimePosture($band),
            'unavailable' => false,
            'sparkline' => $this->regimeSparkline(),
        ];
    }

    private function regimePosture(?string $band): string
    {
        return match ($band) {
            'calm' => 'No posture change',
            'elevated' => 'Monitoring — no auto action',
            'fragile' => 'Margin slice reduced on new opens',
            'critical' => 'New opens blocked',
            default => 'No signal yet',
        };
    }

    /** @return array<int, array<string, mixed>> */
    private function regimeSparkline(): array
    {
        return MarketRegimeSnapshot::query()
            ->orderByDesc('computed_at')
            ->limit(30)
            ->get(['computed_at', 'bscs_score', 'bscs_band'])
            ->map(fn ($snapshot) => [
                't' => $snapshot->computed_at?->toIso8601String(),
                'score' => (int) $snapshot->bscs_score,
                'band' => $snapshot->bscs_band,
            ])
            ->reverse()
            ->values()
            ->all();
    }

    /**
     * Rollout state derived from the fleet heartbeat's reported core version.
     * Hosts that report no version (snapshots predating the version field)
     * are excluded from the drift math.
     *
     * @param  array<int, array<string, mixed>>  $fleet
     * @return array<string, mixed>
     */
    private function deploy(array $fleet): array
    {
        $reporting = array_values(array_filter(
            $fleet,
            static fn (array $row): bool => ($row['version'] ?? null) !== null,
        ));

        if ($reporting === []) {
            return $this->emptyDeploy();
        }

        $versions = array_unique(array_map(static fn (array $r): string => (string) $r['version'], $reporting));
        usort($versions, static fn (string $a, string $b): int => version_compare(ltrim($b, 'v'), ltrim($a, 'v')));
        $lagging = array_values(array_filter(
            $reporting,
            static fn (array $r): bool => $r['version'] !== $versions[0],
        ));

        return [
            'version' => $versions[0],
            'reporting' => count($reporting),
            'on_latest' => count($reporting) - count($lagging),
            'lagging' => $this->laggingFleetRows($lagging),
            'in_sync' => count($versions) === 1,
        ];
    }

    /** @return array<string, mixed> */
    private function emptyDeploy(): array
    {
        return [
            'version' => null,
            'reporting' => 0,
            'on_latest' => 0,
            'lagging' => [],
            'in_sync' => null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $lagging
     * @return array<int, array{hostname: mixed, version: mixed}>
     */
    private function laggingFleetRows(array $lagging): array
    {
        return array_map(static fn (array $row): array => [
            'hostname' => $row['hostname'],
            'version' => $row['version'],
        ], $lagging);
    }

    /**
     * Billing snapshot: committed monthly run-rate, today's confirmed
     * top-ups, and the float held across every user wallet.
     *
     * @return array<string, mixed>
     */
    private function revenue(): array
    {
        return Cache::remember('system.dashboard.revenue', 30, function (): array {
            $mrr = (float) DB::table('users')
                ->join('subscriptions', 'subscriptions.id', '=', 'users.subscription_id')
                ->where('users.is_active', true)
                ->whereNull('users.subscription_paused_at')
                ->sum('subscriptions.monthly_rate_usdt');

            // Top-ups are written by the web apps (UTC frame) — PHP-side day
            // boundary is safe and keeps the query portable across drivers.
            $topups = DB::table('wallet_transactions')
                ->where('type', 'credit_topup')
                ->where('created_at', '>=', now()->startOfDay())
                ->selectRaw('COALESCE(SUM(amount_usdt), 0) as total, COUNT(*) as payments')
                ->firstOrFail();

            return [
                'mrr' => round($mrr, 2),
                'topups_today' => round((float) $topups->total, 2),
                'topups_count' => (int) $topups->payments,
                'wallet_float' => round((float) DB::table('users')->sum('wallet_balance_usdt'), 2),
            ];
        });
    }

    /**
     * Per-exchange connectivity over the trailing hour, straight from
     * api_request_logs: average latency, error rate, a 6-bucket latency
     * sparkline, and the active-account count per venue. Rows that never
     * completed (in-flight or timed out before logging a response) are
     * excluded — the error rate reads "of completed calls".
     *
     * @return array<int, array<string, mixed>>
     */
    private function venues(): array
    {
        return Cache::remember('system.dashboard.venues', 30, fn (): array => $this->buildVenues());
    }

    /**
     * @return array<int, array{name: string, mono: string, status: string, latency_ms: int|null, error_pct: float|null, accounts: int, spark: array<int, int>}>
     */
    private function buildVenues(): array
    {
        $exchanges = DB::table('api_systems')
            ->where('is_exchange', true)
            ->orderBy('id')
            ->get(['id', 'name', 'canonical']);

        $stats = $this->venueStats();
        $sparks = $this->venueSparks();
        $accounts = $this->venueAccountCounts();

        return $exchanges->map(
            fn (\stdClass $exchange): array => $this->formatVenue($exchange, $stats, $sparks, $accounts),
        )->values()->all();
    }

    /** @return Collection<int|string, \stdClass> */
    private function venueStats(): Collection
    {
        return DB::table('api_request_logs')
            ->selectRaw('api_system_id, COUNT(*) as total, SUM(http_response_code >= 400) as errors, ROUND(AVG(duration)) as avg_ms')
            ->whereRaw('created_at >= DATE_SUB(NOW(), INTERVAL 60 MINUTE)')
            ->whereNotNull('completed_at')
            ->groupBy('api_system_id')
            ->get()
            ->keyBy('api_system_id');
    }

    /** @return Collection<int|string, Collection<int, \stdClass>> */
    private function venueSparks(): Collection
    {
        // Latency trend = the last 12 completed calls per venue, in call
        // order. Time-bucketed averages read as crashes-to-zero on venues
        // whose cron cadence leaves most buckets empty.
        $sparkRows = DB::table('api_request_logs')
            ->select('api_system_id', 'duration', DB::raw('ROW_NUMBER() OVER (PARTITION BY api_system_id ORDER BY id DESC) as rn'))
            ->whereRaw('created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)')
            ->whereNotNull('completed_at');

        return DB::query()
            ->fromSub($sparkRows, 'recent')
            ->where('rn', '<=', 12)
            ->orderBy('api_system_id')
            ->orderByDesc('rn')
            ->get()
            ->groupBy('api_system_id');
    }

    /** @return Collection<int|string, \stdClass> */
    private function venueAccountCounts(): Collection
    {
        return Account::query()->toBase()
            ->where('is_active', true)
            ->select('api_system_id', DB::raw('COUNT(*) as total'))
            ->groupBy('api_system_id')
            ->get()
            ->keyBy('api_system_id');
    }

    /**
     * @param  Collection<int|string, \stdClass>  $stats
     * @param  Collection<int|string, Collection<int, \stdClass>>  $sparks
     * @param  Collection<int|string, \stdClass>  $accounts
     * @return array{name: string, mono: string, status: string, latency_ms: int|null, error_pct: float|null, accounts: int, spark: array<int, int>}
     */
    private function formatVenue(\stdClass $exchange, Collection $stats, Collection $sparks, Collection $accounts): array
    {
        $stat = $stats->get($exchange->id);
        $total = (int) ($stat->total ?? 0);
        $errors = (int) ($stat->errors ?? 0);
        $errorPct = $total > 0 ? round(($errors / $total) * 100, 2) : null;

        $spark = ($sparks->get($exchange->id) ?? collect())
            ->map(fn (\stdClass $row): int => (int) $row->duration)
            ->values()
            ->all();

        return [
            'name' => $exchange->name,
            'mono' => ExchangeMonogram::for((string) $exchange->canonical, $exchange->name),
            'status' => $this->venueStatus($total, $errorPct),
            'latency_ms' => $stat !== null ? (int) $stat->avg_ms : null,
            'error_pct' => $errorPct,
            'accounts' => (int) ($accounts->get($exchange->id)->total ?? 0),
            'spark' => $spark,
        ];
    }

    private function venueStatus(int $total, ?float $errorPct): string
    {
        return match (true) {
            $total === 0 => 'idle',
            $errorPct >= 50 => 'down',
            $errorPct >= 5 => 'degraded',
            default => 'operational',
        };
    }

    /**
     * Latest occurrence per notification canonical, newest first — the real
     * platform event feed. Ages are measured against the database clock
     * (ingestion writes these rows in its own timezone).
     *
     * @return array<int, array<string, mixed>>
     */
    private function incidents(): array
    {
        return Cache::remember('system.dashboard.incidents', 30, function (): array {
            $latestPerCanonical = DB::table('notification_logs')
                ->select(DB::raw('MAX(id)'))
                ->groupBy('canonical');

            $rows = DB::table('notification_logs')
                ->leftJoin('notifications', 'notifications.canonical', '=', 'notification_logs.canonical')
                ->whereIn('notification_logs.id', $latestPerCanonical)
                ->orderByDesc('notification_logs.id')
                ->limit(8)
                ->get([
                    'notification_logs.canonical',
                    'notification_logs.channel',
                    'notification_logs.created_at',
                    'notifications.default_severity',
                    DB::raw('CURRENT_TIMESTAMP as db_now'),
                ]);

            return $rows->map(fn ($row): array => [
                'title' => ucfirst(str_replace('_', ' ', (string) $row->canonical)),
                'channel' => $row->channel,
                'severity' => $this->incidentSeverity((string) $row->canonical, $row->default_severity),
                'age' => ShortAge::format($this->secondsBetween($row->created_at, $row->db_now) ?? 0),
            ])->all();
        });
    }

    /**
     * Colour follows the severity stored for the notification type. Recoveries
     * and completions read green. A type with no stored severity is judged by
     * its name.
     */
    private function incidentSeverity(string $canonical, ?string $storedSeverity): string
    {
        if (str_contains($canonical, 'recovered') || str_contains($canonical, 'completed') || str_contains($canonical, 'connected')) {
            return 'good';
        }

        return match ($storedSeverity) {
            'critical' => 'bad',
            'high', 'medium' => 'warn',
            'low', 'info' => 'mute',
            default => $this->incidentSeverityByName($canonical),
        };
    }

    private function incidentSeverityByName(string $canonical): string
    {
        return match (true) {
            str_contains($canonical, 'blacklisted'),
            str_contains($canonical, 'circuit_breaker') => 'bad',
            str_contains($canonical, 'alert'),
            str_contains($canonical, 'failed'),
            str_contains($canonical, 'rate_limit'),
            str_contains($canonical, 'not_whitelisted'),
            str_contains($canonical, 'reconnect'),
            str_contains($canonical, 'delisting') => 'warn',
            default => 'mute',
        };
    }

    /** Both stamps come from the database, so no application timezone is involved. */
    private function secondsBetween(?string $then, string $now): ?int
    {
        if ($then === null) {
            return null;
        }

        return max(0, CarbonImmutable::parse($now)->getTimestamp() - CarbonImmutable::parse($then)->getTimestamp());
    }

    /**
     * Vitals JSON for the dashboard's top ribbon — server load, dispatcher
     * throughput, slow-query counts. Polled every 5 s by the ribbon.
     * Was previously /system/heartbeat/data; the standalone Heartbeat
     * surface was retired once its only consumer became this dashboard.
     */
    public function health(): JsonResponse
    {
        // Each section degrades independently (same policy as data()):
        // a missing table on one probe must not blank the whole panel.
        return response()->json([
            'server' => $this->section(fn (): array => $this->serverMetrics(), [
                'hostname' => null,
                'cpu_percent' => null,
                'ram_used_mb' => null,
                'ram_total_mb' => null,
                'hdd_used_gb' => null,
                'hdd_total_gb' => null,
            ]),
            'step_dispatcher' => $this->section(fn (): array => $this->stepDispatcherSummary(), [
                'state' => 'unavailable',
                'running' => false,
                'last_tick_age_seconds' => null,
            ]),
            'slow_queries' => $this->section(fn (): array => $this->slowQueries(), ['last_hour_count' => null]),
        ]);
    }

    /**
     * Vitals of the host actually serving the console (the web box), read by
     * the same collector as the fleet heartbeat. A probe that cannot be read
     * yields null, so the panel shows "—".
     *
     * @return array{hostname: string|null, cpu_percent: float|null, ram_used_mb: int|null, ram_total_mb: int|null, hdd_used_gb: float|null, hdd_total_gb: float|null}
     */
    private function serverMetrics(): array
    {
        $hostname = gethostname() ?: null;
        $vitals = app(FleetMetricsCollector::class)->collect($hostname ?? 'unknown');

        return [
            'hostname' => $hostname,
            'cpu_percent' => $vitals['cpu']['percent'],
            'ram_used_mb' => $vitals['ram']['used_mb'],
            'ram_total_mb' => $vitals['ram']['total_mb'],
            'hdd_used_gb' => $vitals['disk']['used_gb'],
            'hdd_total_gb' => $vitals['disk']['total_gb'],
        ];
    }

    /**
     * Dispatcher pulse across BOTH step fleets — calculation
     * (`steps_dispatcher`) and trading (`trading_steps_dispatcher`). Each
     * fleet is paused (deliberately, by an operator or a deploy), running
     * (ticked inside the last 2 minutes) or stalled. A stalled fleet wins over
     * a paused one: a green or amber pulse with a dead fleet would be the most
     * expensive kind of false comfort. The age is the oldest among the fleets
     * in the reported state.
     *
     * Ages are measured against the database clock: ingestion writes
     * last_tick_completed in its own app timezone, so any PHP- or
     * browser-side diff drifts by the timezone delta.
     *
     * @return array{state: string, running: bool, last_tick_age_seconds: int|null}
     */
    private function stepDispatcherSummary(): array
    {
        $ages = [];

        foreach (['steps_dispatcher' => '', 'trading_steps_dispatcher' => 'trading'] as $table => $prefix) {
            $tick = DB::table($table)
                ->selectRaw('MAX(last_tick_completed) as latest, MAX(CASE WHEN can_dispatch = 1 THEN last_tick_completed END) as dispatchable, CURRENT_TIMESTAMP as db_now')
                ->firstOrFail();

            $dispatchableAge = $this->secondsBetween($tick->dispatchable, $tick->db_now);

            $state = match (true) {
                MaintenanceMode::isStepsDispatchPaused($prefix) => 'paused',
                $dispatchableAge !== null && $dispatchableAge <= 120 => 'running',
                default => 'stalled',
            };

            $ages[$state][] = $this->secondsBetween($tick->latest, $tick->db_now);
        }

        $state = isset($ages['stalled']) ? 'stalled' : (isset($ages['paused']) ? 'paused' : 'running');

        return [
            'state' => $state,
            'running' => $state === 'running',
            'last_tick_age_seconds' => in_array(null, $ages[$state], true) ? null : max($ages[$state]),
        ];
    }

    private function slowQueries(): array
    {
        return [
            'last_hour_count' => DB::table('slow_queries')
                ->whereRaw('created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)')
                ->count(),
        ];
    }
}
