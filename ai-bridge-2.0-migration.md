# ai-bridge 2.0 — what broke here, and how to fix it

Written 2026-10-05, when a change to a shared package for the Quanamo platform
broke two AI actions in Kraite's admin app.

## Status, 2026-12-26

Fixed in this app: both actions go through `App\Services\Ai\AdminChat`, which
uses `AiResolver::agent()` from ai-bridge 2.x. No change to the shared package
is needed. The sections below are the record of what broke; do not follow their
fix instructions.

**Before any future deploy**, the code, `composer.production.json` and
`composer.production.lock` must move in one release. The production manifest
and lock are retired and still pin ai-bridge 1.x (v1.4.3), which has no
`AiResolver::agent()`, so this code on that lock would fail on both actions.
Nothing is live today.

## What is broken

Two call sites use `BrunoCFalcao\AiBridge\Chat\ChatManager`, which no longer
exists:

- `app/Http/Controllers/System/EngineController.php` — `troubleshoot()` and
  `triageOccurrence()`; calls `$chat->send(messages: …, connection: 'step-triage')`
  to get a triage verdict for a failed step, then writes it to the failure row.
- `app/Http/Controllers/System/BacktrackingController.php` — `aiInsights()` and
  `sendAiInsights()`; same `send()` shape for backtest insights.

Both are resolved by container injection on the controller method, so the
failure is a container resolution error on those routes, not at boot. The rest
of the application is unaffected.

## Why it broke

`vendor/brunocfalcao/ai-bridge` here is a **symlink** to
`../packages/brunocfalcao/ai-bridge`, the single shared checkout that Admin,
Feedz and Me (Quanamo) also symlink. On 2026-10-05 that package was reduced
from 57 files to 5 and released as 2.0.0: the Prism-backed chat providers, the
knowledge/MCP server, the browser sidecar, the seven agent tools and the
conversation/API-config models were all removed, and `prism-php/prism` and
`laravel/mcp` left its dependency graph.

Nothing insulated this app from that. `composer.json` requires
`brunocfalcao/ai-bridge: @dev` and its path repository declares the version as
`dev-master`, so the lock tracks whatever the shared checkout happens to be on.
The moment that checkout moved, this app was running 2.0.0 code.

**Production is not affected.** This app is local-only — `APP_URL` is
`https://admin.kraite.test`, there is no `deploy.sh`, and it has no directory on
the development server. The breakage is confined to local development.

## What survived, and what replaced `send()`

Everything this app actually reads from the package still exists. It uses only
two config keys (`ai-bridge.resolver.connections.backtest`,
`…connections.step`) and `AiResolver` is untouched: named connections, the
failover chain, reasoning effort per connection and provider, and embedding
identity are the whole package now.

What is gone is the chat layer. 2.0.0 added `AiResolver::stream()` as the
replacement for `ChatManager::stream()` — same OpenAI-shaped message list in,
same `['type' => 'delta'|'done']` events out — because streaming was the only
thing Quanamo used. **There is no `send()` equivalent**, which is exactly what
these two call sites need.

### Recommended fix: add `AiResolver::send()` upstream

Mirror `stream()` in the package rather than inlining an agent call twice here.
It is roughly ten lines, it reuses the message-splitting that `stream()`
already has, and it serves every consumer instead of this one:

```php
public function send(array $messages, string|\BackedEnum $connection): string
{
    [$instructions, $history, $prompt] = $this->splitMessages($messages);

    return $this->agent($connection, instructions: $instructions, messages: $history)
        ->prompt($prompt, provider: $this->using($connection))
        ->text;
}
```

`splitMessages()` is already private in `AiResolver`: a leading `system` turn
becomes the agent's instructions, the last `user` turn becomes the prompt, and
everything else is carried as ad-hoc history. With that in place, the change
here is mechanical — swap the type hint from `ChatManager` to `AiResolver` and
the call from `$chat->send(messages: …, connection: …)` to
`$resolver->send($messages, $connection)`.

That is a change to a package three Quanamo applications share, so it needs its
own patch release (2.1.0, a compatible feature) through
`/do release-owned-package-tag`, and each consumer's lock refreshed. It does not
require redeploying Quanamo: nothing there calls `send()`.

### Alternative: inline it

If you would rather not touch the shared package, call the agent directly at
each site:

```php
$response = $resolver->agent('step-triage', instructions: $systemPrompt)
    ->prompt($userPrompt, provider: $resolver->using('step-triage'));

$verdict = trim($response->text);
```

This duplicates the message handling twice and diverges from how Quanamo calls
the same package. Prefer the upstream method.

## Also worth doing while you are in here

**Pin the dependency.** `@dev` with a `dev-master` path version means this app
silently inherits whatever anyone does to the shared checkout — that is the
root cause of this incident, not a side effect of it. Require `^2.0` and record
a real version in the path repository's `versions` option. If you want full
insulation, add `"symlink": false` so Composer copies the package instead of
linking the live directory.

**Do not re-publish the ai-bridge config.** `config/ai-bridge.php` here still
carries blocks the package no longer ships (`models`, `providers`, `chat`,
`knowledge`, `tools`, …). They keep working because a published config file
wins over the package default, and this app only reads two resolver keys from
it. Running `vendor:publish --tag=ai-bridge-config --force` would replace it
with the 2.0 resolver-only version. Trim it by hand if you want it tidy.

**Check the connection names.** The code asks for `step-triage` while the
config defines `backtest-insights` and a step triage entry; confirm each name
the code uses exists in `config/ai-bridge.php`, because an unknown connection
silently falls back to `resolver.default`.

## Traps in the new package

The three that look like candidates for simplification but are deliberate:

- Laravel AI keys its own failover list by provider name, so two models of one
  provider collapse into one entry and the primary is silently dropped. That is
  why the embedding chain is walked candidate-by-candidate inside `AiResolver`,
  and why a text chain reusing one provider with a different model throws
  instead of quietly replacing the primary.
- Laravel AI fakes agents by exact class, so `agent()` returns the plain
  `AnonymousAgent` when only that class is faked. That is what lets host test
  suites keep passing; keep it.
- A stored vector is only comparable within the model that produced it. Keep the
  producing `provider:model` with every vector and treat an off-model vector as
  missing rather than comparing across embedding spaces.

A longer version of this, written for a different consumer with a much larger
migration ahead of it, is at `~/Herd/friday.test/refactoring-guidelines.md`. It
covers the shared-checkout hazard, the Laravel AI 0.3 → 1.0 gap, and the
verification approach in more detail.

## Verification

Exercise both routes after the change — a container resolution error will not
show up in a unit test that never resolves the controller. Then run the app's
own suite (`composer test`, or `vendor/bin/pest --compact --fresh` if its
test-impact baseline is unavailable).
