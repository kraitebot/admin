<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Kraite\Core\Enums\OrderStatus;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\ExchangeSymbol;
use Kraite\Core\Models\Order;
use Kraite\Core\Models\Position;
use Kraite\Core\Models\Symbol;

/**
 * The open positions of an account, shaped for the web and phone tiles.
 *
 * @phpstan-type PositionLimit array{
 *     index: int,
 *     price: ?string,
 *     price_raw: string,
 *     quantity: string,
 *     status: string,
 *     filled: bool
 * }
 * @phpstan-type TrackGeometry array{
 *     tp_pct: float,
 *     px_pct: float,
 *     sl_pct: float,
 *     gain_left: float,
 *     gain_width: float,
 *     rungs: array<int, array{index: int, pct: float}>
 * }
 * @phpstan-type PositionContext array{
 *     current_price: ?string,
 *     first_profit: ?string,
 *     last_limit: ?string,
 *     current_tp: ?string,
 *     next_limit: ?string,
 *     stop_loss: ?string,
 *     limits: array<int, PositionLimit>,
 *     total_limits: int,
 *     filled_count: int,
 *     alpha_path_pct: string,
 *     alpha_limit_pct: string,
 *     track: ?TrackGeometry,
 *     direction: string,
 *     take_profit_distance_pct: ?string,
 *     next_limit_distance_pct: ?string,
 *     quantity: string,
 *     size: ?string,
 *     pnl: ?string,
 *     max_pain: int|float|string|null,
 *     opening_price: ?string,
 *     was_waped: bool,
 *     wap: ?string,
 *     entry_price: ?string
 * }
 * @phpstan-type PositionHeaderPayload array{
 *     id: int,
 *     status: string,
 *     symbol: string,
 *     token: ?string,
 *     token_name: ?string,
 *     token_image: ?string,
 *     direction: string,
 *     leverage: int,
 *     opened_at: ?string,
 *     age_human: ?string,
 *     var_24h_pct: null,
 *     timeframe_dots: array<int, array{timeframe: string, direction: string}>,
 *     spark_4h: array<int, float>,
 *     side: string
 * }
 * @phpstan-type PositionPricePayload array{
 *     current_price: ?string,
 *     opening_price: ?string,
 *     wap_price: ?string,
 *     was_waped: bool,
 *     entry_label: string,
 *     entry_price: ?string,
 *     first_profit_price: ?string,
 *     profit_price: ?string,
 *     take_profit_distance_pct: ?string,
 *     next_limit_price: ?string,
 *     next_limit_distance_pct: ?string,
 *     last_limit_price: ?string,
 *     stop_loss_price: ?string
 * }
 * @phpstan-type PositionProgressPayload array{
 *     track: ?TrackGeometry,
 *     alpha_path_pct: string,
 *     alpha_limit_pct: string
 * }
 * @phpstan-type PositionRiskPayload array{
 *     size: ?string,
 *     pnl: ?string,
 *     max_pain: int|float|string|null,
 *     max_pain_formatted: ?string
 * }
 * @phpstan-type PositionLimitPayload array{
 *     filled_count: int,
 *     total_limits: int,
 *     limits: array<int, PositionLimit>
 * }
 * @phpstan-type PositionPayload array{
 *     id: int,
 *     status: string,
 *     symbol: string,
 *     token: ?string,
 *     token_name: ?string,
 *     token_image: ?string,
 *     direction: string,
 *     leverage: int,
 *     opened_at: ?string,
 *     age_human: ?string,
 *     var_24h_pct: null,
 *     timeframe_dots: array<int, array{timeframe: string, direction: string}>,
 *     spark_4h: array<int, float>,
 *     side: string,
 *     current_price: ?string,
 *     opening_price: ?string,
 *     wap_price: ?string,
 *     was_waped: bool,
 *     entry_label: string,
 *     entry_price: ?string,
 *     first_profit_price: ?string,
 *     profit_price: ?string,
 *     take_profit_distance_pct: ?string,
 *     next_limit_price: ?string,
 *     next_limit_distance_pct: ?string,
 *     last_limit_price: ?string,
 *     stop_loss_price: ?string,
 *     track: ?TrackGeometry,
 *     alpha_path_pct: string,
 *     alpha_limit_pct: string,
 *     size: ?string,
 *     pnl: ?string,
 *     max_pain: int|float|string|null,
 *     max_pain_formatted: ?string,
 *     filled_count: int,
 *     total_limits: int,
 *     limits: array<int, PositionLimit>
 * }
 */
class PositionCards
{
    /**
     * Open positions are anything mid-lifecycle — exclude only terminal
     * states. Mirrors the comparator's gate on /accounts/positions.
     */
    public const OPEN_STATUSES = ['new', 'opening', 'active', 'syncing', 'waping', 'closing', 'cancelling'];

    public function __construct(
        private readonly Candles $candles,
        private readonly PositionGeometry $positionGeometry,
    ) {}

    /** @return array<int, PositionPayload> */
    public function openPositions(Account $account): array
    {
        $rawPositions = $account->positions()
            ->whereIn('status', self::OPEN_STATUSES)
            ->with(['exchangeSymbol.symbol', 'exchangeSymbol.priceRow', 'orders'])
            ->orderBy('opened_at')
            ->get();

        $exchangeSymbolIds = $rawPositions->pluck('exchange_symbol_id')->filter()->unique()->all();
        $candleOpensByExchangeSymbol = $this->candles->loadCandleOpens($exchangeSymbolIds);
        $fourHourSparksByExchangeSymbol = $this->candles->loadFourHourSparks($exchangeSymbolIds);
        $lastCloses = $this->candles->lastCloses($rawPositions
            ->filter(fn (Position $position): bool => ! is_numeric($position->exchangeSymbol?->mark_price))
            ->map(fn (Position $position): int => (int) $position->exchange_symbol_id)
            ->unique()
            ->values()
            ->all());

        // Sort by worst AlphaLimit first — high alpha_limit_pct = price
        // is closest to filling the next ladder rung, which is what the
        // operator most wants to see at the top of the grid.
        return $rawPositions
            ->map(fn ($position) => $this->serializePosition(
                $position,
                $candleOpensByExchangeSymbol,
                $fourHourSparksByExchangeSymbol,
                $lastCloses,
            ))
            ->sortByDesc(fn (array $p): float => (float) $p['alpha_limit_pct'])
            ->values()
            ->all();
    }

    /**
     * Shape a single Position for the tile renderer, including its live
     * price, lifecycle metrics, timeframe directions and four-hour trend.
     *
     * @param  array<int, array<string, string>>  $candleOpensByExchangeSymbol  Keyed by exchange_symbol_id → [tf => current_candle_open]
     * @param  array<int, array<int, float>>  $fourHourSparksByExchangeSymbol  Keyed by exchange_symbol_id → chronological closes spanning four hours
     * @param  array<int, ?string>  $lastCloses  Keyed by exchange_symbol_id, for symbols without a mark price
     * @return PositionPayload
     */
    public function serializePosition(
        Position $position,
        array $candleOpensByExchangeSymbol = [],
        array $fourHourSparksByExchangeSymbol = [],
        array $lastCloses = [],
    ): array {
        $exchangeSymbol = $position->exchangeSymbol;
        $symbol = $exchangeSymbol?->symbol;
        $markPrice = Format::nullableString($exchangeSymbol?->mark_price);
        $exchangeSymbolId = (int) $position->exchange_symbol_id;
        $currentPrice = array_key_exists($exchangeSymbolId, $lastCloses)
            ? $lastCloses[$exchangeSymbolId]
            : $this->candles->markOrLastClose($exchangeSymbolId, $markPrice);
        $context = $this->positionContext($position, $exchangeSymbol, $currentPrice);

        return $this->positionPayload(
            $position,
            $exchangeSymbol,
            $symbol,
            $context,
            $candleOpensByExchangeSymbol,
            $fourHourSparksByExchangeSymbol,
        );
    }

    /** @return PositionContext */
    private function positionContext(Position $position, ?ExchangeSymbol $exchangeSymbol, ?string $currentPrice): array
    {
        $prices = $this->positionPrices($position, $currentPrice);
        $limits = $this->positionLimits($position, $exchangeSymbol);
        $progress = $this->positionProgress($position, $prices, $limits);
        $financials = $this->positionFinancials($position, $prices);

        return [...$prices, ...$limits, ...$progress, ...$financials];
    }

    /** @return array{current_price: ?string, first_profit: ?string, last_limit: ?string, current_tp: ?string, next_limit: ?string, stop_loss: ?string} */
    private function positionPrices(Position $position, ?string $currentPrice): array
    {
        $placed = $position->orders->whereNotNull('exchange_order_id');
        $profitOrder = $position->orders
            ->whereIn('type', ['PROFIT-LIMIT', 'PROFIT-MARKET'])
            ->whereNotIn('status', ['CANCELLED', 'EXPIRED', 'REJECTED'])
            ->sortByDesc('id')
            ->first();
        $stopLossOrder = $placed
            ->where('type', 'STOP-MARKET')
            ->whereIn('status', OrderStatus::workingOrFilledValues())
            ->sortByDesc('id')
            ->first();
        // Ladder rungs are told apart by size: rung 1 is the smallest and
        // the closest to the entry.
        $rungs = $placed
            ->where('type', 'LIMIT')
            ->sortBy(fn (Order $order): float => (float) $order->quantity);

        return [
            'current_price' => $currentPrice,
            'first_profit' => Format::nullableString($position->first_profit_price),
            'last_limit' => Format::nullableString($rungs->whereIn('status', OrderStatus::workingOrFilledValues())->last()?->price),
            'current_tp' => Format::nullableString($profitOrder?->price),
            'next_limit' => Format::nullableString($rungs->whereIn('status', OrderStatus::workingValues())->first()?->price),
            'stop_loss' => Format::nullableString($stopLossOrder?->price),
        ];
    }

    /** @return array{limits: array<int, PositionLimit>, total_limits: int, filled_count: int} */
    private function positionLimits(Position $position, ?ExchangeSymbol $exchangeSymbol): array
    {
        $limits = $position->orders
            ->where('type', 'LIMIT')
            ->whereNotNull('exchange_order_id')
            ->whereIn('status', ['NEW', 'PARTIALLY_FILLED', 'FILLED'])
            ->sortBy('quantity')
            ->values()
            ->map(fn (Order $order, int $index): array => $this->serializeLimitOrder($order, $index, $exchangeSymbol))
            ->all();

        return [
            'limits' => $limits,
            'total_limits' => (int) ($position->total_limit_orders ?? count($limits)),
            'filled_count' => collect($limits)->filter(fn (array $limit): bool => $limit['filled'])->count(),
        ];
    }

    /** @return PositionLimit */
    private function serializeLimitOrder(Order $order, int $index, ?ExchangeSymbol $exchangeSymbol): array
    {
        $status = strtoupper((string) $order->status);

        return [
            'index' => $index + 1,
            'price' => $this->formatPositionPrice((string) $order->price, $exchangeSymbol),
            'price_raw' => (string) $order->price,
            'quantity' => $exchangeSymbol === null
                ? (string) $order->quantity
                : api_format_quantity((string) $order->quantity, $exchangeSymbol),
            'status' => $status,
            'filled' => $status === 'FILLED',
        ];
    }

    /**
     * @param  array{current_price: ?string, first_profit: ?string, last_limit: ?string, current_tp: ?string, next_limit: ?string, stop_loss: ?string}  $prices
     * @param  array{limits: array<int, PositionLimit>, total_limits: int, filled_count: int}  $limits
     * @return array{alpha_path_pct: string, alpha_limit_pct: string, track: ?TrackGeometry, direction: string, take_profit_distance_pct: ?string, next_limit_distance_pct: ?string}
     */
    private function positionProgress(Position $position, array $prices, array $limits): array
    {
        $direction = strtoupper((string) $position->direction);
        $alphaLimitPct = $this->positionGeometry->computeAlphaLimitPercent($prices['current_tp'], $prices['next_limit'], $prices['current_price']);

        return [
            'alpha_path_pct' => $this->positionGeometry->computeAlphaPathPercent($prices['first_profit'], $prices['last_limit'], $prices['current_price']),
            'alpha_limit_pct' => $alphaLimitPct,
            'track' => $this->positionGeometry->trackGeometry(
                $limits['filled_count'],
                $limits['total_limits'],
                (float) $this->positionGeometry->computeAlphaLimitPercent($prices['current_tp'], $prices['next_limit'] ?? $prices['stop_loss'], $prices['current_price']),
            ),
            'direction' => $direction,
            'take_profit_distance_pct' => $this->positionGeometry->takeProfitDistancePercent($prices['current_price'], $prices['current_tp'], $direction),
            'next_limit_distance_pct' => $this->positionGeometry->nextLimitDistancePercent($prices['current_price'], $prices['next_limit'], $direction),
        ];
    }

    /**
     * @param  array{current_price: ?string}  $prices
     * @return array{quantity: string, size: ?string, pnl: ?string, max_pain: int|float|string|null, opening_price: ?string, was_waped: bool, wap: ?string, entry_price: ?string}
     */
    private function positionFinancials(Position $position, array $prices): array
    {
        $openingPrice = Format::nullableString($position->opening_price);
        $wasWaped = (bool) $position->was_waped;
        $wap = ExecutedEntries::averagePrice($position->orders);

        return [
            'quantity' => (string) ($position->quantity ?? '0'),
            'size' => $this->positionGeometry->computeSize((string) ($position->quantity ?? '0'), $prices['current_price']),
            // The result uses the uncut average: eight places lose cents on a cheap token.
            'pnl' => $this->unrealizedPnl($position, ExecutedEntries::averagePrice($position->orders, 18), $prices['current_price']),
            'max_pain' => $position->getAttribute('max_pain'),
            'opening_price' => $openingPrice,
            'was_waped' => $wasWaped,
            'wap' => $wap,
            'entry_price' => $wasWaped && $wap !== null ? $wap : $openingPrice,
        ];
    }

    /**
     * @param  PositionContext  $context
     * @param  array<int, array<string, string>>  $candleOpensByExchangeSymbol
     * @param  array<int, array<int, float>>  $fourHourSparksByExchangeSymbol
     * @return PositionPayload
     */
    private function positionPayload(
        Position $position,
        ?ExchangeSymbol $exchangeSymbol,
        ?Symbol $symbol,
        array $context,
        array $candleOpensByExchangeSymbol,
        array $fourHourSparksByExchangeSymbol,
    ): array {
        return [
            ...$this->positionHeaderPayload($position, $exchangeSymbol, $symbol, $context, $candleOpensByExchangeSymbol, $fourHourSparksByExchangeSymbol),
            ...$this->positionPricePayload($context, $exchangeSymbol),
            ...$this->positionProgressPayload($context),
            ...$this->positionRiskPayload($context),
            ...$this->positionLimitPayload($context),
        ];
    }

    /**
     * @param  PositionContext  $context
     * @param  array<int, array<string, string>>  $candleOpensByExchangeSymbol
     * @param  array<int, array<int, float>>  $fourHourSparksByExchangeSymbol
     * @return PositionHeaderPayload
     */
    private function positionHeaderPayload(
        Position $position,
        ?ExchangeSymbol $exchangeSymbol,
        ?Symbol $symbol,
        array $context,
        array $candleOpensByExchangeSymbol,
        array $fourHourSparksByExchangeSymbol,
    ): array {
        $currentPrice = $context['current_price'];

        return [
            'id' => $position->id,
            'status' => strtolower((string) $position->status),
            'symbol' => (string) ($position->parsed_trading_pair ?? $exchangeSymbol?->parsed_trading_pair ?? 'Unknown'),
            'token' => $exchangeSymbol?->token ?? ($symbol !== null ? $symbol->token : null),
            'token_name' => $symbol?->name ?? null,
            'token_image' => $symbol?->image_url ?? null,
            'direction' => $context['direction'],
            'leverage' => (int) $position->leverage,
            'opened_at' => optional($position->opened_at ?? $position->created_at)?->toIso8601String(),
            'age_human' => Format::humanAgo($position->opened_at ?? $position->created_at),
            'var_24h_pct' => null,
            'timeframe_dots' => $this->candles->buildTimeframeDots($currentPrice, $candleOpensByExchangeSymbol[$position->exchange_symbol_id] ?? []),
            'spark_4h' => $fourHourSparksByExchangeSymbol[$position->exchange_symbol_id] ?? [],
            'side' => strtolower((string) $position->direction),
        ];
    }

    /**
     * @param  PositionContext  $context
     * @return PositionPricePayload
     */
    private function positionPricePayload(array $context, ?ExchangeSymbol $exchangeSymbol): array
    {
        return [
            'current_price' => $this->formatPositionPrice($context['current_price'], $exchangeSymbol),
            'opening_price' => $this->formatPositionPrice($context['opening_price'], $exchangeSymbol),
            'wap_price' => $this->formatPositionPrice($context['wap'], $exchangeSymbol),
            'was_waped' => $context['was_waped'],
            'entry_label' => $context['was_waped'] ? 'WAP' : 'Open',
            'entry_price' => $this->formatPositionPrice($context['entry_price'], $exchangeSymbol),
            'first_profit_price' => $this->formatPositionPrice($context['first_profit'], $exchangeSymbol),
            'profit_price' => $this->formatPositionPrice($context['current_tp'], $exchangeSymbol),
            'take_profit_distance_pct' => $context['take_profit_distance_pct'],
            'next_limit_price' => $this->formatPositionPrice($context['next_limit'], $exchangeSymbol),
            'next_limit_distance_pct' => $context['next_limit_distance_pct'],
            'last_limit_price' => $this->formatPositionPrice($context['last_limit'], $exchangeSymbol),
            'stop_loss_price' => $this->formatPositionPrice($context['stop_loss'], $exchangeSymbol),
        ];
    }

    /**
     * @param  PositionContext  $context
     * @return PositionProgressPayload
     */
    private function positionProgressPayload(array $context): array
    {
        return [
            'track' => $context['track'],
            'alpha_path_pct' => $context['alpha_path_pct'],
            'alpha_limit_pct' => $context['alpha_limit_pct'],
        ];
    }

    /**
     * @param  PositionContext  $context
     * @return PositionRiskPayload
     */
    private function positionRiskPayload(array $context): array
    {
        return [
            'size' => $context['size'],
            'pnl' => $context['pnl'],
            'max_pain' => $context['max_pain'],
            'max_pain_formatted' => Format::formatMoney(Format::numericString($context['max_pain'])),
        ];
    }

    /**
     * @param  PositionContext  $context
     * @return PositionLimitPayload
     */
    private function positionLimitPayload(array $context): array
    {
        return [
            'filled_count' => $context['filled_count'],
            'total_limits' => $context['total_limits'],
            'limits' => $context['limits'],
        ];
    }

    private function formatPositionPrice(?string $value, ?ExchangeSymbol $exchangeSymbol): ?string
    {
        if ($exchangeSymbol === null || $value === null || ! is_numeric($value)) {
            return $value;
        }

        return api_format_price($value, $exchangeSymbol);
    }

    /**
     * Live result from the weighted entry, in USDT. Zero while nothing has
     * filled; unknown when there is no price to value the fills against.
     */
    private function unrealizedPnl(Position $position, ?string $entry, ?string $currentPrice): ?string
    {
        $quantity = (string) ($position->quantity ?? '0');

        if (! Format::isPositivePrice($quantity) || ! Format::isNumericPrice($entry)) {
            return '0.00';
        }

        if (! Format::isNumericPrice($currentPrice)) {
            return null;
        }

        return Format::priceMoveResult((string) $position->direction, $entry, $currentPrice, $quantity);
    }
}
