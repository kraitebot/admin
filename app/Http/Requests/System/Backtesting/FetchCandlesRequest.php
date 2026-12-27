<?php

declare(strict_types=1);

namespace App\Http\Requests\System\Backtesting;

final class FetchCandlesRequest extends BacktestSymbolRequest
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
            'taapi_topup' => ['sometimes', 'boolean'],
        ];
    }
}
