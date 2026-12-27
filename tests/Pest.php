<?php

use Tests\Support\CoreSchema;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->in('Feature');

pest()->tia()
    ->always()
    ->locally()
    ->filtered();

/*
|--------------------------------------------------------------------------
| Engine tables
|--------------------------------------------------------------------------
|
| Named groups of the tables the engine owns. CoreSchema builds them from the
| real migrations; no test writes its own copy.
|
*/

/** Everything the billing screens read and write. */
function prepareCoreBillingSchema(): void
{
    CoreSchema::create('subscriptions', 'api_systems', 'accounts', 'wallet_transactions', 'payments', 'payment_receipts', 'top_up_coins');
}

/** Everything account deletion reads or cleans. */
function prepareAccountDeletionSchema(): void
{
    prepareCoreBillingSchema();

    foreach (['positions', 'notification_logs'] as $table) {
        if (! Schema::hasTable($table)) {
            CoreSchema::create($table);
        }
    }
}
