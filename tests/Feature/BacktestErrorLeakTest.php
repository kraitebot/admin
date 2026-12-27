<?php

declare(strict_types=1);

use App\Http\Controllers\System\BacktrackingController;
use App\Http\Requests\System\Backtesting\ToggleApprovalRequest;
use App\Services\Backtesting\BacktestApprovalService;
use App\Support\SafeErrorMessage;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Validator;

it('keeps a message written for the operator', function (): void {
    expect(SafeErrorMessage::from(new RuntimeException('This token has no stored limit gap.')))
        ->toBe('This token has no stored limit gap.');
});

it('hides SQL, class names and server paths', function (Throwable $error, string $hidden): void {
    $message = SafeErrorMessage::from($error);

    expect($message)->not->toContain($hidden)->not->toBe('');
})->with([
    'database' => [fn () => new QueryException('mysql', 'select * from accounts', [], new PDOException('SQLSTATE[42S02]')), 'accounts'],
    'missing record' => [fn () => (new ModelNotFoundException)->setModel('Kraite\\Core\\Models\\ExchangeSymbol', [9]), 'Kraite'],
    'programming error' => [fn () => new TypeError('App\\Services\\Thing::run(): Argument #1 must be of type int'), 'App\\'],
    'linux path' => [fn () => new RuntimeException('Cannot open /home/app/storage/app/backtest-vision-tmp/x.zip for reading'), '/home/app'],
    'windows path' => [fn () => new RuntimeException('Cannot open D:\\Projects\\admin\\storage\\x.zip'), 'Projects'],
    'signed address' => [fn () => new RuntimeException('GET https://api.test/k?signature=DUMMY failed'), 'DUMMY'],
]);

it('answers a failed approval without SQL or class names', function (): void {
    // No core tables here, so the decision fails on its first query.
    $request = new ToggleApprovalRequest;
    $request->setValidator(Validator::make(
        ['exchange_symbol_id' => 999, 'approve' => false],
        ['exchange_symbol_id' => 'integer', 'approve' => 'boolean'],
    ));

    $response = app(BacktrackingController::class)->toggleApproval($request, app(BacktestApprovalService::class));

    expect($response->getStatusCode())->toBe(500)
        ->and($response->getData(true))->toBe(['ok' => false, 'error' => 'The database could not complete the request. The details are in the application log.']);
});
