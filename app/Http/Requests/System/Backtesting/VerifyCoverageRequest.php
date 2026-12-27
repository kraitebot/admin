<?php

declare(strict_types=1);

namespace App\Http\Requests\System\Backtesting;

final class VerifyCoverageRequest extends BacktestSymbolRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'exchange_symbol_id' => $this->symbolRules(),
            'timeframe' => $this->timeframeRules(),
        ];
    }
}
