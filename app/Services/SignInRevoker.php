<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Kraite\Core\Models\AppPushDevice;

/**
 * Signs the trader's phone out: its tokens stop working and it stops
 * receiving notifications. Browser sessions end through the password hash
 * check on their next request.
 */
final class SignInRevoker
{
    public function signOutPhones(User $user): void
    {
        $user->tokens()->delete();

        AppPushDevice::query()
            ->where('user_id', (int) $user->id)
            ->update(['user_id' => null, 'disabled_at' => now(), 'updated_at' => now()]);
    }
}
