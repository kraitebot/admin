<?php

declare(strict_types=1);

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;

final class TopUpRequest extends FormRequest
{
    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'amount_usdt' => ['required', 'numeric', 'min:0.01'],
            'pay_currency' => ['nullable', 'string', 'max:64'],
        ];
    }
}
