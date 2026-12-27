<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PositionsRequest;
use App\Services\MobileAccounts;
use App\Services\Positions\PositionFigures;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\CursorPaginator;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\Position;

final class PositionsController extends Controller
{
    private const PAGE_SIZE = 20;

    private const POSITION_COLUMNS = [
        'id', 'account_id', 'exchange_symbol_id', 'parsed_trading_pair',
        'direction', 'leverage', 'opened_at', 'closed_at', 'opening_price',
        'closing_price', 'margin', 'quantity', 'pnl', 'was_waped', 'was_fast_traded',
    ];

    private const FILL_RELATION = 'orders:id,position_id,type,status,side,quantity,filled_quantity,price';

    public function __construct(private readonly PositionFigures $figures) {}

    public function __invoke(PositionsRequest $request, MobileAccounts $mobileAccounts): JsonResponse
    {
        $validated = $request->validated();
        $accounts = $mobileAccounts->ownedBy($request->user()->id);
        $selected = $mobileAccounts->selected($accounts, $validated['account_id'] ?? null);

        return response()->json([
            'data' => [
                'accounts' => $mobileAccounts->payload($accounts),
                'selected_account_id' => $selected?->id,
                'history' => $selected ? $this->historyFor($selected) : null,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function historyFor(Account $account): array
    {
        $query = $this->closedPositions($account);
        $summary = $this->positionSummaryFor($query);
        $positions = $this->positionPageFor($query);

        return [
            'summary' => $summary,
            'positions' => collect($positions->items())
                ->map(fn (Position $position): array => $this->serializePosition($position))
                ->values(),
            'next_cursor' => $positions->nextCursor()?->encode(),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  Builder<Position>  $query
     * @return array{count: int, long: int, short: int, wins: int, losses: int, realized_pnl: ?string}
     */
    private function positionSummaryFor(Builder $query): array
    {
        $summary = (clone $query)
            ->selectRaw('COUNT(*) as position_count')
            ->selectRaw("SUM(CASE WHEN direction = 'LONG' THEN 1 ELSE 0 END) as long_count")
            ->selectRaw("SUM(CASE WHEN direction = 'SHORT' THEN 1 ELSE 0 END) as short_count")
            ->selectRaw('SUM(CASE WHEN pnl > 0 THEN 1 ELSE 0 END) as wins')
            ->selectRaw('SUM(CASE WHEN pnl < 0 THEN 1 ELSE 0 END) as losses')
            ->selectRaw('SUM(pnl) as realized_pnl')
            ->first();
        [$wins, $losses, $realized] = $this->addCalculatedResults(
            $query,
            (int) ($summary?->wins ?? 0),
            (int) ($summary?->losses ?? 0),
            $summary?->realized_pnl !== null ? (string) $summary->realized_pnl : null,
        );

        return [
            'count' => (int) ($summary?->position_count ?? 0),
            'long' => (int) ($summary?->long_count ?? 0),
            'short' => (int) ($summary?->short_count ?? 0),
            'wins' => $wins,
            'losses' => $losses,
            'realized_pnl' => $realized !== null ? $this->trimNumber($realized) : null,
        ];
    }

    /**
     * Rows without an exchange result are calculated exactly as their own
     * entries show them, which needs their fills: the database cannot sum them.
     *
     * @param  Builder<Position>  $query
     * @return array{0: int, 1: int, 2: ?string}
     */
    private function addCalculatedResults(Builder $query, int $wins, int $losses, ?string $realized): array
    {
        (clone $query)
            ->whereNull('pnl')
            ->select(self::POSITION_COLUMNS)
            ->with(self::FILL_RELATION)
            ->chunkById(500, function (Collection $positions) use (&$wins, &$losses, &$realized): void {
                foreach ($positions as $position) {
                    $pnl = $this->calculatedPnl($position);
                    if ($pnl === null) {
                        continue;
                    }

                    $wins += bccomp($pnl, '0', 18) > 0 ? 1 : 0;
                    $losses += bccomp($pnl, '0', 18) < 0 ? 1 : 0;
                    $realized = bcadd($realized ?? '0', $pnl, 16);
                }
            });

        return [$wins, $losses, $realized];
    }

    /**
     * @param  Builder<Position>  $query
     * @return CursorPaginator<int, Position>
     */
    private function positionPageFor(Builder $query): CursorPaginator
    {
        return $query
            ->select(self::POSITION_COLUMNS)
            ->with([
                'exchangeSymbol:id,symbol_id,quote,price_precision,quantity_precision,tick_size',
                'exchangeSymbol.symbol:id,token,name,image_url',
                self::FILL_RELATION,
            ])
            ->orderByDesc('closed_at')
            ->orderByDesc('id')
            ->cursorPaginate(self::PAGE_SIZE);
    }

    /**
     * @return Builder<Position>
     */
    private function closedPositions(Account $account): Builder
    {
        return Position::query()
            ->whereBelongsTo($account)
            ->where('status', 'closed')
            ->whereNotNull('closed_at');
    }

    /**
     * @return array<string, mixed>
     */
    private function serializePosition(Position $position): array
    {
        return [
            ...$this->positionIdentity($position),
            ...$this->positionTrade($position),
            ...$this->positionFinancials($position),
            'was_waped' => (bool) $position->was_waped,
            'was_fast_traded' => (bool) $position->was_fast_traded,
        ];
    }

    /** @return array<string, int|string|null> */
    private function positionIdentity(Position $position): array
    {
        $exchangeSymbol = $position->exchangeSymbol;
        $symbol = $exchangeSymbol?->symbol;

        return [
            'id' => $position->id,
            'symbol' => $this->positionSymbol($position, $symbol?->token, $exchangeSymbol?->quote),
            'token' => $symbol?->token,
            'token_name' => $symbol?->name,
            'token_image' => $symbol?->image_url,
        ];
    }

    private function positionSymbol(Position $position, ?string $token, ?string $quote): string
    {
        return $position->parsed_trading_pair
            ?? ($token && $quote ? "{$token}{$quote}" : $token)
            ?? 'Unknown';
    }

    /** @return array<string, int|string|null> */
    private function positionTrade(Position $position): array
    {
        $durationSeconds = $position->opened_at && $position->closed_at
            ? (int) $position->opened_at->diffInSeconds($position->closed_at, true)
            : null;

        return [
            'direction' => mb_strtoupper((string) $position->direction),
            'leverage' => (int) $position->leverage,
            'opened_at' => $position->opened_at?->toIso8601String(),
            'closed_at' => $position->closed_at?->toIso8601String(),
            'duration_seconds' => $durationSeconds,
        ];
    }

    /** @return array<string, string|float|null> */
    private function positionFinancials(Position $position): array
    {
        $exchangeSymbol = $position->exchangeSymbol;
        $pnl = $this->realizedPnl($position);
        $margin = $position->margin !== null ? (string) $position->margin : null;

        return [
            // The weighted entry, as the web shows it; the stored opening price is only the first fill.
            'entry_price' => $this->formatPrice($this->figures->displayEntryPrice($this->figures->entryPrice($position)), $exchangeSymbol),
            'exit_price' => $this->formatPrice($position->closing_price, $exchangeSymbol),
            'quantity' => $this->formatQuantity($position->quantity, $exchangeSymbol),
            'margin' => $this->formattedMargin($margin),
            'pnl' => $pnl,
            'return_pct' => $pnl !== null && $margin !== null && bccomp($margin, '0', 8) > 0
                ? round((float) bcdiv(bcmul($pnl, '100', 8), $margin, 8), 2)
                : null,
        ];
    }

    private function formattedMargin(?string $margin): ?string
    {
        return $margin !== null ? $this->trimNumber($margin) : null;
    }

    private function realizedPnl(Position $position): ?string
    {
        return $position->pnl !== null
            ? $this->trimNumber((string) $position->pnl)
            : $this->calculatedPnl($position);
    }

    private function calculatedPnl(Position $position): ?string
    {
        $entryPrice = $this->figures->entryPrice($position);

        if ($entryPrice === null || $position->closing_price === null || $position->quantity === null) {
            return null;
        }

        // Same rule as the summary: without a known side there is no result.
        $direction = mb_strtoupper((string) $position->direction);

        if ($direction !== 'LONG' && $direction !== 'SHORT') {
            return null;
        }

        return $this->trimNumber(PositionFigures::grossResult(
            $direction,
            $entryPrice,
            (string) $position->closing_price,
            (string) $position->quantity,
        ));
    }

    private function formatPrice(mixed $price, mixed $exchangeSymbol): ?string
    {
        if ($price === null) {
            return null;
        }

        return $exchangeSymbol
            ? api_format_price((string) $price, $exchangeSymbol)
            : $this->trimNumber((string) $price);
    }

    private function formatQuantity(mixed $quantity, mixed $exchangeSymbol): ?string
    {
        if ($quantity === null) {
            return null;
        }

        return $exchangeSymbol
            ? api_format_quantity((string) $quantity, $exchangeSymbol)
            : $this->trimNumber((string) $quantity);
    }

    private function trimNumber(string $number): string
    {
        // A very small float prints in exponent form, where trailing zeros
        // belong to the exponent.
        if (stripos($number, 'e') !== false) {
            $number = sprintf('%.18F', (float) $number);
        }

        if (str_contains($number, '.')) {
            $number = mb_rtrim(mb_rtrim($number, '0'), '.');
        }

        return $number === '' || $number === '-' ? '0' : $number;
    }
}
