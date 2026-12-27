# admin.kraite.test — Project Guidance

Shared project instructions for Codex and Claude.

## Purpose and boundaries

Kraite trader web product, sysadmin console, payment webhook, and mobile API. Host and role boundaries are defined in `routes/web.php`, `routes/console-web.php`, `routes/api.php`, and `bootstrap/app.php`.

## Documentation

Start at `../docs/kraite/README.md`, then read the relevant architecture, product, and feature documents. Verify their claims against this checkout.

## Working rules

- Address Bruno directly and use concise caveman full communication; code, commits, and PR descriptions remain professional language.
- Read relevant source, callers, configuration, tests, and scoped instructions before editing. Current code wins over unsupported documentation; planned and historical behavior must be labeled.
- Follow the closest working implementation. Keep changes within Bruno's requested product behavior; preserve unrelated dirty work and user data.
- Bruno owns product decisions. The agent owns technical choices. Ask about material product ambiguity, not class names or file placement.
- Never commit, push, deploy, send messages, or perform destructive operations unless the task authorizes them. Never expose credentials.
- Run the smallest relevant existing executable checks. Ordinary implementation defers new coverage to the release pass; authentication, privacy, billing, data integrity, concurrency, and production regressions require immediate coverage. Do not claim browser/device/provider acceptance without observing it.
- Resolve shared `do` workflows from `~/Herd/.dynamic-commands/` freshly. Read applicable global rules and project/nested instructions. Keep handoffs concise and outcome-first.

## Dependency contract

Manifest requirements: PHP `^8.4`, `laravel/framework` `^13.23.0`, `livewire/livewire` `^4.2`. Exact resolved versions come from `composer.lock`; runtime versions require a fresh check.

## PHP and Laravel conventions

- Laravel Boost's composed, version-specific guidelines live in `.ai/boost-guidelines.md`. `config/boost.php` keeps `boost:install` and `boost:update` from writing into the shared instruction pointers. Read that file before relying on a framework or package API.

- Verify installed package versions from Composer/Boost before choosing APIs. Use current documentation for those versions and activate relevant installed skills.
- Prefer project-aware Boost tools when available. Project rule files would live in `.ai/rules/` (none exist yet). Record durable rules only when Bruno asks.
- Follow sibling file structure, naming, types, casts, and observer patterns. Use explicit PHP types and curly braces; useful PHPDoc replaces redundant inline commentary. Do not create abstractions, dependencies, or base directories without a task reason.
- Reuse existing Blade/Livewire components and frontend conventions. Build assets after frontend changes. Livewire actions preserve the same validation and authorization boundaries as HTTP requests.
- Use the existing test runner and factory states; never convert or remove tests merely because a generic guideline names a different runner. Read the applicable testing skill before authoring coverage.
- Format changed PHP with the project's Pint workflow. Herd serves local Laravel sites; do not launch a second web server to verify a Herd-served app.
- Schema changes retain existing column attributes and relationships. Do not introduce cascading deletes. Preserve existing queue, notification, and shared-package ownership.

## Project constraints

- All domain migrations and seeders belong in `../packages/kraitebot/core/database/`, not this UI consumer. Preserve the shared application-key contract; never generate a fresh key for one host independently.
- The current shell is `resources/views/components/app-layout.blade.php`, with `x-rail`, local Blade components, and `resources/css/{tokens,shell,app}.css`. It does not wrap Hub UI. Use the actual local components and tokens; the old Hub UI component list is obsolete for this host.
- Preserve trader/sysadmin route separation and mobile token abilities. The shell selects its surface from `system.*` routes. Do not inject a second Livewire/Alpine instance into the existing Vite-managed shell.
- Trading changes can affect money. Use isolated tests; never place, cancel, or alter exchange orders as an incidental verification step.

## Code map

`routes/web.php`, `routes/api.php`, `routes/console.php`, `routes/console-web.php`, `bootstrap/app.php`, `bootstrap/providers.php`, `app/Services/`, `app/Http/Controllers/`, `resources/views/components/`, `tests/`, `scripts/`. Inspect these entrypoints and their actual callers for the area being changed.

Local Composer path dependencies: `../packages/kraitebot/core` (symlinked), `../packages/brunocfalcao/ai-bridge` (symlinked), `../packages/brunocfalcao/step-dispatcher` (symlinked), `../packages/brunocfalcao/laravel-helpers` (symlinked). `brunocfalcao/blade-feather-icons` is a normal Composer dependency, not a path package. Confirm each installation before relying on it. A symlinked package is a shared checkout: editing it changes every sibling application that symlinks the same directory, locally and on the server, so check the other consumers before changing one. `brunocfalcao/ai-bridge` is shared with the Quanamo applications and reached 2.0.0 on 2026-10-05, a breaking release that removed its chat engine, knowledge server, browser sidecar and agent tools. The two call sites it broke here now go through `app/Services/Ai/AdminChat.php`; `ai-bridge-2.0-migration.md` records what broke and why. Local only; this app is not deployed (nothing is live, confirmed 2026-12-26). `composer.production.json` and `composer.production.lock` are retired: no running site installs from them, and the production releases described in `CHANGELOG.md` are history. Before any future deploy, refresh both files first, because they still pin AI Bridge 1.x while the code here runs against 2.x.

## Verification

Available entrypoints: `composer test`, `composer test:full`, `composer quality:php`, `npm run build`. Choose the narrowest relevant check; a listed full-suite, build, install, or packaging command is not an instruction to run it for every edit. Inspect test environment and side effects first.

Orientation examples read: `app/Http/Controllers/Accounts/AccountController.php`, `tests/Feature/AccountEditGeneralInformationTest.php`. Re-read the closest example for the actual task rather than copying an unrelated one.

## Keep this file current

Please update `PROJECT.md` whenever project guidelines, architecture, workflows,
or verified constraints change. Correct documentation that is not supported by
current codebase evidence; codebase wins. Distinguish implemented behavior from
plans and historical records. Keep `AGENTS.md` and `CLAUDE.md` as thin pointers
to this shared file so Codex and Claude follow the same project guidance.
