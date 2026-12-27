<?php

declare(strict_types=1);

namespace App\Rules;

/** What the iPhone app may send as its push token, on sign-in and sign-out. */
final class ExpoPushToken
{
    /** @return list<string> */
    public static function rules(): array
    {
        return [
            'string',
            'max:255',
            'regex:/\A(?:Expo|Exponent)PushToken\[[A-Za-z0-9_-]+\]\z/',
        ];
    }
}
