<?php

declare(strict_types=1);

namespace App\Http\Requests\Accounts;

use Illuminate\Foundation\Http\FormRequest;

/** Stops new positions on an account. Ownership is checked by the controller, which answers 404. */
final class DisableTradingRequest extends FormRequest
{
    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'account_id' => ['required', 'integer'],
        ];
    }

    public function accountId(): int
    {
        return (int) $this->validated('account_id');
    }
}
