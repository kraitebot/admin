<?php

declare(strict_types=1);

namespace App\Http\Requests\System\Backtesting;

final class RunBacktestRequest extends BacktestSymbolRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'exchange_symbol_id' => $this->symbolRules(),
            'timeframe' => $this->timeframeRules(),
            'tp_percent' => ['required', 'numeric', 'gt:0'],
            'gap_long_percent' => ['nullable', 'numeric', 'gt:0'],
            'gap_short_percent' => ['nullable', 'numeric', 'gt:0'],
            'sl_percent' => ['required', 'numeric', 'gt:0'],
            'limit_hit' => ['nullable', 'integer', 'min:1'],
            'max_rows' => ['sometimes', 'integer', 'min:10', 'max:1000'],
            ...$this->windowRules(),
        ];
    }
}
