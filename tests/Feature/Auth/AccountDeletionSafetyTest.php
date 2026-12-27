<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\AccountDeletion;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function (): void {
    prepareAccountDeletionSchema();

    // Mirrors the public site's table, whose user key refuses a user delete.
    if (! Schema::hasTable('coupon_user')) {
        Schema::create('coupon_user', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('coupon_id');
        });
    }
});

function accountWithPosition(User $user, string $status): int
{
    $accountId = (int) DB::table('accounts')->insertGetId([
        'name' => 'Main Binance',
        'user_id' => $user->id,
        'binance_api_key' => 'cipher-key',
        'is_active' => true,
    ]);
    DB::table('positions')->insert(['account_id' => $accountId, 'status' => $status, 'uuid' => (string) Str::uuid()]);

    return $accountId;
}

it('deletes a trader who holds a coupon and has no money history, keeping the coupon link', function (): void {
    $user = User::factory()->create(['name' => 'Jane Trader', 'email' => 'jane@kraite.test']);
    DB::table('coupon_user')->insert(['user_id' => $user->id, 'coupon_id' => 1]);

    $this->actingAs($user)->from('/profile')->delete('/profile', ['password' => 'password'])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/');

    $row = DB::table('users')->find($user->id);
    expect($row->email)->toBe("deleted-{$user->id}@deleted.invalid")
        ->and($row->status)->toBe('deleted')
        ->and(DB::table('coupon_user')->where('user_id', $user->id)->count())->toBe(1);
});

it('refuses to delete a trader with an open position and changes nothing', function (string $status): void {
    $user = User::factory()->create(['email' => 'jane@kraite.test']);
    $accountId = accountWithPosition($user, $status);

    $this->actingAs($user)->from('/profile')->delete('/profile', ['password' => 'password'])
        ->assertRedirect('/profile')
        ->assertSessionHasErrorsIn('userDeletion', ['password' => 'You still have 1 open position. Close it first, then delete your account.']);

    $this->assertAuthenticatedAs($user);
    $account = DB::table('accounts')->find($accountId);
    expect(DB::table('users')->find($user->id)->email)->toBe('jane@kraite.test')
        ->and($account->binance_api_key)->toBe('cipher-key')
        ->and($account->deleted_at)->toBeNull();
})->with(['new', 'opening', 'active', 'waping', 'syncing', 'closing', 'cancelling']);

it('deletes a trader whose positions are all finished, whatever another trader has open', function (string $status): void {
    $user = User::factory()->create();
    accountWithPosition($user, $status);
    accountWithPosition(User::factory()->create(), 'active');

    $this->actingAs($user)->from('/profile')->delete('/profile', ['password' => 'password'])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/');

    expect(DB::table('users')->find($user->id))->toBeNull();
})->with(['closed', 'cancelled', 'failed']);

it('erases the address and text of past notifications and keeps the rest of their history', function (): void {
    $user = User::factory()->create(['name' => 'Jane Trader', 'email' => 'jane@kraite.test']);
    $other = User::factory()->create(['email' => 'other@kraite.test']);

    foreach ([$user, $other] as $receiver) {
        DB::table('notification_logs')->insert([
            'uuid' => (string) Str::uuid(),
            'canonical' => 'position_closed',
            'user_id' => $receiver->id,
            'channel' => 'mail',
            'message_id' => 'message-'.$receiver->id,
            'recipient' => $receiver->email,
            'sent_at' => '2026-12-01 10:00:00',
            'status' => 'delivered',
            'http_headers_sent' => json_encode(['to' => $receiver->email]),
            'http_headers_received' => json_encode(['to' => $receiver->email]),
            'gateway_response' => json_encode(['to' => $receiver->email]),
            'content_dump' => 'Hello '.$receiver->email,
            'raw_email_content' => 'Hello '.$receiver->email,
            'error_message' => 'Refused '.$receiver->email,
        ]);
    }

    app(AccountDeletion::class)->delete($user);

    $row = DB::table('notification_logs')->where('user_id', $user->id)->first();
    expect(Str::lower((string) json_encode($row)))->not->toContain('jane')
        ->and($row->recipient)->toBe('deleted user')
        // Without it, a late open or bounce event cannot write the address back.
        ->and($row->message_id)->toBeNull()
        ->and($row->canonical)->toBe('position_closed')
        ->and($row->sent_at)->toBe('2026-12-01 10:00:00');

    $kept = DB::table('notification_logs')->where('user_id', $other->id)->first();
    expect($kept->recipient)->toBe('other@kraite.test')
        ->and($kept->message_id)->toBe('message-'.$other->id)
        ->and($kept->content_dump)->toBe('Hello other@kraite.test');
});

it('locks the payments before the user, in the order a gateway message locks them', function (): void {
    $user = User::factory()->create();
    DB::table('payments')->insert(['user_id' => $user->id, 'order_id' => 'order-a', 'price_amount' => 50]);

    $reads = [];
    DB::listen(function ($query) use (&$reads): void {
        if (preg_match('/^select .+? from "(users|payments)"/', $query->sql, $match) === 1) {
            $reads[] = $match[1];
        }
    });

    app(AccountDeletion::class)->delete($user);

    expect($reads[0] ?? null)->toBe('payments')
        ->and($reads)->toContain('users');
});
