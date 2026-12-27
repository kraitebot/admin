<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Kraite\Core\Models\Account;
use Kraite\Core\Models\Kraite;
use Kraite\Core\Models\MarketRegimeSnapshot;
use Kraite\Core\Support\MarketRegime\Bscs;
use Kraite\Core\Support\MarketRegime\BscsAccountContext;
use Kraite\Core\Support\MarketRegime\BscsState;

/**
 * The market-regime (BSCS) state as the dashboard presents it.
 *
 * @phpstan-type BscsPayload array{
 *     score: ?int,
 *     band: ?string,
 *     blocked: bool,
 *     pause_reason: ?string,
 *     paused: bool,
 *     openings_switch_enabled: bool,
 *     cooldown_active: bool,
 *     cooldown_remaining: ?string,
 *     cooldown_until: ?string,
 *     status: string,
 *     is_stale: bool,
 *     block_threshold: int,
 *     computed_at: ?string,
 *     computed_ago: ?string,
 *     next_compute_in: string,
 *     components: list<array{key: string, label: string, value: ?float, fired: bool}>,
 *     position_cap: array{long: array{effective: int, maximum: int}, short: array{effective: int, maximum: int}, ratio_percent: int}
 * }
 */
class RegimeBadge
{
    /**
     * Minutes until the next BSCS recompute, humanized. The ingestion app
     * schedules kraite:cron-compute-market-regime hourlyAt(50) — minute-of-
     * hour is timezone-proof, so the countdown needs no skew correction.
     */
    private function nextBscsComputeIn(): string
    {
        $minute = CarbonImmutable::now()->minute;
        $mins = $minute < 50 ? 50 - $minute : 110 - $minute;

        return $mins <= 1 ? 'about now' : "in {$mins}m";
    }

    /**
     * "Xh Ym" until a future DB timestamp (e.g. a cooldown expiry). Returns
     * null when the moment is already past. Mirror of humanAgo for the forward
     * direction; absolute syntax drops the "from now" suffix so callers can
     * phrase it ("resumes in …").
     */
    private function humanUntil(mixed $ts): ?string
    {
        if ($ts === null) {
            return null;
        }

        $at = CarbonImmutable::parse($ts);

        if (! $at->isFuture()) {
            return null;
        }

        return $at->diffForHumans([
            'short' => true,
            'parts' => 2,
            'syntax' => CarbonInterface::DIFF_ABSOLUTE,
        ]);
    }

    /**
     * Bounded BSCS contract for the first-party mobile dashboard.
     *
     * @return array{
     *     score: ?int,
     *     band: ?string,
     *     blocked: bool,
     *     status: string,
     *     is_stale: bool,
     *     block_threshold: int,
     *     computed_ago: ?string,
     *     next_compute_in: string,
     *     position_cap: array{long: array{effective: int, maximum: int}, short: array{effective: int, maximum: int}, ratio_percent: int},
     *     components: list<array{key: string, label: string, value: ?float, fired: bool}>,
     * }
     */
    public function mobileBscsBadge(Account $account): array
    {
        $bscs = $this->bscsBadge($account);

        return [
            'score' => $bscs['score'],
            'band' => $bscs['band'],
            'blocked' => $bscs['blocked'],
            // Pause surface — covers all three sources (fast shock breaker,
            // slow regime gate, error-storm monitor latch) so the phone can
            // say WHY opens are parked and until when. 'monitor' has no
            // until: it holds until an operator clears it.
            'paused' => $bscs['paused'],
            'pause_reason' => $bscs['pause_reason'],
            'cooldown_remaining' => $bscs['cooldown_remaining'],
            'cooldown_until' => $bscs['cooldown_until'],
            'status' => $bscs['status'],
            'is_stale' => $bscs['is_stale'],
            'block_threshold' => $bscs['block_threshold'],
            'computed_ago' => $bscs['computed_ago'],
            // Countdown to the next hourly score recompute, so the tile can
            // promise when the market will be reassessed instead of only
            // saying how old the current reading is.
            'next_compute_in' => $bscs['next_compute_in'],
            'position_cap' => $bscs['position_cap'],
            // Sub-signal breakdown — the phone renders it only when the
            // regime is off calm or opens are parked, but the payload always
            // carries it so the tile never has to fetch twice. Empty list
            // until the first compute lands.
            'components' => $bscs['components'],
        ];
    }

    /**
     * Compact BSCS payload for the user dashboard — score, band, posture,
     * and the account-specific position cap. Falls back to a calm-display
     * when no compute has landed yet.
     *
     * @return BscsPayload
     */
    public function bscsBadge(Account $account): array
    {
        $bscs = Bscs::forAccount($account);
        $index = $bscs->details();
        $score = $index->score();
        $band = $index->band()?->value;
        $blocked = $index->shouldBlockOpens();
        $cooldownUntil = $index->cooldownUntil();
        $pauseState = $this->bscsPauseState($index, $score, $blocked);
        $snapshot = $index->latestSnapshot();

        return $this->bscsPayload($bscs, $index, $score, $band, $blocked, $cooldownUntil, $pauseState, $snapshot);
    }

    /**
     * @param  array{pause_reason: ?string, paused: bool, openings_switch_enabled: bool}  $pauseState
     * @return BscsPayload
     */
    private function bscsPayload(
        BscsAccountContext $bscs,
        BscsState $index,
        ?int $score,
        ?string $band,
        bool $blocked,
        ?CarbonImmutable $cooldownUntil,
        array $pauseState,
        ?MarketRegimeSnapshot $snapshot,
    ): array {
        return [
            'score' => $score,
            'band' => $band,
            'blocked' => $blocked,
            'pause_reason' => $pauseState['pause_reason'],
            'paused' => $pauseState['paused'],
            'openings_switch_enabled' => $pauseState['openings_switch_enabled'],
            'cooldown_active' => $index->isCooldownActive(),
            'cooldown_remaining' => $this->humanUntil($cooldownUntil),
            'cooldown_until' => $cooldownUntil?->toIso8601String(),
            'status' => $this->bscsStatus($pauseState['paused'], $score, $band),
            'is_stale' => $index->isStale(),
            'block_threshold' => $index->blockThreshold(),
            'computed_at' => $snapshot?->computed_at ? CarbonImmutable::parse($snapshot->computed_at)->toIso8601String() : null,
            'computed_ago' => Format::humanAgo($snapshot?->computed_at),
            'next_compute_in' => $this->nextBscsComputeIn(),
            'components' => $this->bscsComponents($snapshot),
            'position_cap' => $bscs->positions()->max()->toArray(),
        ];
    }

    /** @return array{pause_reason: ?string, paused: bool, openings_switch_enabled: bool} */
    private function bscsPauseState(BscsState $index, ?int $score, bool $blocked): array
    {
        $kraite = Kraite::find(1);
        $openingsSwitchEnabled = (bool) ($kraite?->allow_opening_positions ?? true);
        $paused = $this->bscsIsPaused($blocked, $openingsSwitchEnabled);
        $pauseReason = $this->bscsPauseReason($index, $score, $blocked, $openingsSwitchEnabled, $kraite?->bscs_cooldown_source);

        return [
            'pause_reason' => $pauseReason,
            'paused' => $paused,
            'openings_switch_enabled' => $openingsSwitchEnabled,
        ];
    }

    private function bscsIsPaused(bool $blocked, bool $openingsSwitchEnabled): bool
    {
        return $blocked || ! $openingsSwitchEnabled;
    }

    /**
     * The engine records which detector armed the cooldown; the score is only
     * a guess for cooldowns that carry no source.
     */
    private function bscsPauseReason(BscsState $index, ?int $score, bool $blocked, bool $openingsSwitchEnabled, ?string $cooldownSource): ?string
    {
        if (! $openingsSwitchEnabled) {
            return 'monitor';
        }

        if (! $blocked) {
            return null;
        }

        return match ($cooldownSource) {
            Kraite::MARKET_SHOCK_COOLDOWN_SOURCE => 'shock',
            Kraite::BSCS_COOLDOWN_SOURCE => 'regime',
            default => $score !== null && $score >= $index->blockThreshold() ? 'regime' : 'shock',
        };
    }

    private function bscsStatus(bool $paused, ?int $score, ?string $band): string
    {
        return match (true) {
            $paused => 'New trades paused.',
            $score === null => 'Awaiting first compute…',
            $band === 'critical' => 'Market in critical regime.',
            $band === 'fragile' => 'New trades use smaller size.',
            $band === 'elevated' => 'Market moving more than usual.',
            default => 'Market normal.',
        };
    }

    /** @return list<array{key: string, label: string, value: ?float, fired: bool}> */
    private function bscsComponents(?MarketRegimeSnapshot $snapshot): array
    {
        if (! $snapshot) {
            return [];
        }

        $components = [];

        foreach ($this->bscsSignalMap() as $key => $label) {
            $value = $snapshot->{$key.'_value'};
            $components[] = [
                'key' => $key,
                'label' => $label,
                'value' => $value !== null ? round((float) $value, 2) : null,
                'fired' => (bool) $snapshot->{$key.'_fired'},
            ];
        }

        return $components;
    }

    /** @return array<string, string> */
    private function bscsSignalMap(): array
    {
        return [
            'vol_expansion' => 'Vol expansion',
            'range_blowout' => 'Range blowout',
            'corr_regime' => 'Correlation regime',
            'rejection_pct' => 'Rejection %',
            'fut_vol' => 'Futures vol',
        ];
    }
}
