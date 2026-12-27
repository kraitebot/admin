<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\OpenPositionsRemain;
use App\Models\User;
use App\Support\ExchangeCredentials;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\Payment;
use Kraite\Core\Models\Position;

/**
 * Removes a trader: sign-in, passkeys, phone access, exchange accounts, stored
 * keys (and their copies in the change log) and settings. Payment and wallet
 * rows stay, without name or e-mail; the user row then stays with them, or with
 * a coupon link, as an anonymous, unusable record. Past notifications lose their
 * address and text. All of it happens or none of it. Open positions block it:
 * the engine could no longer manage them without the keys.
 *
 * Writes go through the query builder on purpose: model observers would copy
 * the old keys into the change log again.
 */
final class AccountDeletion
{
    private const ORDER_PREFIX = 'order-deleted-';

    /** @throws OpenPositionsRemain */
    public function delete(User $user): void
    {
        DB::transaction(function () use ($user): void {
            // A payment notice locks its payment first and the user second;
            // taking them the other way round here would deadlock the two.
            DB::table('payments')->where('user_id', $user->id)->lockForUpdate()->pluck('id');

            $row = DB::table('users')->where('id', $user->id)->lockForUpdate()->first();

            if ($row === null) {
                return;
            }

            $accountIds = DB::table('accounts')->where('user_id', $row->id)->lockForUpdate()->pluck('id')->all();
            $openPositions = Position::query()->whereIn('account_id', $accountIds)->opened()->count();

            if ($openPositions > 0) {
                throw new OpenPositionsRemain($openPositions);
            }

            $this->removeExchangeAccounts((int) $row->id, $accountIds);
            $this->removeSignIn((int) $row->id, (string) $row->email);
            $this->eraseNotificationText((int) $row->id);

            if (! $this->keepsRecords((int) $row->id)) {
                DB::table('users')->where('id', $row->id)->delete();

                return;
            }

            $this->stripIdentityFromMoneyRecords((int) $row->id, (string) $row->email, (string) $row->name);
            $this->anonymiseUser((int) $row->id);
        });
    }

    /** The payment a gateway message refers to after its order id lost the e-mail. */
    public static function anonymisedPayment(string $orderId): ?Payment
    {
        if (preg_match('/\Aorder-.+-(\d+)\z/', $orderId, $match) !== 1) {
            return null;
        }

        return Payment::query()
            ->whereKey((int) $match[1])
            ->where('order_id', self::ORDER_PREFIX.$match[1])
            ->first();
    }

    /**
     * A late gateway message still carries the old order id and description.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function withoutIdentity(Payment $payment, array $payload): array
    {
        if (! str_starts_with((string) $payment->order_id, self::ORDER_PREFIX)) {
            return $payload;
        }

        unset($payload['order_description'], $payload['customer_email']);
        $payload['order_id'] = $payment->order_id;

        return $payload;
    }

    /** @param  list<int>  $accountIds */
    private function removeExchangeAccounts(int $userId, array $accountIds): void
    {
        $this->purgeLoggedKeys($userId, $accountIds);

        foreach (['forbidden_hostnames', 'binance_listen_keys'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->whereIn('account_id', $accountIds)->delete();
            }
        }

        // The row itself stays as an empty, soft deleted shell: positions and
        // income history point at it.
        $columns = Schema::getColumnListing('accounts');
        $blank = array_fill_keys(array_intersect([...ExchangeCredentials::COLUMNS, 'disabled_reason'], $columns), null);

        foreach ($accountIds as $accountId) {
            DB::table('accounts')->where('id', $accountId)->update($blank + [
                'name' => 'Deleted account '.$accountId,
                'is_active' => false,
                'can_trade' => false,
                'deleted_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function eraseNotificationText(int $userId): void
    {
        DB::table('notification_logs')->where('user_id', $userId)->update([
            'recipient' => 'deleted user',
            'message_id' => null,
            'http_headers_sent' => null,
            'http_headers_received' => null,
            'gateway_response' => null,
            'content_dump' => null,
            'raw_email_content' => null,
            'error_message' => null,
        ]);
    }

    /** @param  list<int>  $accountIds */
    private function purgeLoggedKeys(int $userId, array $accountIds): void
    {
        // Connectivity drafts are force deleted after each test; only their
        // log rows still say whose they were.
        $draftIds = DB::table('model_logs')
            ->where('loggable_type', Account::class)
            ->where('attribute_name', 'user_id')
            ->where('new_value', (string) $userId)
            ->pluck('loggable_id')
            ->all();

        DB::table('model_logs')
            ->where('loggable_type', Account::class)
            ->whereIn('loggable_id', [...$accountIds, ...$draftIds])
            ->whereIn('attribute_name', ExchangeCredentials::COLUMNS)
            ->delete();
    }

    private function removeSignIn(int $userId, string $email): void
    {
        DB::table('passkeys')->where('user_id', $userId)->delete();
        DB::table('personal_access_tokens')
            ->whereIn('tokenable_type', [(new User)->getMorphClass(), \Kraite\Core\Models\User::class])
            ->where('tokenable_id', $userId)
            ->delete();
        DB::table('app_push_devices')->where('user_id', $userId)->delete();
        DB::table('sessions')->where('user_id', $userId)->delete();
        DB::table('password_reset_tokens')->where('email', $email)->delete();
    }

    /**
     * Money rows and coupon links are permanent and hold on to the user row. The
     * coupon table belongs to the public site, so it may not exist here.
     */
    private function keepsRecords(int $userId): bool
    {
        return DB::table('payments')->where('user_id', $userId)->exists()
            || DB::table('wallet_transactions')->where('user_id', $userId)->exists()
            || (Schema::hasTable('coupon_user') && DB::table('coupon_user')->where('user_id', $userId)->exists());
    }

    private function stripIdentityFromMoneyRecords(int $userId, string $email, string $name): void
    {
        $replacements = [];
        $payments = DB::table('payments')->where('user_id', $userId)->lockForUpdate()->get();

        foreach ($payments as $payment) {
            $replacements[(string) $payment->order_id] = self::ORDER_PREFIX.$payment->id;
        }

        $replacements[$email] = 'deleted user';

        foreach ($payments as $payment) {
            $payload = json_decode((string) ($payment->raw_payload ?? ''), true);

            if (is_array($payload)) {
                unset($payload['order_description'], $payload['customer_email']);
                $payload = json_encode($this->scrub($payload, $replacements, $name));
            }

            DB::table('payments')->where('id', $payment->id)->update([
                'order_id' => self::ORDER_PREFIX.$payment->id,
                'raw_payload' => is_string($payload) ? $payload : null,
            ]);
        }

        foreach (DB::table('wallet_transactions')->where('user_id', $userId)->get() as $transaction) {
            $meta = json_decode((string) ($transaction->meta ?? ''), true);

            DB::table('wallet_transactions')->where('id', $transaction->id)->update([
                // The stand-in is longer than a short name or address, and MySQL
                // refuses the whole removal on a text past the column's size.
                'description' => mb_substr($this->scrub((string) $transaction->description, $replacements, $name), 0, 255),
                'meta' => is_array($meta) ? json_encode($this->scrub($meta, $replacements, $name)) : $transaction->meta,
            ]);
        }
    }

    /** @param  array<string, string>  $replacements */
    private function scrub(mixed $value, array $replacements, string $name): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->scrub($item, $replacements, $name), $value);
        }

        if (! is_string($value)) {
            return $value;
        }

        foreach ($replacements as $search => $replace) {
            $value = str_ireplace((string) $search, $replace, $value);
        }

        if (mb_strlen(trim($name)) < 3) {
            return $value;
        }

        return preg_replace('/(?<![\pL\pN])'.preg_quote(trim($name), '/').'(?![\pL\pN])/iu', 'deleted user', $value) ?? '';
    }

    private function anonymiseUser(int $userId): void
    {
        $blank = array_fill_keys([
            'remember_token', 'email_verified_at', 'telegram_chat_id', 'pushover_key', 'notification_channels',
            'behaviours', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at',
            'current_connectivity_test_uuid', 'previous_logged_in_at', 'last_logged_in_at', 'subscription_id',
            'subscription_renews_at', 'subscription_paused_at', 'trial_started_at', 'active_account_id', 'last_seen_country',
            'basis_hint_country',
        ], null);

        $values = $blank + [
            'name' => 'Deleted user',
            'email' => "deleted-{$userId}@deleted.invalid",
            'password' => Hash::make(Str::random(64)),
            'status' => 'deleted',
            'is_active' => false,
            'can_trade' => false,
            'is_admin' => false,
            'notifications_enabled' => false,
            'utc_offset_minutes' => 0,
            'uuid' => (string) Str::uuid(),
            'updated_at' => now(),
        ];

        DB::table('users')
            ->where('id', $userId)
            ->update(array_intersect_key($values, array_flip(Schema::getColumnListing('users'))));
    }
}
