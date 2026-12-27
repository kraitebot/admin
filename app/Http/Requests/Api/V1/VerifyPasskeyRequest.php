<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;

final class VerifyPasskeyRequest extends PasskeyCredentialRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'challenge_id' => ['required', 'uuid'],
            // The size bounds sit far above any real authenticator answer.
            'credential' => ['required', 'array', 'max:10'],
            'credential.id' => ['required', 'string', 'max:2048'],
            'credential.rawId' => ['required', 'string', 'max:2048'],
            'credential.type' => ['required', 'string', 'in:public-key'],
            'credential.response' => ['required', 'array', 'max:10'],
            'credential.response.*' => ['nullable', 'max:65536'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ];
    }
}
