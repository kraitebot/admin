<?php

declare(strict_types=1);

namespace App\Http\Requests\System\Backtesting;

final class EnsureCoverageRequest extends BacktestSymbolRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'exchange_symbol_id' => $this->liveSymbolRules(),
            'timeframe' => $this->timeframeRules(),
            ...$this->windowRules(),
        ];
    }
}
