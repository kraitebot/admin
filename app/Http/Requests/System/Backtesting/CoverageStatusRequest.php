<?php

declare(strict_types=1);

namespace App\Http\Requests\System\Backtesting;

final class CoverageStatusRequest extends BacktestSymbolRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'block_uuid' => ['required', 'string'],
        ];
    }
}
