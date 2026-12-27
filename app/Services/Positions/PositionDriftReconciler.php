<?php

declare(strict_types=1);

namespace App\Services\Positions;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\ApiSnapshot;
use Kraite\Core\Models\Order;
use Kraite\Core\Models\Position;

/**
 * Compares one account's open positions and orders with the exchange picture
 * the engine saved. It never calls the exchange.
 *
 * @phpstan-type ScalarValue int|float|string|bool|null
 * @phpstan-type PositionData array<string, ScalarValue>
 * @phpstan-type RawExchangeData array<string, ScalarValue>
 * @phpstan-type PairOrderData array<string, ScalarValue|PositionData|RawExchangeData|array<int, string>>
 */
final class PositionDriftReconciler
{
    private const POSITION_DRIFT_FIELDS = ['quantity', 'entry_price', 'leverage', 'margin', 'margin_mode'];

    private const ORDER_DRIFT_FIELDS = ['status', 'side', 'type', 'price', 'quantity'];

    private const NUMERIC_FIELDS = ['quantity', 'price', 'entry_price', 'margin'];

    // Price fields where exchange-reported precision exceeds what we store
    // (e.g. Binance returns a 13-decimal volume-weighted entry while we
    // persist the fill price). Broker-side averaging shifts the reported
    // entry by fractions of a tick per fill — real drift is orders of
    // magnitude larger — so a 10bp (0.1%) band absorbs rounding without
    // letting actual desync slip through.
    private const PRICE_TOLERANCE_FIELDS = ['price', 'entry_price'];

    private const PRICE_TOLERANCE = '0.001';

    private const COMPARATOR_ORDER_STATUSES = ['NEW', 'PARTIALLY_FILLED', 'FILLED'];

    private const PAIR_STATUS_SYNCED = 'synced';

    private const PAIR_STATUS_DRIFT = 'drift';

    private const PAIR_STATUS_DB_ONLY = 'db_only';

    private const PAIR_STATUS_EXCHANGE_ONLY = 'exchange_only';

    private const PAIR_STATUS_TRANSIENT = 'transient';

    /**
     * "Can't verify from here" — the exchange-side picture for this row
     * doesn't exist yet (no snapshot at all, or the row's order type lives
     * on an exchange endpoint the engine doesn't snapshot yet). Explicitly
     * NOT drift: the comparator refuses to claim desync it can't prove.
     */
    private const PAIR_STATUS_UNVERIFIED = 'unverified';

    /**
     * Kraite order types that exist ONLY on the exchange's algo/plan
     * endpoint (post Dec-2025 Binance algo migration) — absent from the
     * open-orders snapshot BY DESIGN. Without an algo snapshot their
     * absence proves nothing.
     */
    private const ALGO_ENDPOINT_TYPES = ['STOP-LIMIT', 'STOP-MARKET', 'TRAILING-STOP', 'PROFIT-MARKET'];

    /** Whether the account has an algo-orders snapshot (any content). */
    private bool $algoSnapshotPresent = false;

    /**
     * Kraite's internal type labels ↔ the broader set of labels an exchange
     * can return for the same functional order. E.g. Kraite's "PROFIT-LIMIT"
     * is placed on Binance as a plain reduce-only "LIMIT" (post Dec-2025
     * algo migration) but older responses may still tag it "TAKE_PROFIT".
     */
    private const TYPE_ALIASES = [
        'PROFIT-LIMIT' => ['LIMIT', 'TAKE_PROFIT', 'TAKE_PROFIT_LIMIT'],
        'PROFIT-MARKET' => ['MARKET', 'TAKE_PROFIT_MARKET'],
        'STOP-LIMIT' => ['STOP', 'STOP_LIMIT'],
        'STOP-MARKET' => ['STOP_MARKET'],
        'TRAILING-STOP' => ['TRAILING_STOP_MARKET'],
    ];

    /**
     * Cross-exchange order status equivalents. Binance's REST shape uses
     * "NEW"; BitGet uses "LIVE"; Bybit historically used "ACTIVE". Bucket
     * them all into the same "open and resting" bucket so the comparator
     * doesn't flag drift purely on terminology.
     */
    private const STATUS_ALIASES = [
        'NEW' => ['LIVE', 'ACTIVE', 'OPEN'],
        'PARTIALLY_FILLED' => ['PARTIAL_FILL', 'PARTIALLYFILLED', 'PARTIALLY-FILLED'],
        'FILLED' => ['CLOSED', 'EXECUTED'],
    ];

    /**
     * Order types whose "natural" exchange-side quantity is the WHOLE
     * position at trigger time (BitGet plan orders, etc.). They report
     * size=0 because nothing is bound; the order will close whatever is
     * open when the trigger fires. Suppress qty drift on these when the
     * exchange-reported quantity is zero — comparing against the DB's
     * intended qty would always flag false drift.
     */
    private const CLOSE_POSITION_TYPES = [
        'PROFIT-LIMIT', 'PROFIT-MARKET', 'STOP-LIMIT', 'STOP-MARKET', 'TRAILING-STOP',
    ];

    public function __construct(
        private readonly PositionFigures $figures,
        private readonly PositionLadderProjections $projections,
    ) {}

    /** @return array<string, mixed> */
    public function report(Account $account): array
    {
        $dbPositions = $this->comparisonPositions($account);
        [$pairs, $orphanOrders, $exchangeAsOfSeconds, $snapshotsPresent] = $this->comparisonData($account, $dbPositions);

        return [
            'account' => $this->comparisonAccountPayload($account),
            'pairs' => $pairs,
            'orphan_orders' => $orphanOrders,
            'exchange_as_of_seconds' => $exchangeAsOfSeconds,
            'exchange_snapshots_missing' => ! $snapshotsPresent,
        ];
    }

    /**
     * @param  EloquentCollection<int, Position>  $dbPositions
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>, 2: int|null, 3: bool}
     */
    private function comparisonData(Account $account, EloquentCollection $dbPositions): array
    {
        [$exchangePositions, $exchangeOrders, $asOfSeconds, $snapshotsPresent, $oldestAt, $ordersAt] = $this->exchangeStateFromSnapshots($account);
        $tokenInfoBySymbol = $this->tokenInfoBySymbol($dbPositions);
        [$pairs, $matched] = $this->buildPairs($account, $dbPositions, $exchangePositions, $exchangeOrders, [], $tokenInfoBySymbol);
        $pairs = $this->applySnapshotFreshness($pairs, $dbPositions, $snapshotsPresent, $oldestAt, $ordersAt);
        $pairs = collect($pairs)->sortBy(fn (array $pair) => $pair['db']['opened_seconds_ago'] ?? PHP_INT_MAX)->values()->all();

        return [$pairs, $this->buildOrphanOrders($exchangeOrders, $matched), $asOfSeconds, $snapshotsPresent];
    }

    /** @return array{id: int, name: string, exchange: string, can_trade: bool} */
    private function comparisonAccountPayload(Account $account): array
    {
        return [
            'id' => $account->id,
            'name' => $account->name,
            'exchange' => $account->apiSystem?->name ?? 'Unknown',
            'can_trade' => (bool) $account->can_trade,
        ];
    }

    /** @return EloquentCollection<int, Position> */
    private function comparisonPositions(Account $account): EloquentCollection
    {
        // Age is computed against the database clock in the connection's UTC frame.
        return $account->positions()
            ->whereIn('status', PositionFigures::OPEN_STATUSES)
            ->select('positions.*')
            ->selectRaw($this->figures->secondsBetween('COALESCE(opened_at, created_at)').' as opened_seconds_ago')
            // Every order: a cancelled rung still counts in the average entry
            // for what it bought before the cancellation.
            ->with(['exchangeSymbol.symbol', 'orders'])
            ->get();
    }

    /**
     * @param  EloquentCollection<int, Position>  $dbPositions
     * @return array<string, array{token: string|null, token_image: string|null}>
     */
    private function tokenInfoBySymbol(EloquentCollection $dbPositions): array
    {
        $tokenInfoBySymbol = [];
        foreach ($dbPositions as $position) {
            $pair = $this->figures->pairName($position);
            if ($pair && $position->exchangeSymbol?->symbol) {
                $symbol = $position->exchangeSymbol->symbol;
                $tokenInfoBySymbol[$pair] = [
                    'token' => $symbol->token ?? null,
                    'token_image' => $symbol->image_url ?? null,
                ];
            }
        }

        return $tokenInfoBySymbol;
    }

    /**
     * @param  array<int, array<string, mixed>>  $pairs
     * @param  EloquentCollection<int, Position>  $dbPositions
     * @return array<int, array<string, mixed>>
     */
    private function applySnapshotFreshness(array $pairs, EloquentCollection $dbPositions, bool $snapshotsPresent, ?string $snapshotOldestAt, ?string $ordersSnapshotAt): array
    {
        if (! $snapshotsPresent) {
            return array_map(fn (array $pair): array => $this->unverifiedPair($pair), $pairs);
        }

        if ($snapshotOldestAt !== null) {
            $pairs = array_map(
                fn (array $pair): array => $this->protectRecentPositionPair($pair, $dbPositions, $snapshotOldestAt),
                $pairs,
            );
        }

        if ($ordersSnapshotAt !== null) {
            $ordersSnapTs = strtotime($ordersSnapshotAt);
            $pairs = array_map(
                fn (array $pair): array => $this->protectRecentOrderPair($pair, $ordersSnapTs),
                $pairs,
            );
        }

        return $pairs;
    }

    /**
     * @param  array<string, mixed>  $pair
     * @return array<string, mixed>
     */
    private function unverifiedPair(array $pair): array
    {
        $pair['status'] = self::PAIR_STATUS_UNVERIFIED;
        $pair['position_drift_fields'] = [];
        $pair['orders'] = array_map(
            fn (array $order): array => array_merge($order, ['status' => self::PAIR_STATUS_UNVERIFIED, 'drift_fields' => []]),
            $pair['orders'],
        );
        $pair['order_counts'] = $this->countStatuses($pair['orders']);

        return $pair;
    }

    /**
     * A position newer than the snapshot cannot be proven absent from the exchange.
     *
     * @param  array<string, mixed>  $pair
     * @param  EloquentCollection<int, Position>  $dbPositions
     * @return array<string, mixed>
     */
    private function protectRecentPositionPair(array $pair, EloquentCollection $dbPositions, string $snapshotOldestAt): array
    {
        $dbId = $pair['db']['id'] ?? null;
        if (! $this->openedAfterSnapshot($dbId, $dbPositions, $snapshotOldestAt)) {
            return $pair;
        }

        $pair['orders'] = array_map(
            fn (array $order): array => $order['status'] === self::PAIR_STATUS_DB_ONLY
                ? array_merge($order, ['status' => self::PAIR_STATUS_UNVERIFIED, 'drift_fields' => []])
                : $order,
            $pair['orders'],
        );
        $pair['order_counts'] = $this->countStatuses($pair['orders']);

        if ($pair['status'] === self::PAIR_STATUS_DB_ONLY) {
            $pair['status'] = self::PAIR_STATUS_UNVERIFIED;
        } else {
            $pair = $this->restorePairStatusIfDriftCleared($pair);
        }

        return $pair;
    }

    /** @param EloquentCollection<int, Position> $dbPositions */
    private function openedAfterSnapshot(mixed $dbId, EloquentCollection $dbPositions, string $snapshotOldestAt): bool
    {
        $openedAt = $dbId !== null
            ? (string) optional($dbPositions->firstWhere('id', $dbId))->getRawOriginal('opened_at')
            : '';

        return $openedAt !== '' && strtotime($openedAt) >= strtotime($snapshotOldestAt) - 60;
    }

    /**
     * @param  array<string, mixed>  $pair
     * @return array<string, mixed>
     */
    private function protectRecentOrderPair(array $pair, int|false $ordersSnapTs): array
    {
        $changed = false;
        $pair['orders'] = array_map(function (array $order) use ($ordersSnapTs, &$changed): array {
            $updatedAt = $order['db']['updated_at'] ?? null;
            // An order written after the snapshot cannot be judged by it,
            // whether its values differ or it is not there yet.
            if (in_array($order['status'], [self::PAIR_STATUS_DRIFT, self::PAIR_STATUS_DB_ONLY], true)
                && $updatedAt !== null && $updatedAt !== ''
                && strtotime($updatedAt) > $ordersSnapTs + 60) {
                $changed = true;

                return array_merge($order, ['status' => self::PAIR_STATUS_UNVERIFIED, 'drift_fields' => []]);
            }

            return $order;
        }, $pair['orders']);

        if (! $changed) {
            return $pair;
        }

        $pair['order_counts'] = $this->countStatuses($pair['orders']);

        return $this->restorePairStatusIfDriftCleared($pair);
    }

    /**
     * @param  array<string, mixed>  $pair
     * @return array<string, mixed>
     */
    private function restorePairStatusIfDriftCleared(array $pair): array
    {
        if ($pair['status'] === self::PAIR_STATUS_DRIFT
            && ! $this->hasOrderDrift($pair['orders'])
            && empty($pair['position_drift_fields'])) {
            $pair['status'] = self::PAIR_STATUS_SYNCED;
        }

        return $pair;
    }

    /**
     * The exchange-side picture from the engine's api_snapshots: open
     * positions (keyed map → list), open orders merged with algo orders
     * when that snapshot exists, and the age of the oldest snapshot used.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>, 2: int|null, 3: bool, 4: string|null, 5: string|null}
     */
    private function exchangeStateFromSnapshots(Account $account): array
    {
        $positions = ApiSnapshot::getFrom($account, 'account-positions');
        $openOrders = ApiSnapshot::getFrom($account, 'account-open-orders');
        $algoOrders = ApiSnapshot::getFrom($account, 'account-algo-orders');

        $this->algoSnapshotPresent = is_array($algoOrders);
        $snapshotsPresent = is_array($positions) || is_array($openOrders);

        $exchangePositions = collect($this->snapshotRows($positions))
            ->filter(fn ($pos) => abs((float) ($pos['positionAmt'] ?? $pos['size'] ?? $pos['contracts'] ?? 0)) > 0)
            ->values()
            ->all();

        $exchangeOrders = array_merge($this->snapshotRows($openOrders), $this->snapshotRows($algoOrders));

        [$age, $oldestAt, $ordersSnapshotAt] = $snapshotsPresent
            ? $this->snapshotFreshness($account)
            : [null, null, null];

        return [$exchangePositions, $exchangeOrders, $age, $snapshotsPresent, $oldestAt, $ordersSnapshotAt];
    }

    /** @return array<int, mixed> */
    private function snapshotRows(mixed $snapshot): array
    {
        return is_array($snapshot) ? array_values($snapshot) : [];
    }

    /** @return array{0: int|null, 1: string|null, 2: string|null} */
    private function snapshotFreshness(Account $account): array
    {
        // Oldest of the snapshots used — raw, for same-frame comparison
        // against positions.opened_at (both written by the trading apps).
        $oldestAt = $account->apiSnapshots()
            ->whereIn('canonical', ['account-positions', 'account-open-orders'])
            ->min('updated_at');
        $oldestAt = $oldestAt !== null ? (string) $oldestAt : null;

        $age = rescue(fn () => $account->apiSnapshots()
            ->whereIn('canonical', ['account-positions', 'account-open-orders'])
            ->selectRaw('MAX('.$this->figures->secondsBetween('updated_at').') as age')
            ->value('age'), null, false);
        $age = $age !== null ? (int) $age : null;

        // Freshness of the exchange ORDER picture specifically (open + algo
        // orders) — used below to ignore field-drift on an order that was
        // re-placed AFTER this snapshot was taken.
        $ordersSnapshotAt = $account->apiSnapshots()
            ->whereIn('canonical', ['account-open-orders', 'account-algo-orders'])
            ->min('updated_at');
        $ordersSnapshotAt = $ordersSnapshotAt !== null ? (string) $ordersSnapshotAt : null;

        return [$age, $oldestAt, $ordersSnapshotAt];
    }

    /**
     * @param  EloquentCollection<int, Position>  $dbPositions
     * @param  array<int, RawExchangeData>  $exchangePositions
     * @param  array<int, RawExchangeData>  $exchangeOrders
     * @param  array<string, array<string, mixed>>  $symbolConfigs
     * @param  array<string, array{token: string|null, token_image: string|null}>  $tokenInfoBySymbol
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, bool>}
     */
    private function buildPairs(Account $account, EloquentCollection $dbPositions, array $exchangePositions, array $exchangeOrders, array $symbolConfigs = [], array $tokenInfoBySymbol = []): array
    {
        [$exchangeOrdersByClientId, $exchangeOrdersByExchangeId] = $this->exchangeOrderIndices($exchangeOrders);
        $context = [
            'account_margin_mode' => strtoupper((string) ($account->margin_mode ?? '')),
            'exchange_orders' => $exchangeOrders,
            'exchange_orders_by_client_id' => $exchangeOrdersByClientId,
            'exchange_orders_by_exchange_id' => $exchangeOrdersByExchangeId,
            'symbol_configs' => $symbolConfigs,
            'token_info_by_symbol' => $tokenInfoBySymbol,
        ];
        $exchangeByKey = $this->exchangePositionsByKey($exchangePositions);
        $matched = [];
        $seenKeys = [];
        $pairs = $this->buildDatabasePairs($dbPositions, $exchangeByKey, $context, $matched, $seenKeys);
        $pairs = array_merge($pairs, $this->buildExchangeOnlyPairs($exchangeByKey, $context, $matched, $seenKeys));

        return [$pairs, $matched];
    }

    /**
     * @param  iterable<int, Position>  $dbPositions
     * @param  array<string, RawExchangeData>  $exchangeByKey
     * @param  array<string, mixed>  $context
     * @param  array<int, bool>  $matched
     * @param  array<string, bool>  $seenKeys
     * @return array<int, array<string, mixed>>
     */
    private function buildDatabasePairs(iterable $dbPositions, array $exchangeByKey, array $context, array &$matched, array &$seenKeys): array
    {
        $pairs = [];
        foreach ($dbPositions as $dbPos) {
            $symbol = $this->figures->pairName($dbPos);
            if (! $symbol) {
                continue;
            }
            $direction = $dbPos->direction;
            $key = $symbol.'|'.$direction;
            $seenKeys[$key] = true;
            $pairs[] = $this->buildPair($symbol, $direction, $dbPos, $exchangeByKey[$key] ?? null, $context, $matched);
        }

        return $pairs;
    }

    /**
     * @param  array<string, RawExchangeData>  $exchangeByKey
     * @param  array<string, mixed>  $context
     * @param  array<int, bool>  $matched
     * @param  array<string, bool>  $seenKeys
     * @return array<int, array<string, mixed>>
     */
    private function buildExchangeOnlyPairs(array $exchangeByKey, array $context, array &$matched, array $seenKeys): array
    {
        $pairs = [];
        foreach ($exchangeByKey as $key => $exchangePosition) {
            if (isset($seenKeys[$key])) {
                continue;
            }
            [$symbol, $direction] = explode('|', $key, 2);
            $pairs[] = $this->buildPair($symbol, $direction, null, $exchangePosition, $context, $matched);
        }

        return $pairs;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<int, bool>  $matched
     * @return array<string, mixed>
     */
    private function buildPair(string $symbol, string $direction, mixed $dbPos, ?array $exchPos, array $context, array &$matched): array
    {
        $position = $this->buildPairPositionSnapshot(
            $dbPos,
            $exchPos,
            $context['account_margin_mode'],
            $context['symbol_configs'][$symbol] ?? null,
            $direction,
        );
        $orders = $this->buildPairOrders(
            $dbPos,
            $symbol,
            $direction,
            $context['exchange_orders'],
            $context['exchange_orders_by_client_id'],
            $context['exchange_orders_by_exchange_id'],
            $matched,
        );
        $orders = $this->suppressTransientOrderDrift($orders, $this->isTransientPosition($position['db'], $position['is_active']));

        return $this->buildPairPayload($symbol, $direction, $dbPos, $context, $position, $orders);
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $position
     * @param  array<int, PairOrderData>  $orders
     * @return array<string, mixed>
     */
    private function buildPairPayload(string $symbol, string $direction, mixed $dbPos, array $context, array $position, array $orders): array
    {
        $status = $this->resolvePairStatus(
            $position['db'],
            $position['exchange'],
            $position['is_active'],
            $this->hasPairDrift($position['drift_fields'], $this->hasOrderDrift($orders)),
        );

        return [
            'symbol' => $symbol,
            'token' => $context['token_info_by_symbol'][$symbol]['token'] ?? null,
            'token_image' => $context['token_info_by_symbol'][$symbol]['token_image'] ?? null,
            'direction' => $direction,
            'status' => $status,
            'db' => $position['db'],
            'exchange' => $position['exchange'],
            'position_drift_fields' => $position['drift_fields'],
            'orders' => $orders,
            'order_counts' => $this->countStatuses($orders),
            'pnl_projections' => $this->projections->computePnlProjections($dbPos),
        ];
    }

    /** @param array<int, array<string, mixed>> $exchangePositions
     * @return array<string, array<string, mixed>>
     */
    private function exchangePositionsByKey(array $exchangePositions): array
    {
        $byKey = [];
        foreach ($exchangePositions as $position) {
            $symbol = $position['symbol'] ?? null;
            if (! $symbol) {
                continue;
            }

            $byKey[$symbol.'|'.$this->normalizeDirection($position)] = $position;
        }

        return $byKey;
    }

    /** @param array<int, array<string, mixed>> $exchangeOrders
     * @return array{0: array<string, int>, 1: array<string, int>}
     */
    private function exchangeOrderIndices(array $exchangeOrders): array
    {
        $byClientId = [];
        $byExchangeId = [];
        foreach ($exchangeOrders as $index => $order) {
            $clientId = $order['clientOrderId'] ?? $order['orderLinkId'] ?? $order['clientAlgoId'] ?? null;
            $exchangeId = $order['orderId'] ?? $order['id'] ?? $order['algoId'] ?? null;
            $this->indexExchangeOrder($byClientId, $clientId, $index);
            $this->indexExchangeOrder($byExchangeId, $exchangeId, $index);
        }

        return [$byClientId, $byExchangeId];
    }

    /** @param array<string, int> $indices */
    private function indexExchangeOrder(array &$indices, mixed $id, int $index): void
    {
        if ($id !== null && $id !== '') {
            $indices[(string) $id] = $index;
        }
    }

    /**
     * @param  RawExchangeData|null  $exchPos
     * @param  RawExchangeData|null  $symbolConfig
     * @return array{db: PositionData|null, exchange: PositionData|null, is_active: bool, drift_fields: array<int, string>}
     */
    private function buildPairPositionSnapshot(
        ?Position $dbPos,
        ?array $exchPos,
        string $accountMarginMode,
        ?array $symbolConfig,
        string $direction,
    ): array {
        $dbPosData = $dbPos ? $this->dbPositionData($dbPos, $accountMarginMode) : null;
        $dbPosData = $this->weightedPairPositionData($dbPosData, $dbPos, $direction);
        $exchPosData = $exchPos ? $this->exchangePositionData($exchPos, $symbolConfig) : null;
        $dbIsActive = $this->isActivePairPosition($dbPosData);

        return [
            'db' => $dbPosData,
            'exchange' => $exchPosData,
            'is_active' => $dbIsActive,
            'drift_fields' => $this->findPositionDriftFields($dbPosData, $exchPosData, $dbIsActive),
        ];
    }

    /**
     * @param  PositionData|null  $dbPosData
     * @return PositionData|null
     */
    private function weightedPairPositionData(?array $dbPosData, ?Position $dbPos, string $direction): ?array
    {
        if ($dbPosData === null || $dbPos === null) {
            return $dbPosData;
        }

        $avg = $this->figures->computeWeightedAvgEntry($dbPos, $direction);
        if ($avg !== null) {
            $dbPosData['entry_price'] = $avg;
        }

        return $dbPosData;
    }

    /** @param PositionData|null $dbPosData */
    private function isActivePairPosition(?array $dbPosData): bool
    {
        return $dbPosData !== null && ($dbPosData['status'] ?? null) === 'active';
    }

    /**
     * @param  PositionData|null  $dbPosData
     * @param  PositionData|null  $exchPosData
     * @return array<int, string>
     */
    private function findPositionDriftFields(?array $dbPosData, ?array $exchPosData, bool $dbIsActive): array
    {
        if (! $this->canComparePairPositions($dbPosData, $exchPosData, $dbIsActive)) {
            return [];
        }

        $positionDriftFields = [];
        foreach (self::POSITION_DRIFT_FIELDS as $field) {
            if (! $this->valuesEqual($field, $dbPosData[$field] ?? null, $exchPosData[$field] ?? null)) {
                $positionDriftFields[] = $field;
            }
        }

        return $positionDriftFields;
    }

    /**
     * @param  PositionData|null  $dbPosData
     * @param  PositionData|null  $exchPosData
     */
    private function canComparePairPositions(?array $dbPosData, ?array $exchPosData, bool $dbIsActive): bool
    {
        return $dbPosData !== null && $exchPosData !== null && $dbIsActive;
    }

    /**
     * @param  array<int, RawExchangeData>  $exchangeOrders
     * @param  array<string, int>  $exchOrdersByCid
     * @param  array<string, int>  $exchOrdersByXid
     * @param  array<int, bool>  $matchedExchangeOrderIndices
     * @return array<int, PairOrderData>
     */
    private function buildPairOrders(
        ?Position $dbPos,
        string $symbol,
        string $direction,
        array $exchangeOrders,
        array $exchOrdersByCid,
        array $exchOrdersByXid,
        array &$matchedExchangeOrderIndices,
    ): array {
        $orders = $this->buildDatabaseOrderPairs($dbPos, $exchangeOrders, $exchOrdersByCid, $exchOrdersByXid, $matchedExchangeOrderIndices);

        return $this->appendUnmatchedExchangeOrderPairs(
            $orders,
            $symbol,
            $direction,
            $dbPos !== null,
            $exchangeOrders,
            $matchedExchangeOrderIndices,
        );
    }

    /**
     * @param  array<int, RawExchangeData>  $exchangeOrders
     * @param  array<string, int>  $exchOrdersByCid
     * @param  array<string, int>  $exchOrdersByXid
     * @param  array<int, bool>  $matchedExchangeOrderIndices
     * @return array<int, PairOrderData>
     */
    private function buildDatabaseOrderPairs(
        ?Position $dbPos,
        array $exchangeOrders,
        array $exchOrdersByCid,
        array $exchOrdersByXid,
        array &$matchedExchangeOrderIndices,
    ): array {
        if ($dbPos === null) {
            return [];
        }

        $orders = [];
        foreach ($dbPos->orders->whereIn('status', self::COMPARATOR_ORDER_STATUSES) as $dbOrder) {
            $orders[] = $this->buildDatabaseOrderPair(
                $dbOrder,
                $exchangeOrders,
                $exchOrdersByCid,
                $exchOrdersByXid,
                $matchedExchangeOrderIndices,
            );
        }

        return $orders;
    }

    /**
     * @param  array<int, RawExchangeData>  $exchangeOrders
     * @param  array<string, int>  $exchOrdersByCid
     * @param  array<string, int>  $exchOrdersByXid
     * @param  array<int, bool>  $matchedExchangeOrderIndices
     * @return PairOrderData
     */
    private function buildDatabaseOrderPair(
        Order $dbOrder,
        array $exchangeOrders,
        array $exchOrdersByCid,
        array $exchOrdersByXid,
        array &$matchedExchangeOrderIndices,
    ): array {
        $exchIdx = $this->findExchangeOrderIndex($dbOrder, $exchOrdersByCid, $exchOrdersByXid);
        $exchOrder = $exchIdx !== null ? $exchangeOrders[$exchIdx] : null;
        if ($exchIdx !== null) {
            $matchedExchangeOrderIndices[$exchIdx] = true;
        }

        return $this->buildOrderPair(
            $this->dbOrderData($dbOrder),
            $exchOrder ? $this->exchangeOrderData($exchOrder) : null,
        );
    }

    /**
     * @param  array<string, int>  $exchOrdersByCid
     * @param  array<string, int>  $exchOrdersByXid
     */
    private function findExchangeOrderIndex(Order $dbOrder, array $exchOrdersByCid, array $exchOrdersByXid): ?int
    {
        $cid = $dbOrder->client_order_id;
        if ($cid && isset($exchOrdersByCid[(string) $cid])) {
            return $exchOrdersByCid[(string) $cid];
        }

        $xid = $dbOrder->exchange_order_id;
        if ($xid && isset($exchOrdersByXid[(string) $xid])) {
            return $exchOrdersByXid[(string) $xid];
        }

        return null;
    }

    /**
     * @param  array<int, PairOrderData>  $orders
     * @param  array<int, RawExchangeData>  $exchangeOrders
     * @param  array<int, bool>  $matchedExchangeOrderIndices
     * @return array<int, PairOrderData>
     */
    private function appendUnmatchedExchangeOrderPairs(
        array $orders,
        string $symbol,
        string $direction,
        bool $hasDbPosition,
        array $exchangeOrders,
        array &$matchedExchangeOrderIndices,
    ): array {
        foreach ($exchangeOrders as $idx => $exchOrder) {
            if (isset($matchedExchangeOrderIndices[$idx])) {
                continue;
            }
            if (! $this->isExchangeOrderForPair($exchOrder, $symbol, $direction, $hasDbPosition)) {
                continue;
            }

            $matchedExchangeOrderIndices[$idx] = true;
            $orders[] = $this->buildOrderPair(null, $this->exchangeOrderData($exchOrder));
        }

        return $orders;
    }

    /** @param RawExchangeData $exchOrder */
    private function isExchangeOrderForPair(array $exchOrder, string $symbol, string $direction, bool $hasDbPosition): bool
    {
        if (($exchOrder['symbol'] ?? null) !== $symbol) {
            return false;
        }

        $exchDirection = $this->inferOrderDirection($exchOrder);
        if ($exchDirection !== null) {
            return $exchDirection === $direction;
        }

        return $hasDbPosition;
    }

    /**
     * @param  array<int, PairOrderData>  $orders
     * @return array<int, PairOrderData>
     */
    private function suppressTransientOrderDrift(array $orders, bool $isTransient): array
    {
        if (! $isTransient) {
            return $orders;
        }

        foreach ($orders as &$order) {
            $order['status'] = self::PAIR_STATUS_SYNCED;
            $order['drift_fields'] = [];
        }
        unset($order);

        return $orders;
    }

    /** @param PositionData|null $dbPosData */
    private function isTransientPosition(?array $dbPosData, bool $dbIsActive): bool
    {
        return $dbPosData !== null && ! $dbIsActive;
    }

    /**
     * @param  array<int, PairOrderData>  $orders
     */
    private function hasOrderDrift(array $orders): bool
    {
        foreach ($orders as $order) {
            if (! in_array($order['status'], [self::PAIR_STATUS_SYNCED, self::PAIR_STATUS_UNVERIFIED], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $positionDriftFields
     */
    private function hasPairDrift(array $positionDriftFields, bool $hasOrderDrift): bool
    {
        if ($positionDriftFields !== []) {
            return true;
        }

        return $hasOrderDrift;
    }

    /**
     * @param  PositionData|null  $dbPosData
     * @param  PositionData|null  $exchPosData
     */
    private function resolveDatabasePairStatus(?array $dbPosData, ?array $exchPosData, bool $dbIsActive): ?string
    {
        if ($dbPosData === null) {
            return null;
        }
        if (! $dbIsActive) {
            return self::PAIR_STATUS_TRANSIENT;
        }
        if ($exchPosData === null) {
            return self::PAIR_STATUS_DB_ONLY;
        }

        return null;
    }

    /**
     * @param  PositionData|null  $dbPosData
     * @param  PositionData|null  $exchPosData
     */
    private function resolveExchangeOnlyPairStatus(?array $dbPosData, ?array $exchPosData): ?string
    {
        if ($dbPosData !== null || $exchPosData === null) {
            return null;
        }

        return self::PAIR_STATUS_EXCHANGE_ONLY;
    }

    /**
     * @param  PositionData|null  $dbPosData
     * @param  PositionData|null  $exchPosData
     */
    private function resolvePairStatus(
        ?array $dbPosData,
        ?array $exchPosData,
        bool $dbIsActive,
        bool $hasPairDrift,
    ): string {
        $status = $this->resolveDatabasePairStatus($dbPosData, $exchPosData, $dbIsActive);
        if ($status !== null) {
            return $status;
        }

        $status = $this->resolveExchangeOnlyPairStatus($dbPosData, $exchPosData);
        if ($status !== null) {
            return $status;
        }

        if ($hasPairDrift) {
            return self::PAIR_STATUS_DRIFT;
        }

        return self::PAIR_STATUS_SYNCED;
    }

    private function buildOrderPair(?array $db, ?array $exch): array
    {
        $singleSidedPair = $this->singleSidedOrderPair($db, $exch);
        if ($singleSidedPair !== null) {
            return $singleSidedPair;
        }

        $driftFields = $this->orderPairDriftFields($db, $exch);

        return [
            'status' => $driftFields === [] ? self::PAIR_STATUS_SYNCED : self::PAIR_STATUS_DRIFT,
            'db' => $db,
            'exchange' => $exch,
            'drift_fields' => $driftFields,
        ];
    }

    /**
     * @param  RawExchangeData|null  $db
     * @param  RawExchangeData|null  $exch
     * @return PairOrderData|null
     */
    private function singleSidedOrderPair(?array $db, ?array $exch): ?array
    {
        if ($db) {
            if (! $exch) {
                return $this->databaseOnlyOrderPair($db);
            }

            return null;
        }

        if ($exch) {
            return $this->exchangeOnlyOrderPair($exch);
        }

        return null;
    }

    /**
     * @param  RawExchangeData  $db
     * @return PairOrderData
     */
    private function databaseOnlyOrderPair(array $db): array
    {
        // FILLED orders are historical — they no longer live on the
        // open-orders endpoint. Their absence is expected, not drift.
        if (strtoupper((string) ($db['status'] ?? '')) === 'FILLED') {
            return ['status' => self::PAIR_STATUS_SYNCED, 'db' => $db, 'exchange' => null, 'drift_fields' => []];
        }

        // Algo-endpoint types (stop-losses etc.) can't appear in the
        // open-orders snapshot at all. With no algo snapshot to check
        // against, their absence proves nothing — mark unverified.
        // Once an algo snapshot exists (even empty), absence is real.
        if (! $this->algoSnapshotPresent) {
            if (in_array(strtoupper((string) ($db['type'] ?? '')), self::ALGO_ENDPOINT_TYPES, true)) {
                return ['status' => self::PAIR_STATUS_UNVERIFIED, 'db' => $db, 'exchange' => null, 'drift_fields' => []];
            }
        }

        return ['status' => self::PAIR_STATUS_DB_ONLY, 'db' => $db, 'exchange' => null, 'drift_fields' => []];
    }

    /**
     * @param  RawExchangeData  $exch
     * @return PairOrderData
     */
    private function exchangeOnlyOrderPair(array $exch): array
    {
        return ['status' => self::PAIR_STATUS_EXCHANGE_ONLY, 'db' => null, 'exchange' => $exch, 'drift_fields' => []];
    }

    /**
     * @param  RawExchangeData|null  $db
     * @param  RawExchangeData|null  $exch
     * @return array<int, string>
     */
    private function orderPairDriftFields(?array $db, ?array $exch): array
    {
        if ($db === null) {
            return [];
        }
        if ($exch === null) {
            return [];
        }

        // Close-position plan orders (TP/SL on BitGet, certain Bybit algos):
        //  - qty: exchange reports 0 because the order will close whatever
        //    is open at trigger time — no bound size.
        //  - side: BitGet hedge-mode TP/SL encodes the *position* side
        //    (sell = short) rather than the *action* side (buy to close
        //    short), so the literal value disagrees with the DB's
        //    action-side convention. Same logical order, different
        //    encoding — skip the drift check.
        $isClosePos = $this->isClosePositionType(isset($db['type']) ? (string) $db['type'] : null);
        $skipQty = $this->shouldSkipClosePositionQuantity($isClosePos, $exch);

        return $this->collectOrderPairDriftFields($db, $exch, $skipQty, $isClosePos);
    }

    /**
     * @param  RawExchangeData  $db
     * @param  RawExchangeData  $exch
     * @return array<int, string>
     */
    private function collectOrderPairDriftFields(array $db, array $exch, bool $skipQty, bool $skipSide): array
    {
        $driftFields = [];
        foreach (self::ORDER_DRIFT_FIELDS as $field) {
            if ($this->orderPairFieldIsDrift($field, $db, $exch, $skipQty, $skipSide)) {
                $driftFields[] = $field;
            }
        }

        return $driftFields;
    }

    /** @param RawExchangeData $exch */
    private function shouldSkipClosePositionQuantity(bool $isClosePos, array $exch): bool
    {
        if (! $isClosePos) {
            return false;
        }
        $quantity = (string) ($exch['quantity'] ?? '');
        if ($quantity === '') {
            return false;
        }
        if (! is_numeric($quantity)) {
            return false;
        }

        return bccomp($quantity, '0', 18) === 0;
    }

    /**
     * @param  RawExchangeData  $db
     * @param  RawExchangeData  $exch
     */
    private function orderPairFieldIsDrift(string $field, array $db, array $exch, bool $skipQty, bool $skipSide): bool
    {
        if ($field === 'quantity' && $skipQty) {
            return false;
        }
        if ($field === 'side' && $skipSide) {
            return false;
        }

        return ! $this->valuesEqual($field, $db[$field] ?? null, $exch[$field] ?? null);
    }

    private function isClosePositionType(?string $type): bool
    {
        if ($type === null) {
            return false;
        }

        return in_array(strtoupper($type), self::CLOSE_POSITION_TYPES, true);
    }

    private function buildOrphanOrders(array $exchangeOrders, array $matched): array
    {
        $orphans = [];
        foreach ($exchangeOrders as $idx => $exchOrder) {
            if (isset($matched[$idx])) {
                continue;
            }
            $orphans[] = $this->exchangeOrderData($exchOrder);
        }

        return $orphans;
    }

    private function dbPositionData($pos, string $accountMarginMode): array
    {
        return [
            'id' => $pos->id,
            'status' => strtolower((string) $pos->status),
            'quantity' => (string) $pos->quantity,
            'entry_price' => (string) $pos->opening_price,
            'leverage' => (string) $pos->leverage,
            'margin' => (string) $pos->margin,
            'margin_mode' => $accountMarginMode,
            'opened_seconds_ago' => $pos->opened_seconds_ago !== null ? (int) $pos->opened_seconds_ago : null,
            'unrealized_pnl' => null,
        ];
    }

    private function exchangePositionData(array $pos, ?array $symbolConfig = null): array
    {
        // Per-exchange field name normalisation — Binance, BitGet, Bybit
        // all report the same logical fields under different keys. Order
        // the fallback chain so the most specific (per-exchange) name wins,
        // then fall back to canonical-ish names. Adding a new exchange
        // means appending its native key to each list, not branching here.
        $leverage = $pos['leverage'] ?? $symbolConfig['leverage'] ?? null;
        $margin = $pos['isolatedMargin']
            ?? $pos['positionBalance']
            ?? $pos['marginSize']      // BitGet
            ?? $pos['margin']
            ?? null;
        $marginMode = $pos['marginType']
            ?? $pos['marginMode']
            ?? $symbolConfig['marginType']
            ?? null;

        // Cross-margin positions don't have a meaningful per-position
        // margin to compare. Binance reports isolatedMargin=0 (so the
        // bccomp branch nulls it); BitGet reports `marginSize` = the
        // current maintenance-margin REQUIREMENT, which is a different
        // concept than the DB's allocated-margin column. Null both.
        $margin = $this->comparableExchangeMargin($margin, $marginMode);

        return [
            'id' => null,
            'quantity' => $this->unsignedDecimalText($pos['positionAmt'] ?? $pos['size'] ?? $pos['contracts'] ?? $pos['total'] ?? 0),
            // Entry-price field varies: Binance entryPrice, Bybit avgPrice,
            // BitGet openPriceAvg. Fall through in that order.
            'entry_price' => $this->decimalText($pos['entryPrice'] ?? $pos['avgPrice'] ?? $pos['openPriceAvg'] ?? 0),
            'leverage' => $leverage !== null ? (string) $leverage : null,
            'margin' => $margin !== null ? $this->decimalText($margin) : null,
            'margin_mode' => $marginMode !== null ? strtoupper((string) $marginMode) : null,
            'unrealized_pnl' => $this->decimalText($pos['unRealizedProfit'] ?? $pos['unrealisedPnl'] ?? $pos['unrealizedPL'] ?? 0),
        ];
    }

    /**
     * An exchange number as plain decimal text. PHP writes small floats as
     * 5.0E-5, which the exact-decimal functions refuse.
     */
    private function decimalText(mixed $value): string
    {
        $text = (string) $value;
        if (! is_numeric($text) || stripos($text, 'e') === false) {
            return $text;
        }

        $number = (float) $text;
        if ($number === 0.0) {
            return '0';
        }

        // Fifteen significant digits, the most a float carries faithfully.
        $decimals = max(0, 14 - (int) floor(log10(abs($number))));

        return $this->figures->trim(number_format($number, $decimals, '.', ''));
    }

    private function unsignedDecimalText(mixed $value): string
    {
        $text = $this->decimalText($value);

        return is_numeric($text) ? ltrim(trim($text), '+-') : '0';
    }

    private function comparableExchangeMargin(mixed $margin, mixed $marginMode): mixed
    {
        if (strtoupper((string) ($marginMode ?? '')) === 'CROSSED') {
            return null;
        }
        if ($margin !== null && is_numeric((string) $margin) && bccomp($this->decimalText($margin), '0', 18) === 0) {
            return null;
        }

        return $margin;
    }

    /**
     * Relative equality for price-like fields where the exchange reports
     * finer precision than we persist. Uses float math because the tolerance
     * (1 basis point) is well above double-precision rounding error, and
     * floats sidestep bccomp's strict well-formedness checks on edge inputs.
     */
    private function numericWithinTolerance(string $a, string $b): bool
    {
        if (! is_numeric($a) || ! is_numeric($b)) {
            return false;
        }

        $fa = (float) $a;
        $fb = (float) $b;

        if ($fa === $fb) {
            return true;
        }

        $scale = max(abs($fa), abs($fb));
        if ($scale === 0.0) {
            return false;
        }

        return abs($fa - $fb) / $scale <= (float) self::PRICE_TOLERANCE;
    }

    private function dbOrderData($order): array
    {
        return [
            'id' => $order->id,
            'client_order_id' => $order->client_order_id,
            'exchange_order_id' => $order->exchange_order_id,
            'status' => strtoupper((string) $order->status),
            'side' => strtoupper((string) $order->side),
            'type' => strtoupper((string) $order->type),
            'price' => (string) $order->price,
            'quantity' => (string) $order->quantity,
            // Raw last-modified stamp (same writer frame as the snapshots) — lets
            // the comparator tell a genuinely-drifting order apart from one simply
            // re-placed AFTER a now-stale exchange snapshot was taken.
            'updated_at' => (string) $order->getRawOriginal('updated_at'),
        ];
    }

    private function exchangeOrderData(array $order): array
    {
        $price = $this->exchangeOrderPrice($order);

        // Type resolution: the mapper writes `_orderType` as the canonical
        // upstream type (e.g. STOP_MARKET, TAKE_PROFIT) for plan/stop/algo
        // orders; the raw `orderType` field on those rows is just the
        // execution mode ("market" / "limit"). Read the canonical first
        // so PROFIT-LIMIT ↔ TAKE_PROFIT alias-matching actually fires.
        //
        // Status resolution: BitGet plan orders return their state under
        // `planStatus`; algo orders sometimes use `algoStatus`. Stack them
        // all so cross-exchange status aliasing (LIVE ↔ NEW) works.
        return [
            'id' => null,
            'client_order_id' => $order['clientOrderId'] ?? $order['orderLinkId'] ?? $order['clientAlgoId'] ?? null,
            'exchange_order_id' => $order['orderId'] ?? $order['id'] ?? $order['algoId'] ?? null,
            'symbol' => $order['symbol'] ?? null,
            'status' => strtoupper((string) ($order['status'] ?? $order['planStatus'] ?? $order['algoStatus'] ?? '')),
            'side' => strtoupper((string) ($order['side'] ?? '')),
            'type' => strtoupper((string) ($order['_orderType'] ?? $order['type'] ?? $order['orderType'] ?? '')),
            'price' => $this->decimalText($price ?? 0),
            'quantity' => $this->decimalText($order['origQty'] ?? $order['qty'] ?? $order['size'] ?? $order['quantity'] ?? 0),
        ];
    }

    /** @param array<string, mixed> $order */
    private function exchangeOrderPrice(array $order): mixed
    {
        $price = $order['price'] ?? null;
        if ($this->missingOrderPrice($price) && isset($order['_price'])) {
            $price = $order['_price'];
        }
        if ($this->missingOrderPrice($price) && isset($order['triggerPrice'])) {
            $price = $order['triggerPrice'];
        }

        return $price;
    }

    private function missingOrderPrice(mixed $price): bool
    {
        return $price === null || (string) $price === '' || (string) $price === '0' || (string) $price === '0.0';
    }

    private function valuesEqual(string $field, $a, $b): bool
    {
        // Null on either side = "not reported" / "no signal" — we can't
        // meaningfully compare, so don't flag drift. Paired orders never
        // hit this branch because pairing only happens when both sides
        // exist; this is specifically for position fields that an exchange
        // may omit (e.g. Binance leverage/marginType on CROSSED accounts).
        if ($this->hasNoComparableValue($a, $b)) {
            return true;
        }
        if (in_array($field, self::NUMERIC_FIELDS, true)) {
            return $this->numericValuesEqual($field, (string) $a, (string) $b);
        }
        if ($field === 'type') {
            return $this->typesEqual((string) $a, (string) $b);
        }
        if ($field === 'status') {
            return $this->statusesEqual((string) $a, (string) $b);
        }

        return strtoupper((string) $a) === strtoupper((string) $b);
    }

    private function hasNoComparableValue(mixed $a, mixed $b): bool
    {
        return $a === null || $b === null;
    }

    private function numericValuesEqual(string $field, string $a, string $b): bool
    {
        if ($a === '' || $b === '' || ! is_numeric($a) || ! is_numeric($b)) {
            return $a === $b;
        }

        return $this->compareNumericValues($field, $a, $b);
    }

    /**
     * @param  numeric-string  $a
     * @param  numeric-string  $b
     */
    private function compareNumericValues(string $field, string $a, string $b): bool
    {
        if (in_array($field, self::PRICE_TOLERANCE_FIELDS, true)) {
            return $this->numericWithinTolerance($a, $b);
        }

        return bccomp($a, $b, 18) === 0;
    }

    /**
     * Order-status equality with cross-exchange aliasing. Same-shape
     * resolver as typesEqual — direct uppercase match wins, else either
     * side appears in the other's alias list.
     */
    private function statusesEqual(string $a, string $b): bool
    {
        return $this->equalWithAliases($a, $b, self::STATUS_ALIASES);
    }

    private function typesEqual(string $a, string $b): bool
    {
        return $this->equalWithAliases($a, $b, self::TYPE_ALIASES);
    }

    /** @param array<string, array<int, string>> $aliases */
    private function equalWithAliases(string $a, string $b, array $aliases): bool
    {
        $au = strtoupper($a);
        $bu = strtoupper($b);
        if ($au === $bu) {
            return true;
        }

        return $this->aliasContains($aliases, $au, $bu)
            || $this->aliasContains($aliases, $bu, $au);
    }

    /** @param array<string, array<int, string>> $aliases */
    private function aliasContains(array $aliases, string $source, string $target): bool
    {
        return isset($aliases[$source]) && in_array($target, $aliases[$source], true);
    }

    private function normalizeDirection(array $pos): string
    {
        $direction = $this->explicitDirection($pos);
        if ($direction !== null) {
            return $direction;
        }
        // Exchanges name the side as an order (buy/sell) or as the position
        // itself (long/short, as BitGet does in one-way mode).
        $side = strtoupper((string) ($pos['side'] ?? ''));
        if (in_array($side, ['BUY', 'LONG'], true)) {
            return 'LONG';
        }
        if (in_array($side, ['SELL', 'SHORT'], true)) {
            return 'SHORT';
        }
        $qty = (float) ($pos['positionAmt'] ?? $pos['size'] ?? 0);

        return $qty >= 0 ? 'LONG' : 'SHORT';
    }

    private function inferOrderDirection(array $order): ?string
    {
        return $this->explicitDirection($order);
    }

    /** @param array<string, mixed> $positionOrOrder */
    private function explicitDirection(array $positionOrOrder): ?string
    {
        $side = $positionOrOrder['positionSide'] ?? null;

        return ! empty($side) && in_array(strtoupper($side), ['LONG', 'SHORT'], true)
            ? strtoupper($side)
            : null;
    }

    private function countStatuses(array $orders): array
    {
        $counts = ['synced' => 0, 'drift' => 0, 'db_only' => 0, 'exchange_only' => 0];
        foreach ($orders as $o) {
            $counts[$o['status']] = ($counts[$o['status']] ?? 0) + 1;
        }
        $counts['total'] = count($orders);

        return $counts;
    }
}
