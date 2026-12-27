<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Kraite\Core\Support\Financial\ReportingDay;

final class DayBasisHintRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'country_code' => ['required', 'string', 'size:2', 'alpha:ascii'],
            'accept' => ['required', 'boolean'],
            'utc_offset_minutes' => [
                'nullable',
                'required_if_accepted:accept',
                'integer',
                Rule::in(array_keys(ReportingDay::selectableOffsets())),
            ],
        ];
    }
}
