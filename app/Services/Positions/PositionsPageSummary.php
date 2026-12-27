<?php

declare(strict_types=1);

namespace App\Services\Positions;

use App\Support\PositionFormat;

/** The summary strip and first-paint row order of the positions page. */
final class PositionsPageSummary
{
    /**
     * Adds the summary cells and orders the rows the way the page's script does
     * by default (open: notional desc, closed: result desc, unknown last), so
     * the first paint and the first update agree.
     *
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    public function apply(array $page): array
    {
        $page['aggCells'] = $this->cells($page['positions'], $page['slots']);

        usort($page['positions'], fn (array $a, array $b): int => $b['notional'] <=> $a['notional']);
        usort($page['closed'], fn (array $a, array $b): int => [$b['pnl'] !== null, $b['pnl']] <=> [$a['pnl'] !== null, $a['pnl']]);

        return $page;
    }

    /**
     * @param  array<int, array<string, mixed>>  $positions
     * @param  array{long: int, short: int}  $slots
     * @return array<int, array{label: string, value: string, sub: string, tone: ?string}>
     */
    private function cells(array $positions, array $slots): array
    {
        $count = count($positions);
        $longs = count(array_filter($positions, fn (array $position): bool => $position['side'] === 'long'));
        $exposure = array_sum(array_column($positions, 'notional'));
        $margin = array_sum(array_column($positions, 'margin'));
        // A total with an unknown part is unknown too.
        $unrealized = in_array(null, array_column($positions, 'pnl'), true) ? null : (float) array_sum(array_column($positions, 'pnl'));
        $roe = $unrealized === null ? null : ($margin > 0 ? ($unrealized / $margin) * 100 : 0.0);
        $marginShare = $exposure > 0 ? round(($margin / $exposure) * 100) : 0;

        return [
            $this->cell('Open positions', (string) $count, $longs.'L · '.($count - $longs).'S'),
            $this->cell('Total exposure', PositionFormat::usd0($exposure), 'NOTIONAL'),
            $this->cell('Margin used', PositionFormat::usd0($margin), $marginShare.'% OF NOTIONAL'),
            $this->cell('Unrealized P&L', PositionFormat::usdSigned($unrealized), PositionFormat::pctSigned($roe).' ROE', $unrealized === null ? null : ($unrealized >= 0 ? 'up' : 'down')),
            $this->cell('Capacity', $count.' / '.($slots['long'] + $slots['short']), $slots['long'].' LONG · '.$slots['short'].' SHORT'),
        ];
    }

    /** @return array{label: string, value: string, sub: string, tone: ?string} */
    private function cell(string $label, string $value, string $sub, ?string $tone = null): array
    {
        return ['label' => $label, 'value' => $value, 'sub' => $sub, 'tone' => $tone];
    }
}
