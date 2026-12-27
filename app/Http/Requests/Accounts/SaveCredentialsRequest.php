<?php

declare(strict_types=1);

namespace App\Http\Requests\Accounts;

use App\Support\Accounts\AccountCredentials;
use Illuminate\Foundation\Http\FormRequest;

/** Applies a finished connectivity test. Ownership is checked by the controller, which answers 404. */
final class SaveCredentialsRequest extends FormRequest
{
    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'account_id' => ['required', 'integer'],
            'tested_block_uuid' => ['required', 'uuid'],
        ];
    }

    public function accountId(): int
    {
        return (int) $this->validated('account_id');
    }

    /**
     * The credential fields depend on the account's exchange, so they are
     * checked once the controller has found the account.
     *
     * @return array<string, mixed>
     */
    public function credentials(string $exchange, bool $required): array
    {
        return $this->validate(AccountCredentials::rules($exchange, $required));
    }
}
