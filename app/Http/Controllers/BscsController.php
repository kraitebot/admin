<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;
use Kraite\Core\Models\MarketRegimeSnapshot;
use Kraite\Core\Support\MarketRegime\Bscs;

/**
 * BSCS — Black Swan Composite Score feature page.
 *
 * Educational + live-state surface for the regime detector. Shows the
 * current score, the 4 bands, all 5 sub-signals with plain-English
 * explanations, the 30-day score timeline, and the cooldown mechanics.
 * Pulls live state via BSCS; pulls history via
 * MarketRegimeSnapshot.
 */
final class BscsController extends Controller
{
    private const TIMELINE_HOURS = 24 * 30;

    public function index(): View
    {
        return view('bscs.index');
    }

    /**
     * The market-wide regime reading, for any signed-in trader. Fields are
     * listed one by one: the full state dump also carries fleet-wide open
     * position counts and margin at risk, which belong to other customers.
     */
    public function data(): JsonResponse
    {
        $state = Bscs::current();
        $snapshot = $state->latestSnapshot();

        return response()->json([
            'score' => $state->score(),
            'band' => $state->band()?->value,
            'synced_at' => $state->syncedAt()?->toIso8601String(),
            'age_seconds' => $state->ageSeconds(),
            'is_stale' => $state->isStale(),
            'should_block_opens' => $state->shouldBlockOpens(),
            'cooldown_active' => $state->isCooldownActive(),
            'cooldown_until' => $state->cooldownUntil()?->toIso8601String(),
            'block_threshold' => $state->blockThreshold(),
            'freshness_max_seconds' => $state->freshnessMaxSeconds(),
            'cooldown_threshold' => $state->cooldownThreshold(),
            'cooldown_hours' => $state->cooldownHours(),
            'staleness' => $state->staleness()->value,
            'sub_signals' => $snapshot === null ? null : $this->signals($snapshot),
            'timeline' => $this->timeline()->map(fn (MarketRegimeSnapshot $s): array => [
                't' => $s->computed_at?->toIso8601String(),
                'score' => (int) $s->bscs_score,
                'band' => $s->bscs_band,
                'signals' => $this->signals($s),
            ])->all(),
        ]);
    }

    /** @return array<string, array{value: mixed, fired: bool}> */
    private function signals(MarketRegimeSnapshot $snapshot): array
    {
        return [
            'vol_expansion' => ['value' => $snapshot->vol_expansion_value, 'fired' => (bool) $snapshot->vol_expansion_fired],
            'range_blowout' => ['value' => $snapshot->range_blowout_value, 'fired' => (bool) $snapshot->range_blowout_fired],
            'corr_regime' => ['value' => $snapshot->corr_regime_value, 'fired' => (bool) $snapshot->corr_regime_fired],
            'rejection_pct' => ['value' => $snapshot->rejection_pct_value, 'fired' => (bool) $snapshot->rejection_pct_fired],
            'fut_vol' => ['value' => $snapshot->fut_vol_value, 'fired' => (bool) $snapshot->fut_vol_fired],
        ];
    }

    /** @return Collection<int, MarketRegimeSnapshot> */
    private function timeline(): Collection
    {
        return MarketRegimeSnapshot::query()
            ->orderByDesc('computed_at')
            ->limit(self::TIMELINE_HOURS)
            ->get([
                'computed_at', 'bscs_score', 'bscs_band',
                'vol_expansion_value', 'vol_expansion_fired',
                'range_blowout_value', 'range_blowout_fired',
                'corr_regime_value', 'corr_regime_fired',
                'rejection_pct_value', 'rejection_pct_fired',
                'fut_vol_value', 'fut_vol_fired',
            ])
            ->reverse()
            ->values();
    }
}
