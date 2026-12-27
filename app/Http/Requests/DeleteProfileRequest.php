<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class DeleteProfileRequest extends FormRequest
{
    protected $errorBag = 'userDeletion';

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'password' => ['bail', 'required', 'string', 'current_password'],
        ];
    }
}
