<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

/**
 * Where a position sits between its take profit, its ladder rungs and its stop.
 *
 * @phpstan-import-type TrackGeometry from PositionCards
 */
class PositionGeometry
{
    /**
     * Notional position value (USDT) at the live mark — quantity × current.
     * Returns null when either input is missing or non-numeric.
     */
    public function computeSize(?string $quantity, ?string $currentPrice): ?string
    {
        if ($quantity === null || $currentPrice === null
            || ! is_numeric($quantity) || ! is_numeric($currentPrice)) {
            return null;
        }

        return number_format((float) bcmul($quantity, $currentPrice, 8), 2, '.', '');
    }

    /**
     * Where the live price sits between the original profit price (start)
     * and the deepest limit (end), as a 0–100 percentage. Direction-aware:
     * LONG has TP above and limits below (start > end), SHORT inverts.
     * Returns "0.0" when any input is missing or non-numeric so the bar
     * never explodes on degenerate data.
     */
    public function computeAlphaPathPercent(?string $start, ?string $end, ?string $current): string
    {
        if (! Format::isNumericPrice($start) || ! Format::isNumericPrice($end) || ! Format::isNumericPrice($current)) {
            return '0.0';
        }

        return $this->formatAlphaFraction($this->alphaPathFraction($start, $end, $current));
    }

    /**
     * @param  numeric-string  $start
     * @param  numeric-string  $end
     * @param  numeric-string  $current
     * @return numeric-string
     */
    private function alphaPathFraction(string $start, string $end, string $current): string
    {
        if (Format::pricesEqual($start, $end)) {
            return '0';
        }

        return bccomp($end, $start, 16) >= 0
            ? $this->shortAlphaPathFraction($start, $end, $current)
            : $this->longAlphaPathFraction($start, $end, $current);
    }

    /**
     * @param  numeric-string  $start
     * @param  numeric-string  $end
     * @param  numeric-string  $current
     * @return numeric-string
     */
    private function shortAlphaPathFraction(string $start, string $end, string $current): string
    {
        if (bccomp($current, $start, 16) <= 0) {
            return '0';
        }

        if (bccomp($current, $end, 16) >= 0) {
            return '1';
        }

        return bcdiv(bcsub($current, $start, 16), bcsub($end, $start, 16), 6);
    }

    /**
     * @param  numeric-string  $start
     * @param  numeric-string  $end
     * @param  numeric-string  $current
     * @return numeric-string
     */
    private function longAlphaPathFraction(string $start, string $end, string $current): string
    {
        if (bccomp($current, $start, 16) >= 0) {
            return '0';
        }

        if (bccomp($current, $end, 16) <= 0) {
            return '1';
        }

        return bcdiv(bcsub($start, $current, 16), bcsub($start, $end, 16), 6);
    }

    /** @param  numeric-string  $fraction */
    private function formatAlphaFraction(string $fraction): string
    {
        return number_format((float) bcmul($fraction, '100', 2), 1, '.', '');
    }

    /**
     * Distance from the current TP (entry-side anchor) to the next pending
     * limit, expressed as how far the live price has travelled along that
     * leg in 0–100 %. 100 = price has reached the next rung; 0 = price is
     * still at TP. Same null-safe contract as computeAlphaPathPercent.
     */
    public function computeAlphaLimitPercent(?string $tp, ?string $nextLimit, ?string $current): string
    {
        if (! Format::isNumericPrice($tp) || ! Format::isNumericPrice($nextLimit) || ! Format::isNumericPrice($current)) {
            return '0.0';
        }

        $fraction = $this->alphaLimitFraction($tp, $nextLimit, $current);
        if ($fraction === null) {
            return '0.0';
        }

        return $this->formatAlphaFraction($this->clampAlphaFraction($fraction));
    }

    /**
     * @param  numeric-string  $tp
     * @param  numeric-string  $nextLimit
     * @param  numeric-string  $current
     * @return numeric-string|null
     */
    private function alphaLimitFraction(string $tp, string $nextLimit, string $current): ?string
    {
        if (Format::pricesEqual($tp, $nextLimit)) {
            return '0';
        }

        $ascending = bccomp($nextLimit, $tp, 16) >= 0;
        $num = $this->alphaLimitNumerator($tp, $current, $ascending);
        $den = $this->alphaLimitDenominator($tp, $nextLimit, $ascending);

        return bccomp($den, '0', 16) === 0 ? null : bcdiv($num, $den, 6);
    }

    /**
     * @param  numeric-string  $tp
     * @param  numeric-string  $current
     * @return numeric-string
     */
    private function alphaLimitNumerator(string $tp, string $current, bool $ascending): string
    {
        return $ascending ? bcsub($current, $tp, 16) : bcsub($tp, $current, 16);
    }

    /**
     * @param  numeric-string  $tp
     * @param  numeric-string  $nextLimit
     * @return numeric-string
     */
    private function alphaLimitDenominator(string $tp, string $nextLimit, bool $ascending): string
    {
        return $ascending ? bcsub($nextLimit, $tp, 16) : bcsub($tp, $nextLimit, 16);
    }

    /**
     * @param  numeric-string  $fraction
     * @return numeric-string
     */
    private function clampAlphaFraction(string $fraction): string
    {
        if (bccomp($fraction, '0', 16) < 0) {
            return '0';
        }

        return bccomp($fraction, '1', 16) > 0 ? '1' : $fraction;
    }

    public function takeProfitDistancePercent(?string $current, ?string $target, string $direction): ?string
    {
        return match ($direction) {
            'LONG' => $this->directionalPriceDistancePercent($current, $target, true),
            'SHORT' => $this->directionalPriceDistancePercent($current, $target, false),
            default => null,
        };
    }

    public function nextLimitDistancePercent(?string $current, ?string $target, string $direction): ?string
    {
        return match ($direction) {
            'LONG' => $this->directionalPriceDistancePercent($current, $target, false),
            'SHORT' => $this->directionalPriceDistancePercent($current, $target, true),
            default => null,
        };
    }

    private function directionalPriceDistancePercent(?string $current, ?string $target, bool $targetAbove): ?string
    {
        if (! Format::isPositivePrice($current) || ! Format::isNumericPrice($target)) {
            return null;
        }

        $distance = $this->priceDistance($current, $target, $targetAbove);

        if (bccomp($distance, '0', 16) <= 0) {
            return '0.00';
        }

        $percentage = bcmul(bcdiv($distance, $current, 16), '100', 8);

        return bcround($percentage, precision: 2);
    }

    /**
     * @param  numeric-string  $current
     * @param  numeric-string  $target
     * @return numeric-string
     */
    private function priceDistance(string $current, string $target, bool $targetAbove): string
    {
        return $targetAbove
            ? bcsub($target, $current, 16)
            : bcsub($current, $target, 16);
    }

    /**
     * Lifecycle-track geometry in the design's STAGE grammar (decoded from
     * the design mock data, where the markers advance by lifecycle stage
     * rather than by price distance — real ladder prices sit so close to
     * the mark that a price-proportional scale piles every marker onto the
     * left edge):
     *
     *  - Ladder rungs occupy fixed slots spread across 26%…80%; rungs that
     *    have FILLED disappear from the ladder.
     *  - SL owns the final 100% stage after the deepest configured rung.
     *  - TP starts hard-left (0% — a fresh position's first TP). Each WAP
     *    (filled rung) slides it right to that rung's slot; the tile draws
     *    a trace from 0% to the current TP so the slide stays visible.
     *  - PX marker travels from TP toward the NEXT pending rung's slot,
     *    proportional to that leg's progress. After every rung fills, PX
     *    travels from the WAP-adjusted TP toward SL instead.
     *
     * @return TrackGeometry|null
     */
    public function trackGeometry(int $filledCount, int $totalLimits, float $alphaLimitPct): ?array
    {
        if ($totalLimits < 1) {
            return null;
        }

        $tp = $filledCount === 0 ? 0.0 : $this->trackSlot(min($filledCount, $totalLimits), $totalLimits);
        $nextAnchor = $filledCount < $totalLimits
            ? $this->trackSlot($filledCount + 1, $totalLimits)
            : 100.0;

        $fraction = max(0.0, min(100.0, $alphaLimitPct)) / 100.0;
        $px = round($tp + ($nextAnchor - $tp) * $fraction, 1);

        return [
            'tp_pct' => $tp,
            'px_pct' => $px,
            'sl_pct' => 100.0,
            'gain_left' => round(min($tp, $px), 1),
            'gain_width' => round(abs($px - $tp), 1),
            'rungs' => $this->trackRungs($filledCount, $totalLimits),
        ];
    }

    private function trackSlot(int $index, int $totalLimits): float
    {
        if ($totalLimits === 1) {
            return 53.0;
        }

        return round(26.0 + ($index - 1) * (54.0 / ($totalLimits - 1)), 1);
    }

    /** @return array<int, array{index: int, pct: float}> */
    private function trackRungs(int $filledCount, int $totalLimits): array
    {
        $rungs = [];
        for ($i = $filledCount + 1; $i <= $totalLimits; $i++) {
            $rungs[] = ['index' => $i, 'pct' => $this->trackSlot($i, $totalLimits)];
        }

        return $rungs;
    }
}
