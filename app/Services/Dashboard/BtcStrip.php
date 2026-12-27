<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Kraite\Core\Models\ExchangeSymbol;
use Kraite\Core\Support\Financial\ReportingDay;

/**
 * The BTC reference price, day change and direction dots.
 */
class BtcStrip
{
    public function __construct(
        private readonly Candles $candles,
    ) {}

    /**
     * BTC reference strip — real mark + per-timeframe direction dots
     * computed against the engine-active timeframes, same logic as the
     * position tiles. Anchored on Binance USDT pair.
     *
     * @return array<string, mixed>|null
     */
    public function btcStrip(): ?array
    {
        $btc = $this->findBtcSymbol();
        if (! $btc) {
            return null;
        }

        $exchangeSymbolId = (int) $btc->es_id;
        // The same candles for every trader and tab, so a few seconds of
        // reuse spares one read per poll.
        [$opens, $spark] = Cache::remember("dashboard.btc-candles:{$exchangeSymbolId}", 5, fn (): array => [
            $this->candles->loadCandleOpens([$exchangeSymbolId])[$exchangeSymbolId] ?? [],
            $this->candles->loadFourHourSparks([$exchangeSymbolId])[$exchangeSymbolId] ?? [],
        ]);
        $btcEs = ExchangeSymbol::find($exchangeSymbolId);
        $mark = $this->btcMark($exchangeSymbolId, $btcEs);

        return [
            'token' => 'BTC',
            'name' => $btc->name ?? 'Bitcoin',
            'image' => $btc->image_url,
            'mark' => $this->btcFormattedMark($mark, $btcEs),
            'day_change_pct' => $this->btcTraderDayChangePct($exchangeSymbolId, $mark),
            'spark_4h' => $spark,
            'dots' => $this->candles->buildTimeframeDots($mark, $opens),
        ];
    }

    private function findBtcSymbol(): ?\stdClass
    {
        return DB::table('exchange_symbols')
            ->join('symbols', 'symbols.id', '=', 'exchange_symbols.symbol_id')
            ->join('api_systems', 'api_systems.id', '=', 'exchange_symbols.api_system_id')
            ->where('symbols.token', 'BTC')
            ->where('exchange_symbols.quote', 'USDT')
            ->where('api_systems.canonical', 'binance')
            ->select('exchange_symbols.id as es_id', 'symbols.name', 'symbols.image_url')
            ->first();
    }

    private function btcMark(int $exchangeSymbolId, ?ExchangeSymbol $exchangeSymbol): ?string
    {
        return $this->candles->markOrLastClose(
            $exchangeSymbolId,
            Format::nullableString($exchangeSymbol?->mark_price),
        );
    }

    private function btcFormattedMark(?string $mark, ?ExchangeSymbol $exchangeSymbol): ?string
    {
        return $mark !== null && $exchangeSymbol ? api_format_price($mark, $exchangeSymbol) : $mark;
    }

    /**
     * Live BTC change from midnight in the trader's configured day basis.
     * Reporting offsets are quarter-hour aligned, so the matching 15-minute
     * candle is the exact opening price for that trader day.
     */
    private function btcTraderDayChangePct(int $exchangeSymbolId, ?string $mark): ?string
    {
        if (! is_numeric($mark)) {
            return null;
        }

        $dayOpen = $this->btcDayOpen($exchangeSymbolId);
        if (! is_numeric($dayOpen) || bccomp($dayOpen, '0', 16) <= 0) {
            return null;
        }

        $change = bcmul(
            bcdiv(bcsub($mark, $dayOpen, 16), $dayOpen, 16),
            '100',
            8,
        );
        $rounded = bcround($change, precision: 2);

        return bccomp($rounded, '0', 2) === 0 ? '0.00' : $rounded;
    }

    private function btcDayOpen(int $exchangeSymbolId): ?string
    {
        $dayStart = ReportingDay::forUser(Auth::user())
            ->startOfDayUtc(CarbonImmutable::now())
            ->getTimestamp();
        $dayOpen = DB::table('candles')
            ->where('exchange_symbol_id', $exchangeSymbolId)
            ->where('timeframe', '15m')
            ->where('timestamp', $dayStart)
            ->value('open');

        return $dayOpen === null ? null : (string) $dayOpen;
    }
}
