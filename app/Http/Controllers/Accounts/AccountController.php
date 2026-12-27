<?php

declare(strict_types=1);

namespace App\Http\Controllers\Accounts;

use App\Http\Controllers\Controller;
use App\Http\Requests\AccountIdRequest;
use App\Http\Requests\Accounts\DisableTradingRequest;
use App\Http\Requests\Accounts\SaveCredentialsRequest;
use App\Http\Requests\Accounts\TestConnectivityRequest;
use App\Http\Requests\Accounts\UpdateAccountRequest;
use App\Support\Accounts\AccountConnectivityHealth;
use App\Support\Accounts\AccountCredentials;
use App\Support\Accounts\AccountTradingReadiness;
use App\Support\Accounts\ConnectivityDrafts;
use App\Support\Accounts\ConnectivityPayload;
use App\Support\Accounts\ConnectivitySaveMessage;
use App\Support\Accounts\ExchangeQuoteLookup;
use App\Support\Accounts\TestedCredentialsApplier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Kraite\Core\Jobs\Lifecycles\Account\TestExchangeConnectivityStep;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\Server;
use Kraite\Core\Support\Connectivity\AccountServerConnectivityService;
use StepDispatcher\Models\Step;

final class AccountController extends Controller
{
    /**
     * Editable column allowlist. Mirrors the validation rules in
     * UpdateAccountRequest — the controller never accepts arbitrary input
     * straight off the request, so adding a new column means updating
     * BOTH this list and the FormRequest rules.
     *
     * @var array<int, string>
     */
    private const EDITABLE_FIELDS = [
        'name', 'portfolio_quote', 'trading_quote',
        'can_trade',
        'profit_percentage', 'stop_market_initial_percentage',
        'total_positions_long', 'total_positions_short',
        'position_leverage_long', 'position_leverage_short',
        'margin_percentage_long', 'margin_percentage_short',
    ];

    public function __construct(private readonly AccountConnectivityHealth $health) {}

    public function edit(AccountServerConnectivityService $connectivity): View
    {
        $accountModels = $this->editableAccountModels();
        $connectivityServerModels = $connectivity->apiConnectivityServers();
        $activeConnectivityBans = $this->health->activeBans($accountModels);

        return view('accounts.edit', [
            'accounts' => $this->accountEditRows($accountModels, $activeConnectivityBans, $connectivityServerModels),
            'connectivityServers' => $this->connectivityServerRows($connectivityServerModels),
        ]);
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @param  Collection<int, \Kraite\Core\Models\ForbiddenHostname>  $activeBans
     * @param  Collection<int, Server>  $servers
     * @return array<int, array<string, mixed>>
     */
    private function accountEditRows(Collection $accounts, Collection $activeBans, Collection $servers): array
    {
        return $accounts
            ->map(fn (Account $account): array => $this->editRow($account, $this->health->for($account, $activeBans, $servers)))
            ->all();
    }

    /**
     * @param  array{kind: string, label: string, blocked_servers: int, total_servers: int}  $connectivityHealth
     * @return array<string, mixed>
     */
    private function editRow(Account $account, array $connectivityHealth): array
    {
        return $this->serialize($account, $connectivityHealth) + [
            'resumes_trading_on_success' => AccountTradingReadiness::successfulTestResumesTrading($account),
        ];
    }

    /**
     * @param  Collection<int, Server>  $servers
     * @return array<int, array{id: int, hostname: string, ip_address: string|null}>
     */
    private function connectivityServerRows(Collection $servers): array
    {
        return $servers
            ->map(static fn (Server $server): array => [
                'id' => $server->id,
                'hostname' => $server->hostname,
                'ip_address' => $server->ip_address,
            ])
            ->values()
            ->all();
    }

    public function mobileData(AccountServerConnectivityService $connectivity): JsonResponse
    {
        $accountModels = $this->editableAccountModels();
        $connectivityServerModels = $connectivity->apiConnectivityServers();
        $activeConnectivityBans = $this->health->activeBans($accountModels);

        return response()->json([
            'data' => [
                'accounts' => $this->mobileAccountRows($accountModels, $activeConnectivityBans, $connectivityServerModels),
                'options' => $this->mobileOptions(),
            ],
        ]);
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @param  Collection<int, \Kraite\Core\Models\ForbiddenHostname>  $activeBans
     * @param  Collection<int, Server>  $servers
     * @return Collection<int, array<string, mixed>>
     */
    private function mobileAccountRows(Collection $accounts, Collection $activeBans, Collection $servers): Collection
    {
        return $accounts
            ->map(fn (Account $account): array => $this->mobileAccountPayload(
                $this->serialize($account, $this->health->for($account, $activeBans, $servers)),
            ))
            ->values();
    }

    /** @return array<string, array<int, int|string>> */
    private function mobileOptions(): array
    {
        return [
            'profit_percentage' => UpdateAccountRequest::PROFIT_PERCENTAGES,
            'stop_market_initial_percentage' => UpdateAccountRequest::STOP_MARKET_PERCENTAGES,
            'total_positions' => UpdateAccountRequest::POSITION_COUNTS,
            'position_leverage' => UpdateAccountRequest::POSITION_LEVERAGES,
            'margin_percentage' => UpdateAccountRequest::MARGIN_PERCENTAGES,
        ];
    }

    /**
     * Quote assets the trader holds on the account's exchange. Feeds the
     * Portfolio / Trading quote pickers. A lookup that fails answers with an
     * empty list marked unavailable, and is not remembered.
     */
    public function quotes(AccountIdRequest $request, ExchangeQuoteLookup $quotes): JsonResponse
    {
        $account = $this->accountForCurrentUser((int) $request->input('account_id'));
        $assets = $quotes->assets($account);

        return response()->json([
            'account_id' => $account->id,
            'assets' => $assets ?? [],
        ] + ($assets === null ? ['unavailable' => true] : []));
    }

    public function update(UpdateAccountRequest $request, AccountServerConnectivityService $connectivity): JsonResponse|RedirectResponse
    {
        [$account, $subscriptionActive] = DB::transaction(function () use ($request, $connectivity): array {
            // Two saves (or a save racing a stop) must not both decide from the
            // same stale row, so the owner and the account are locked first.
            $request->user()->newQuery()->whereKey(Auth::id())->lockForUpdate()->first();
            $account = $this->accountForUpdate($request);
            $subscriptionActive = $this->subscriptionActive($account);
            $account->update($this->accountUpdateData($request, $account, $subscriptionActive, $connectivity));

            return [$account, $subscriptionActive];
        });

        return $request->expectsJson()
            ? $this->accountUpdateResponse($account, $subscriptionActive)
            : back()->with('status', 'Account updated.')->with('updated_account_id', $account->id);
    }

    private function accountForUpdate(UpdateAccountRequest $request): Account
    {
        return Account::with(['apiSystem', 'user.subscription'])
            ->withCount([
                'positions as open_positions_count' => static fn (Builder $query): Builder => $query->opened(),
            ])
            ->where('id', $request->input('account_id'))
            ->where('user_id', Auth::id())
            ->lockForUpdate()
            ->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function accountUpdateData(UpdateAccountRequest $request, Account $account, bool $subscriptionActive, AccountServerConnectivityService $connectivity): array
    {
        $data = $request->only(self::EDITABLE_FIELDS);
        if (($data['can_trade'] ?? false) && ! $subscriptionActive) {
            throw ValidationException::withMessages([
                'can_trade' => 'Trading cannot be enabled while the subscription is inactive.',
            ]);
        }

        $this->rejectLockedQuoteChanges($account, $data);

        if (array_key_exists('can_trade', $data) && ! $account->can_trade && $data['can_trade']) {
            if ($account->disabled_reason !== null) {
                $data['can_trade'] = false;
            } else {
                $this->rejectUnreadyTrading($account, $connectivity);
            }
        }

        return $data;
    }

    private function rejectUnreadyTrading(Account $account, AccountServerConnectivityService $connectivity): void
    {
        $bans = $this->health->activeBans(collect([$account]));
        $health = $this->health->for($account, $bans, $connectivity->apiConnectivityServers());

        if (! AccountTradingReadiness::canEnable($this->serialize($account, $health))) {
            throw ValidationException::withMessages([
                'can_trade' => 'Trading cannot be enabled until this account is active, has API keys and passes a connectivity test.',
            ]);
        }
    }

    private function accountUpdateResponse(Account $account, bool $subscriptionActive): JsonResponse
    {
        return response()->json([
            'message' => 'Account updated.',
            'account' => [
                'id' => $account->id,
                'can_trade' => (bool) $account->can_trade,
                'portfolio_quote' => $account->portfolio_quote,
                'trading_quote' => $account->trading_quote,
                'subscription_active' => $subscriptionActive,
                'open_positions_count' => (int) $account->open_positions_count,
            ],
        ]);
    }

    public function disableTrading(DisableTradingRequest $request): JsonResponse
    {
        $account = DB::transaction(function () use ($request): Account {
            $account = $this->accountForCurrentUser($request->accountId(), lock: true);
            $account->can_trade = false;
            // The trader's own stop outlasts a later successful test.
            if ($account->disabled_reason === AccountTradingReadiness::FAILED_TEST_STOPPED_TRADING) {
                $account->disabled_reason = AccountTradingReadiness::FAILED_TEST_TRADING_ALREADY_OFF;
            }
            $account->save();

            return $account;
        });

        return response()->json([
            'message' => 'Trading disabled for this account.',
            'account' => [
                'id' => $account->id,
                'can_trade' => (bool) $account->can_trade,
            ],
        ]);
    }

    public function saveCredentials(SaveCredentialsRequest $request, AccountServerConnectivityService $connectivity, TestedCredentialsApplier $applier): JsonResponse
    {
        $account = $this->accountForCurrentUser($request->accountId());
        $credentials = $request->credentials(AccountCredentials::exchangeOf($account), false);
        $blockUuid = (string) $request->validated('tested_block_uuid');
        $draft = $this->draftForBlock($blockUuid);

        if ($draft === null || ! ConnectivityDrafts::isDraftFor($draft, $account)) {
            return response()->json([
                'message' => 'Run a connection test before saving these API keys.',
            ], 422);
        }

        $replacing = AccountCredentials::hasInput($credentials);
        if ($replacing) {
            $credentials = $request->credentials(AccountCredentials::exchangeOf($account), true);
        }

        $payload = ConnectivityPayload::forBrowser($connectivity->status($blockUuid));
        if (! $payload['is_complete']) {
            return response()->json([
                'message' => 'Wait for the connection test to finish before saving these API keys.',
            ], 422);
        }

        $applier->apply($account->id, $draft->id, $replacing ? $credentials : [], $payload['all_connected']);

        return $this->savedCredentialsResponse($account, $connectivity, ! $replacing, $payload['all_connected']);
    }

    private function savedCredentialsResponse(Account $account, AccountServerConnectivityService $connectivity, bool $usesSavedCredentials, bool $allConnected): JsonResponse
    {
        $account->refresh()->load(['apiSystem', 'user.subscription']);
        $account->loadCount([
            'positions as open_positions_count' => static fn (Builder $query): Builder => $query->opened(),
        ]);
        $connectivityServers = $connectivity->apiConnectivityServers();
        $activeConnectivityBans = $this->health->activeBans(collect([$account]));

        return response()->json([
            'message' => ConnectivitySaveMessage::for($account, $usesSavedCredentials, $allConnected, $this->subscriptionActive($account)),
            'account' => $this->editRow(
                $account,
                $this->health->for($account, $activeConnectivityBans, $connectivityServers),
            ),
        ]);
    }

    public function testConnectivity(TestConnectivityRequest $request, AccountServerConnectivityService $connectivity): JsonResponse
    {
        $account = $this->accountForCurrentUser($request->accountId());
        $exchange = AccountCredentials::exchangeOf($account);
        $credentials = $request->credentials($exchange, false);
        $credentialsMode = 'replacement';

        if (! AccountCredentials::hasInput($credentials)) {
            if (! AccountCredentials::isComplete($account)) {
                return response()->json([
                    'message' => 'Enter API credentials before testing this account.',
                ], 422);
            }
            $credentials = AccountCredentials::stored($account);
            $credentialsMode = 'saved';
        } else {
            $credentials = $request->credentials($exchange, true);
        }

        $draft = ConnectivityDrafts::create($account, $credentials);

        return response()->json(array_merge(
            ConnectivityPayload::forBrowser($connectivity->start($draft)),
            ['credentials_mode' => $credentialsMode],
        ));
    }

    public function connectivityStatus(string $blockUuid, AccountServerConnectivityService $connectivity): JsonResponse
    {
        $this->accountForBlock($blockUuid);

        return response()->json(ConnectivityPayload::forBrowser($connectivity->status($blockUuid)));
    }

    /**
     * Flatten an Account into the shape the edit form expects — identity
     * fields the dropdown uses + every editable column in EDITABLE_FIELDS.
     *
     * @param  array{kind: string, label: string, blocked_servers: int, total_servers: int}  $connectivityHealth
     * @return array<string, mixed>
     */
    private function serialize(Account $account, array $connectivityHealth): array
    {
        $base = [
            'id' => $account->id,
            'exchange' => $account->apiSystem?->name ?? 'Unknown',
            'exchange_canonical' => $account->apiSystem?->canonical,
            'owner' => $account->user?->name ?? 'Unknown',
            'is_active' => (bool) $account->is_active,
            'disabled_reason' => $account->disabled_reason,
            'disabled_at' => $account->disabled_at ? (string) $account->disabled_at : null,
            'has_credentials' => AccountCredentials::isComplete($account),
            'requires_passphrase' => AccountCredentials::needsPassphrase(AccountCredentials::exchangeOf($account)),
            'connectivity_health' => $connectivityHealth,
            'subscription_active' => $this->subscriptionActive($account),
            'open_positions_count' => (int) ($account->open_positions_count ?? 0),
        ];

        foreach (self::EDITABLE_FIELDS as $field) {
            $base[$field] = $account->{$field};
        }

        return $base;
    }

    /**
     * Mobile shape for one account. Normalises the shared serializer's raw
     * column values into the exact types and precisions the app binds to,
     * and pre-computes the lock / eligibility flags so the app never has to
     * re-derive trading rules on its own.
     *
     * @param  array<string, mixed>  $serialized
     * @return array<string, mixed>
     */
    private function mobileAccountPayload(array $serialized): array
    {
        $serialized['portfolio_quote'] = $serialized['portfolio_quote'] ?: 'USDT';
        $serialized['trading_quote'] = $serialized['trading_quote'] ?: 'USDT';
        $serialized['profit_percentage'] = number_format((float) $serialized['profit_percentage'], 3, '.', '');
        $serialized['stop_market_initial_percentage'] = number_format((float) $serialized['stop_market_initial_percentage'], 2, '.', '');
        $serialized['margin_percentage_long'] = number_format((float) $serialized['margin_percentage_long'], 2, '.', '');
        $serialized['margin_percentage_short'] = number_format((float) $serialized['margin_percentage_short'], 2, '.', '');
        $serialized['total_positions_long'] = (int) $serialized['total_positions_long'];
        $serialized['total_positions_short'] = (int) $serialized['total_positions_short'];
        $serialized['position_leverage_long'] = (int) $serialized['position_leverage_long'];
        $serialized['position_leverage_short'] = (int) $serialized['position_leverage_short'];
        $serialized['is_trading'] = (bool) $serialized['can_trade'];
        $serialized['configuration_locked'] = ! $serialized['has_credentials'];
        $serialized['quotes_locked'] = $this->quotesLocked($serialized);
        $serialized['can_enable_trading'] = AccountTradingReadiness::canEnable($serialized);

        return $serialized;
    }

    /** @param array<string, mixed> $serialized */
    private function quotesLocked(array $serialized): bool
    {
        return $serialized['open_positions_count'] > 0 || $serialized['can_trade'];
    }

    /**
     * Accounts the caller may edit, minus the throwaway connectivity drafts.
     *
     * @return Collection<int, Account>
     */
    private function editableAccountModels(): Collection
    {
        return Account::with(['apiSystem', 'user.subscription'])
            ->withCount([
                'positions as open_positions_count' => static fn (Builder $query): Builder => $query->opened(),
            ])
            ->tap(ConnectivityDrafts::exclude(...))
            ->where('user_id', Auth::id())
            ->orderBy('user_id')
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function rejectLockedQuoteChanges(Account $account, array $data): void
    {
        $errors = [];
        $hasOpenPositions = (int) $account->open_positions_count > 0;
        $tradingWillBeEnabled = (bool) ($data['can_trade'] ?? $account->can_trade);

        foreach ([
            'portfolio_quote' => ['Portfolio quote', $account->portfolio_quote],
            'trading_quote' => ['Trading quote', $account->trading_quote],
        ] as $field => [$label, $currentQuote]) {
            if (($data[$field] ?? $currentQuote) === $currentQuote) {
                continue;
            }

            $error = $this->quoteChangeError($label, $hasOpenPositions, $tradingWillBeEnabled);
            if ($error !== null) {
                $errors[$field] = $error;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function quoteChangeError(string $label, bool $hasOpenPositions, bool $tradingWillBeEnabled): ?string
    {
        if ($hasOpenPositions) {
            return "{$label} cannot change while this account has open positions.";
        }

        return $tradingWillBeEnabled ? "{$label} cannot change while account trading is enabled." : null;
    }

    private function subscriptionActive(Account $account): bool
    {
        return $account->user?->billing()->subscription()->isActive() ?? false;
    }

    private function accountForCurrentUser(int $accountId, bool $lock = false): Account
    {
        return Account::with(['apiSystem', 'user'])
            ->where('id', $accountId)
            ->where('user_id', Auth::id())
            ->when($lock, static fn (Builder $query): Builder => $query->lockForUpdate())
            ->firstOrFail();
    }

    private function accountForBlock(string $blockUuid): Account
    {
        return $this->accountForCurrentUser($this->testedAccountId($blockUuid));
    }

    /** Null when a newer test has already replaced the draft this run used. */
    private function draftForBlock(string $blockUuid): ?Account
    {
        $accountId = $this->testedAccountId($blockUuid);

        return Account::query()->whereKey($accountId)->exists() ? $this->accountForCurrentUser($accountId) : null;
    }

    private function testedAccountId(string $blockUuid): int
    {
        $step = Step::query()
            ->where('block_uuid', $blockUuid)
            ->where('class', TestExchangeConnectivityStep::class)
            ->first();

        if (! $step instanceof Step || $step->relatable_id === null) {
            throw (new ModelNotFoundException)->setModel(Step::class, [$blockUuid]);
        }

        return (int) $step->relatable_id;
    }
}
