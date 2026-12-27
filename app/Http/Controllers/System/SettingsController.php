<?php

declare(strict_types=1);

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Http\Requests\System\UpdateSettingsRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Kraite\Core\Models\Kraite;
use Kraite\Core\Models\ModelLog;
use Kraite\Core\Support\MarketRegime\Bscs;

final class SettingsController extends Controller
{
    /**
     * @var list<string>
     */
    private const EDITABLE_SETTINGS = [
        'allow_opening_positions',
        'can_trade',
        'notifications_enabled',
        'td_correlation_type',
        'corr_enabled',
        'elast_enabled',
        'trail_retention_hours',
        'bscs_freshness_max_seconds',
        'bscs_cooldown_hours',
    ];

    /** Names used in the change history and in the outdated-page message. */
    private const SETTING_LABELS = [
        'allow_opening_positions' => 'Allow opening positions',
        'can_trade' => 'Master trading',
        'notifications_enabled' => 'Notification delivery',
        'td_correlation_type' => 'Correlation series',
        'corr_enabled' => 'Correlation computation',
        'elast_enabled' => 'Elasticity computation',
        'trail_retention_hours' => 'Position-trail retention',
        'bscs_freshness_max_seconds' => 'Freshness window',
        'bscs_cooldown_hours' => 'Cooldown window',
    ];

    public function index(): View
    {
        $engine = Kraite::findOrFail(1);
        $bscs = Bscs::current();
        $bscsBlocksOpens = $bscs->shouldBlockOpens();
        $canTrade = Kraite::canTrade();

        return view('system.settings', [
            'engine' => $engine,
            'masterEnabled' => $canTrade,
            'defaults' => $this->configuredDefaults(),
            'loadedSettings' => json_encode($this->settingsSnapshot($engine), JSON_THROW_ON_ERROR),
            'bscsBlocksOpens' => $bscsBlocksOpens,
            'newOpensAllowed' => $canTrade
                && (bool) $engine->allow_opening_positions
                && ! $bscsBlocksOpens,
            'history' => ModelLog::query()
                ->where('loggable_type', Kraite::class)
                ->where('loggable_id', $engine->getKey())
                ->where('event_type', 'runtime_settings_updated')
                ->latest('id')
                ->limit(5)
                ->get()
                ->map(fn (ModelLog $entry): array => [
                    'actor' => data_get($entry->metadata, 'actor_name') ?: 'Administrator',
                    'age' => $entry->created_at?->diffForHumans(),
                    'changes' => $this->describeChanges(
                        (array) (data_get($entry->metadata, 'before') ?? []),
                        (array) (data_get($entry->metadata, 'after') ?? []),
                    ),
                ]),
        ]);
    }

    public function update(UpdateSettingsRequest $request): RedirectResponse
    {
        /** @var list<string> $outdated */
        $outdated = DB::transaction(fn (): array => $this->persistSettings($request));

        if ($outdated !== []) {
            // No old input: the form must come back showing what is stored now.
            return redirect()
                ->route('system.settings')
                ->withErrors(['loaded_settings' => 'This page was out of date: '.implode(', ', $outdated).' changed after you opened it. Nothing was saved. Check the current values and save again.']);
        }

        return redirect()
            ->route('system.settings')
            ->with('status', 'Runtime settings saved.');
    }

    /**
     * What a blank setting inherits. Read from configuration, never through
     * the Kraite getters, which answer with the stored value first.
     *
     * @return array<string, bool|int|string>
     */
    private function configuredDefaults(): array
    {
        return [
            'notifications_enabled' => (bool) config('kraite.notifications_enabled', true),
            'td_correlation_type' => (string) config('kraite.token_discovery.correlation_type', 'rolling'),
            'corr_enabled' => (bool) config('kraite.correlation.enabled', true),
            'elast_enabled' => (bool) config('kraite.elasticity.enabled', true),
            'trail_retention_hours' => (int) config('kraite.positions.trail_retention_hours', 0),
            'bscs_cooldown_hours' => (int) (config('kraite.market_regime.cooldown.hours') ?? 12),
        ];
    }

    /**
     * Saves unless the page was loaded before another change to any of these
     * settings; then nothing is written and the changed settings are named.
     *
     * @return list<string>
     */
    private function persistSettings(UpdateSettingsRequest $request): array
    {
        $engine = Kraite::query()->lockForUpdate()->findOrFail(1);
        $before = $this->settingsSnapshot($engine);
        $loaded = json_decode((string) $request->validated('loaded_settings'), true);
        $outdated = [];

        foreach ($before as $setting => $value) {
            if (! is_array($loaded) || ! array_key_exists($setting, $loaded) || $loaded[$setting] !== $value) {
                $outdated[] = self::SETTING_LABELS[$setting];
            }
        }

        if ($outdated !== []) {
            return $outdated;
        }

        $engine->forceFill($request->safe()->except('loaded_settings'));
        $after = $this->settingsSnapshot($engine);

        if ($before === $after) {
            return [];
        }

        $engine->save();
        $engine->modelLog(
            eventType: 'runtime_settings_updated',
            metadata: [
                'actor_id' => $request->user()?->getAuthIdentifier(),
                'actor_name' => $request->user()?->name,
                'before' => $before,
                'after' => $after,
            ],
            relatable: $request->user(),
            message: 'Runtime settings updated from the sysadmin console.',
        );

        return [];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<string>
     */
    private function describeChanges(array $before, array $after): array
    {
        $changes = [];

        foreach (self::SETTING_LABELS as $setting => $label) {
            $old = $this->normalised($setting, $before[$setting] ?? null);
            $new = $this->normalised($setting, $after[$setting] ?? null);

            if ($old !== $new) {
                $changes[] = $label.': '.$this->describeValue($setting, $old).' → '.$this->describeValue($setting, $new);
            }
        }

        return $changes;
    }

    private function describeValue(string $setting, mixed $value): string
    {
        return match (true) {
            $value === null => 'default',
            is_bool($value) => $value ? 'on' : 'off',
            $setting === 'bscs_freshness_max_seconds' => $value.' s',
            $setting === 'bscs_cooldown_hours', $setting === 'trail_retention_hours' => $value.' h',
            default => (string) $value,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function settingsSnapshot(Kraite $engine): array
    {
        return collect(self::EDITABLE_SETTINGS)
            ->mapWithKeys(fn (string $setting): array => [$setting => $this->normalised($setting, $engine->getAttribute($setting))])
            ->all();
    }

    /** Whole-number columns come back as text on some drivers; compare them as numbers. */
    private function normalised(string $setting, mixed $value): mixed
    {
        $numeric = ['trail_retention_hours', 'bscs_freshness_max_seconds', 'bscs_cooldown_hours'];

        return $value !== null && in_array($setting, $numeric, true) ? (int) $value : $value;
    }
}
