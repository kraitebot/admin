<?php

declare(strict_types=1);

namespace App\Http\Requests\System\Backtesting;

use Closure;
use Kraite\Core\Enums\BacktestTimeframe;
use Kraite\Core\Models\ExchangeSymbol;

final class ToggleApprovalRequest extends BacktestSymbolRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'exchange_symbol_id' => [...$this->liveSymbolRules(), static function (string $attribute, mixed $value, Closure $fail): void {
                // The console lists Binance, and only Binance settings reach the other exchanges.
                if (! ExchangeSymbol::query()->whereKey($value)->whereHas('apiSystem', static fn ($query) => $query->where('canonical', 'binance'))->exists()) {
                    $fail('A backtest decision is taken on the Binance listing.');
                }
            }],
            'approve' => ['required', 'boolean'],
            'timeframe' => ['nullable', 'string', 'in:'.implode(',', BacktestTimeframe::values())],
            // Bounds are what the columns can hold without overflowing or rounding to zero.
            'gap_long_percent' => ['nullable', 'numeric', 'min:0.01', 'max:999.99'],
            'gap_short_percent' => ['nullable', 'numeric', 'min:0.01', 'max:999.99'],
            'tp_percent' => ['nullable', 'numeric', 'min:0.001', 'max:999.999'],
            'sl_percent' => ['nullable', 'numeric', 'min:0.01', 'max:999.99'],
        ];
    }
}
