<?php

declare(strict_types=1);

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Kraite\Core\Models\Subscription;

final class ChangeSubscriptionRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'subscription_id' => [
                'required',
                'integer',
                Rule::exists('subscriptions', 'id')
                    ->where(static fn ($query) => $query
                        ->where('is_active', true)
                        ->where('canonical', '!=', Subscription::CANONICAL_BLACK)),
            ],
            'active_account_id' => [
                'nullable',
                'integer',
                Rule::exists('accounts', 'id')->where('user_id', $this->user()?->id),
            ],
        ];
    }
}
