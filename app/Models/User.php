<?php

declare(strict_types=1);

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Kraite\Core\Support\NotificationService;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property bool|int<0, 1>|null $is_admin
 */
#[Fillable(['name', 'email', 'password', 'utc_offset_minutes'])]
#[Hidden(['password', 'remember_token'])]
final class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, PasskeyAuthenticatable;

    protected static function booted(): void
    {
        // A new address has not bounced yet. The shared user class clears this
        // mark in its observer, which does not watch this class.
        self::updating(function (self $user): void {
            if (! $user->isDirty('email') || ! is_array($user->behaviours)) {
                return;
            }

            $behaviours = $user->behaviours;
            unset($behaviours['should_announce_bounced_email']);
            $user->behaviours = $behaviours;
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'is_active' => 'boolean',
            'can_trade' => 'boolean',
            'utc_offset_minutes' => 'integer',
            'behaviours' => 'array',
            // notifications_enabled stays uncast on purpose: a password reset
            // e-mail must reach a trader who muted notifications.
        ];
    }

    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $resetUrl = rtrim((string) config('kraite.admin_url'), '/').'/reset-password/'.$token.'?email='.urlencode($this->getEmailForPasswordReset());
        $expireMinutes = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60);

        NotificationService::send(
            user: $this,
            canonical: 'password_reset',
            referenceData: [
                'reset_url' => $resetUrl,
                'expire_minutes' => $expireMinutes,
            ],
            channels: ['mail'],
        );
    }
}
