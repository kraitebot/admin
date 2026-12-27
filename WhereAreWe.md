# WhereAreWe — 2026-08-04 (Laravel-owned operational monitoring)

## Date

2026-08-04

## This release

- **The fleet overview reads the application heartbeat:** admin no longer
  schedules or re-seeds a hidden self-rescheduling metrics loop.
- **Monitoring ownership is explicit:** ingestion owns the heartbeat and
  operational snapshot cadence; admin remains a read-only dashboard consumer
  over the shared Redis metrics connection.

## Current state (2026-12-26)

- Nothing is live: there is no production site. See `PROJECT.md`.
- Released history is in `CHANGELOG.md`, latest released entry 0.56.0 (2026-09-28); 0.57.0 is not released.
- Work on the `quality-gate-1` branch fixes scan findings; none of it is released.

## Open items

- **Terms & Conditions**: still a product and legal draft; needs qualified legal
  review before public launch.
