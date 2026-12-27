<?php

declare(strict_types=1);

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;

/** The signed "top up" link from an e-mail. */
final class QuickTopUpRequest extends FormRequest
{
    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'user' => 'required|integer|exists:users,id',
            'amount' => 'required|numeric|min:0.01',
            'coin' => 'required|string',
        ];
    }
}
