<?php

declare(strict_types=1);

namespace App\Http\Requests\System\Backtesting;

use App\Services\Backtesting\BacktestInsightsService;
use Closure;
use InvalidArgumentException;

final class AiInsightsRequest extends BacktestSymbolRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'exchange_symbol_id' => $this->symbolRules(),
            'timeframe' => $this->timeframeRules(),
            'totals' => ['required', 'array'],
            'regimes' => ['nullable', 'array'],
            'meta' => ['required', 'array'],
            'config' => ['required', 'array', $this->readableMultipliers(...)],
            'rows' => ['nullable', 'array'],
        ];
    }

    /**
     * Checked on `config` as a whole: a rule on the nested key would strip the
     * other settings out of the validated data.
     */
    private function readableMultipliers(string $attribute, mixed $value, Closure $fail): void
    {
        $multipliers = is_array($value) ? ($value['multipliers'] ?? null) : null;

        if (! is_string($multipliers)) {
            return;
        }

        try {
            BacktestInsightsService::assertValidMultipliers(array_filter(
                array_map('trim', explode(',', $multipliers)),
                static fn (string $part): bool => $part !== '',
            ));
        } catch (InvalidArgumentException $exception) {
            $fail($exception->getMessage());
        }
    }
}
