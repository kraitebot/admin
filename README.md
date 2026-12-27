<p align="center">
  <img src="https://kraite.com/logo.png" alt="Kraite" width="200">
</p>

<h1 align="center">Kraite Admin</h1>

<p align="center">
  The administration panel for Kraite — monitor, configure, and control the trading system.
</p>

---

## About

One Laravel app that serves three surfaces:

- **Trader product** (admin host): dashboard, exchange accounts, positions, projections, billing and profile.
- **Sysadmin console** (admin host, `/system/*`): fleet overview, positions, engine, infrastructure, backtesting, settings and read-only SQL.
- **Mobile API** (api host, `/v1/*`): the trader's phone app, signed in with scoped tokens or passkeys.

It also receives the payment provider's webhook at `/webhooks/payments`. New traders register on the public website and arrive here through `/register-handoff/{token}`.

## Architecture

Shares the `kraite` database with the trading engine. Domain tables and seeders live in `kraitebot/core`; this repository only carries the framework tables (users, cache, jobs, passkeys). The interface is built from local Blade components with Tailwind, Alpine and Livewire navigation.

The hosts come from `ADMIN_DOMAIN` and `API_DOMAIN`; see `.env.example`. Legal links point to `config('kraite.website_url')`, derived from `APP_URL` when not set.

## Requirements

- PHP 8.4+
- Laravel 13
- Node.js (for the frontend build and script tests)
- MySQL access for the configured environment
- The path packages listed in `PROJECT.md`, checked out next to this repository

## Testing

- `composer test` runs the tests affected by your changes; `composer test:full` runs all of them.
- `npm run test:js` runs the page script tests.
- `npm run test:e2e` runs the Playwright browser flows against the `.env.testing` setup.

## Disclaimer

> **This software is provided for educational and informational purposes only.**
>
> Cryptocurrency trading involves substantial risk of financial loss. Algorithmic trading amplifies this risk through automated execution at speeds that prevent human intervention. Past performance does not guarantee future results.
>
> **By using, forking, or referencing this code, you acknowledge that:**
> - You may lose some or all of your invested capital
> - The authors accept no responsibility for financial losses
> - This software is not financial advice
> - You are solely responsible for your trading decisions
> - Bugs, network failures, exchange outages, or market conditions can cause unexpected losses
>
> **Do not trade with money you cannot afford to lose.**

## License

Proprietary. All rights reserved.
