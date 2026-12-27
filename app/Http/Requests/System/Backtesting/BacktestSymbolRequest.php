<?php

declare(strict_types=1);

namespace App\Http\Requests\System\Backtesting;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Kraite\Core\Enums\BacktestTimeframe;
use Kraite\Core\Models\ExchangeSymbol;

/**
 * Shared rules of the backtesting console. Access is enforced by the route's
 * admin middleware.
 */
abstract class BacktestSymbolRequest extends FormRequest
{
    /**
     * @return array<int, mixed>
     */
    protected function symbolRules(): array
    {
        return ['bail', 'required', 'integer', 'exists:exchange_symbols,id'];
    }

    /**
     * A listing retired by a rename is a sealed archive: nothing may write to it.
     *
     * @return array<int, mixed>
     */
    protected function liveSymbolRules(): array
    {
        return [...$this->symbolRules(), static function (string $attribute, mixed $value, Closure $fail): void {
            if (! ExchangeSymbol::query()->notRenamed()->whereKey($value)->exists()) {
                $fail('This listing was renamed on the exchange. Its history is sealed.');
            }
        }];
    }

    /**
     * @return array<int, mixed>
     */
    protected function timeframeRules(): array
    {
        return ['required', 'string', 'in:'.implode(',', BacktestTimeframe::values())];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function windowRules(): array
    {
        return [
            'since' => ['nullable', 'date'],
            'candles_back' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'max_months' => ['sometimes', 'integer', 'min:1', 'max:48'],
        ];
    }
}
