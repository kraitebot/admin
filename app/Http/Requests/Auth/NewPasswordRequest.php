<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Models\User;
use App\Rules\StrongPassword;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Password;

final class NewPasswordRequest extends FormRequest
{
    private ?bool $needsName = null;

    /** @return array<string, array<int, string|StrongPassword>> */
    public function rules(): array
    {
        $rules = [
            'token' => ['bail', 'required', 'string'],
            'email' => ['bail', 'required', 'string', 'email'],
            'password' => ['bail', 'required', 'string', new StrongPassword, 'confirmed'],
        ];

        if ($this->needsName()) {
            $rules['name'] = ['required', 'string', 'min:2', 'max:255'];
        }

        return $rules;
    }

    public function needsName(): bool
    {
        return $this->needsName ??= self::userNeedsName($this->input('email'), $this->input('token'));
    }

    /** Only the holder of a valid reset link learns that a name is missing. */
    public static function userNeedsName(mixed $email, mixed $token): bool
    {
        if (! is_string($email) || $email === '' || ! is_string($token)) {
            return false;
        }

        $user = User::where('email', $email)->first();

        return $user !== null && blank($user->name) && Password::broker()->tokenExists($user, $token);
    }
}
