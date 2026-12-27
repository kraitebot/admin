<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Rules\MobileCursor;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class PositionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'account_id' => ['nullable', 'integer'],
            'cursor' => ['nullable', 'string', 'max:512', new MobileCursor('closed_at')],
        ];
    }
}
