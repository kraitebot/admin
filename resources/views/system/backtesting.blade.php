
<x-app-layout active="backtesting" :title="'Kraite — Backtesting'">
    {{-- State and helpers live in resources/js/pages/backtesting.js --}}

    <div x-data="btConsole(@js($btConfig))">
        {{-- ===================== PAGE HEADER ===================== --}}
        <div class="flex items-end justify-between gap-5 pb-5 mb-6 border-b border-line max-[820px]:flex-col max-[820px]:items-start">
            <div>
                <div class="font-mono text-[11px] font-medium tracking-[0.12em] uppercase text-fg-3 mb-2 flex items-center gap-2">
                    <x-feathericon-bar-chart-2 class="w-[13px] h-[13px]" stroke-width="1.75"/>SYSADMIN
                </div>
                <h1 class="font-sans font-bold text-[28px] tracking-[-0.02em] text-fg-1 leading-[1.1] max-[640px]:text-[24px]">Backtesting</h1>
                <div class="text-[13px] text-fg-3 mt-1.5">Pull history, run the martingale-ladder simulation, read the grade, and approve a token's config for the live engine.</div>
            </div>
        </div>

        <div class="grid grid-cols-[380px_1fr] gap-5 items-start max-[1080px]:grid-cols-1">
            {{-- ===================== LEFT RAIL ===================== --}}
            <div class="flex flex-col gap-4 lg:sticky lg:top-2 max-[1080px]:static">
                {{-- [A] selection — overflow-visible so the token dropdown can escape the card clip --}}
                <div class="card card--flat !overflow-visible relative z-20">
                    <x-ui.card-head icon="dollar-sign" title="Token" :accent="true"/>
                    <div class="p-4 flex flex-col gap-3">
                        {{-- token selector --}}
                        <div class="relative" x-on:click.outside="selOpen = false" x-on:keydown.escape="selOpen = false">
                            <button type="button" x-on:click="selOpen = !selOpen; if (selOpen) $nextTick(() => $refs.tokenSearch.focus())" :disabled="tokenLocked" :aria-expanded="selOpen"
                                    :title="tokenLocked ? 'Locked while the backtest is running' : ''"
                                    class="w-full flex items-center gap-2.5 h-[40px] px-3 bg-surface-2 border border-line rounded-control cursor-pointer hover:border-line-strong transition-colors duration-fast text-left disabled:opacity-45 disabled:cursor-not-allowed">
                                <template x-if="selected">
                                    <span class="flex items-center gap-2.5">
                                        <template x-if="selected.img">
                                            <img :src="selected.img" :alt="selected.token" x-on:error="selected.img = null" loading="lazy"
                                                 class="w-[22px] h-[22px] rounded-chip flex-shrink-0 object-contain"/>
                                        </template>
                                        <template x-if="!selected.img">
                                            <span class="flex items-center justify-center flex-shrink-0 rounded-chip font-mono font-bold leading-none"
                                                  :style="`width:22px;height:22px;font-size:9px;color:oklch(0.76 0.13 ${tokenHue(selected.token)});background:oklch(0.76 0.13 ${tokenHue(selected.token)} / 0.15);border:1px solid oklch(0.76 0.13 ${tokenHue(selected.token)} / 0.32)`"
                                                  x-text="selected.token.slice(0, 1)"></span>
                                        </template>
                                        <span class="font-mono font-bold text-[14px] text-fg-1" x-text="selected.token"></span>
                                        <span class="font-mono text-[12px] text-fg-mute" x-text="'· ' + selected.quote"></span>
                                        <span x-show="selected.rank" class="font-mono text-[9.5px] font-bold tabular-nums py-[2px] px-[6px] rounded-chip" style="color: var(--accent); background: color-mix(in srgb, var(--accent) 14%, transparent)" x-text="'#' + selected.rank"></span>
                                        <span x-show="selected.direction"
                                              class="font-mono text-[8.5px] font-bold tracking-[0.08em] uppercase py-[2px] px-1.5 rounded-chip flex-shrink-0"
                                              :style="selected.direction === 'LONG'
                                                  ? 'color: var(--pnl-up-fg); background: color-mix(in srgb, var(--pnl-up-fg) 13%, transparent)'
                                                  : 'color: var(--pnl-down-fg); background: color-mix(in srgb, var(--pnl-down-fg) 13%, transparent)'"
                                              x-text="selected.direction"></span>
                                    </span>
                                </template>
                                <span x-show="!selected" class="text-[13px] text-fg-mute">Select a token…</span>
                                <x-feathericon-chevron-down class="w-4 h-4 text-fg-mute ml-auto transition-transform" ::class="selOpen && 'rotate-180'" stroke-width="1.75"/>
                            </button>
                            <div x-show="selOpen" x-cloak x-transition
                                 class="absolute top-[calc(100%+6px)] left-0 right-0 z-50 bg-surface border border-line-strong rounded-control shadow-3 overflow-hidden animate-dd-in">
                                <div class="flex items-center gap-2 p-2 border-b border-line-soft bg-surface-2">
                                    <x-feathericon-search class="w-[15px] h-[15px] text-fg-mute" stroke-width="1.75"/>
                                    <input x-model="query" x-ref="tokenSearch" placeholder="Filter tokens…"
                                           class="flex-1 bg-transparent border-0 outline-none font-mono text-[12.5px] text-fg-1 placeholder:text-fg-faint"/>
                                </div>
                                <div class="max-h-[300px] overflow-y-auto">
                                    <template x-for="g in quoteGroups" :key="g.quote">
                                        <div>
                                            <div class="sticky top-0 px-3 py-1.5 bg-surface-2 border-b border-line-soft font-mono text-[9px] font-bold tracking-[0.12em] uppercase text-fg-faint" x-text="g.quote"></div>
                                            <template x-for="s in g.items" :key="s.id">
                                                <button type="button" x-on:click="selectToken(s)"
                                                        class="w-full flex items-center gap-2.5 px-3 py-2 text-left cursor-pointer border-b border-line-soft last:border-b-0 transition-colors duration-fast bg-transparent hover:bg-hover"
                                                        :class="selected && selected.id === s.id ? 'bg-hover' : ''">
                                                    <template x-if="s.img">
                                                        <img :src="s.img" :alt="s.token" x-on:error="s.img = null" loading="lazy"
                                                             class="w-6 h-6 rounded-chip flex-shrink-0 object-contain"/>
                                                    </template>
                                                    <template x-if="!s.img">
                                                        <span class="flex items-center justify-center flex-shrink-0 rounded-chip font-mono font-bold leading-none"
                                                              :style="`width:24px;height:24px;font-size:10px;color:oklch(0.76 0.13 ${tokenHue(s.token)});background:oklch(0.76 0.13 ${tokenHue(s.token)} / 0.15);border:1px solid oklch(0.76 0.13 ${tokenHue(s.token)} / 0.32)`"
                                                              x-text="s.token.slice(0, 1)"></span>
                                                    </template>
                                                    <span class="font-mono font-bold text-[13px] text-fg-1 w-[44px]" x-text="s.token"></span>
                                                    <span class="font-mono text-[11px] text-fg-mute" x-text="s.exchange"></span>
                                                    <span x-show="s.direction"
                                                          class="font-mono text-[8.5px] font-bold tracking-[0.08em] uppercase py-[2px] px-1.5 rounded-chip flex-shrink-0"
                                                          :style="s.direction === 'LONG'
                                                              ? 'color: var(--pnl-up-fg); background: color-mix(in srgb, var(--pnl-up-fg) 13%, transparent)'
                                                              : 'color: var(--pnl-down-fg); background: color-mix(in srgb, var(--pnl-down-fg) 13%, transparent)'"
                                                          x-text="s.direction"></span>
                                                    <span x-show="s.rank" class="font-mono text-[9.5px] tabular-nums text-fg-faint ml-auto" x-text="'#' + s.rank"></span>
                                                    <span x-show="s.status" class="w-[6px] h-[6px] rounded-chip flex-shrink-0" :class="!s.rank ? 'ml-auto' : ''" :style="`background: ${reviewMeta(s.status).color}`"></span>
                                                </button>
                                            </template>
                                        </div>
                                    </template>
                                    <div x-show="!filteredSymbols.length" class="px-3 py-4 text-center text-[12px] text-fg-mute">No tokens match “<span x-text="query"></span>”.</div>
                                </div>
                            </div>
                        </div>

                        {{-- token-universe filters — narrow the dropdown live --}}
                        <div class="flex flex-col gap-2 -mt-0.5">
                            @foreach ([
                                ['key' => 'top100', 'label' => 'Top 100', 'count' => 'countTop100'],
                                ['key' => 'approved', 'label' => 'Only approved', 'count' => 'countApproved'],
                                ['key' => 'notConcluded', 'label' => 'Not concluded', 'count' => 'countNotConcluded'],
                                ['key' => 'immediateTradeable', 'label' => 'Immediate Tradeable', 'count' => 'countImmediateTradeable'],
                            ] as $f)
                                {{-- Filters are locked with the selector while a run is in
                                     flight — a filter flip can auto-switch the selected token. --}}
                                <label class="flex items-center gap-2 cursor-pointer select-none group"
                                       :class="tokenLocked && 'opacity-45 pointer-events-none'">
                                    <span class="relative flex items-center justify-center w-[16px] h-[16px] rounded-[4px] border transition-colors duration-fast flex-shrink-0 has-[:focus-visible]:outline has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-[var(--accent)]"
                                          :style="filters.{{ $f['key'] }} ? 'background: var(--accent); border-color: var(--accent)' : 'background: var(--bg-elev-2); border-color: var(--border-strong)'">
                                        <input type="checkbox" x-model="filters.{{ $f['key'] }}" :disabled="tokenLocked" class="sr-only"/>
                                        <x-feathericon-check x-show="filters.{{ $f['key'] }}" x-cloak class="w-[11px] h-[11px]" style="color: var(--on-accent)" stroke-width="3"/>
                                    </span>
                                    <span class="text-[12px] font-medium text-fg-2 group-hover:text-fg-1 transition-colors whitespace-nowrap">{{ $f['label'] }}</span>
                                    <span class="font-mono text-[10px] tabular-nums text-fg-faint ml-auto" x-text="{{ $f['count'] }}"></span>
                                </label>
                            @endforeach
                        </div>

                        {{-- selected token header --}}
                        <template x-if="selected">
                            <div class="flex items-center gap-3 flex-wrap py-3 px-4 bg-surface-2 border border-line rounded-control">
                                <div class="flex items-baseline gap-1.5">
                                    <span class="font-mono font-bold text-[16px] text-fg-1" x-text="selected.token"></span>
                                    <span class="font-mono text-[12px] text-fg-mute" x-text="'/ ' + selected.quote"></span>
                                </div>
                                <span class="inline-flex items-center py-[4px] px-[10px] rounded-chip border font-mono text-[10px] font-bold tracking-[0.06em] uppercase whitespace-nowrap" style="color: var(--accent); border-color: color-mix(in srgb, var(--accent) 36%, transparent); background: color-mix(in srgb, var(--accent) 11%, transparent)" x-text="selected.exchange"></span>
                                <span x-show="selected.cat" class="font-mono text-[11px] text-fg-mute tracking-[0.02em]" x-text="selected.cat"></span>
                                <span class="ml-auto inline-flex items-center gap-[6px] py-[4px] px-[10px] rounded-chip border font-mono text-[10px] font-bold tracking-[0.06em] uppercase whitespace-nowrap"
                                      :style="`color: ${reviewMeta(status).color}; border-color: color-mix(in srgb, ${reviewMeta(status).color} 36%, transparent); background: color-mix(in srgb, ${reviewMeta(status).color} 11%, transparent)`">
                                    <span class="w-[6px] h-[6px] rounded-chip" :style="`background: ${reviewMeta(status).color}`"></span><span x-text="reviewMeta(status).label"></span>
                                </span>
                            </div>
                        </template>

                        {{-- timeframe --}}
                        <label class="flex flex-col gap-[6px]">
                            <span class="font-mono text-[10px] font-semibold tracking-[0.08em] uppercase text-fg-mute">Timeframe</span>
                            <div class="flex gap-1.5 flex-wrap">
                                <template x-for="t in timeframes" :key="t">
                                    <button type="button" x-on:click="selectTimeframe(t)" :disabled="!selected || tokenLocked"
                                            class="flex-1 min-w-[44px] h-[32px] rounded-control font-mono text-[11.5px] font-semibold border transition-colors duration-fast disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer"
                                            :style="tf === t ? 'color: var(--on-accent); background: var(--accent); border-color: transparent' : 'color: var(--fg-2); background: var(--bg-elev-2); border-color: var(--border)'"
                                            x-text="t"></button>
                                </template>
                            </div>
                        </label>
                    </div>
                </div>

                {{-- [B] config — collapsible, starts collapsed --}}
                <div class="card card--flat overflow-hidden transition-opacity" :class="selected ? '' : 'opacity-50 pointer-events-none'">
                    <x-ui.card-head icon="sliders" title="Config" :accent="true" collapsible
                                    x-on:click="cfgOpen = !cfgOpen"
                                    ::aria-expanded="cfgOpen"
                                    ::class="cfgOpen ? 'border-b border-line-soft' : 'rounded-b-surface'">
                        <x-slot:right>
                            <span class="flex items-center gap-2.5">
                                <span x-show="!cfgOpen" class="font-mono text-[10.5px] text-fg-mute tracking-[0.02em]" x-text="selected ? 'ladder parameters' : 'select a token'"></span>
                                <span class="flex transition-transform duration-[280ms] ease-[cubic-bezier(.4,0,.2,1)]" :class="cfgOpen && 'rotate-180'">
                                    <x-feathericon-chevron-down class="w-4 h-4 text-fg-3" stroke-width="1.75"/>
                                </span>
                            </span>
                        </x-slot:right>
                    </x-ui.card-head>
                    {{-- animated collapse: grid 0fr↔1fr slides the body without a fixed height --}}
                    <div class="grid transition-[grid-template-rows] duration-[280ms] ease-[cubic-bezier(.4,0,.2,1)]"
                         :style="cfgOpen ? 'grid-template-rows: 1fr' : 'grid-template-rows: 0fr'">
                        <div class="overflow-hidden min-h-0">
                            <div class="p-4 flex flex-col gap-4">
                                {{-- strategy --}}
                                <div class="flex flex-col gap-3">
                                    <span class="ui-eyebrow">Strategy</span>
                                    <div class="grid grid-cols-2 gap-3">
                                        @php
                                            $btInput = 'w-full h-[34px] px-2.5 bg-surface-2 border border-line rounded-control font-mono text-[12.5px] text-fg-1 tabular-nums outline-none transition-colors duration-fast focus:border-line-focus placeholder:text-fg-faint disabled:opacity-45 disabled:cursor-not-allowed';
                                            $btLabel = 'ui-field-label';
                                        @endphp
                                        <label class="flex flex-col gap-[6px]"><span class="{{ $btLabel }}">Take-profit %</span><input type="number" step="0.01" x-model="cfg.tp" :disabled="!selected" class="{{ $btInput }}"/></label>
                                        <label class="flex flex-col gap-[6px]"><span class="{{ $btLabel }}">Stop-loss %</span><input type="number" step="0.01" x-model="cfg.sl" :disabled="!selected" class="{{ $btInput }}"/></label>
                                        <label class="flex flex-col gap-[6px]"><span class="{{ $btLabel }}">Gap long %</span><input type="number" step="0.01" x-model="cfg.gapL" :disabled="!selected" class="{{ $btInput }}"/></label>
                                        <label class="flex flex-col gap-[6px]"><span class="{{ $btLabel }}">Gap short %</span><input type="number" step="0.01" x-model="cfg.gapS" :disabled="!selected" class="{{ $btInput }}"/></label>
                                    </div>
                                </div>

                                {{-- fixed envelope --}}
                                <div class="flex flex-col gap-2 pt-3 border-t border-line-soft">
                                    <span class="ui-eyebrow mb-0.5">Fixed envelope</span>
                                    {{-- Leverage deliberately not shown: live leverage is the
                                         account's per-direction setting, not the sim's envelope. --}}
                                    @foreach(['Margin' => number_format((float) $envelope['margin']), 'Limit orders' => $envelope['totalLimitOrders'], 'Multipliers' => '['.implode(',', $envelope['multipliers']).']'] as $k => $v)
                                        <div class="flex items-center justify-between gap-3 py-[7px] border-b border-line-soft last:border-b-0">
                                            <span class="font-mono text-[10px] font-semibold tracking-[0.08em] uppercase text-fg-mute">{{ $k }}</span>
                                            <span class="font-mono text-[12px] font-semibold tabular-nums text-fg-2">{{ $v }}</span>
                                        </div>
                                    @endforeach
                                    <span class="ui-hint mt-1">Sizing is fixed — backtests measure price geometry (does WAP recover to TP?), not capital allocation.</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- [C] actions --}}
                <div class="card card--flat p-4 flex flex-col gap-2.5">
                    @php
                        $btnBase = 'appearance-none font-sans font-semibold rounded-control border cursor-pointer inline-flex items-center justify-center gap-2 whitespace-nowrap transition-colors duration-fast ease-out w-full h-[40px] text-[13px] disabled:opacity-45 disabled:cursor-not-allowed';
                    @endphp
                    {{-- fetch --}}
                    <button type="button" x-on:click="doFetch()" :disabled="!selected || busy"
                            class="{{ $btnBase }} bg-transparent text-fg-1 border-line-strong hover:bg-hover">
                        <template x-if="busy === 'fetch'"><span class="flex items-center gap-2"><span class="w-[14px] h-[14px] rounded-full border-2 border-current border-t-transparent animate-spin"></span>Fetching history…</span></template>
                        <template x-if="busy !== 'fetch'"><span class="flex items-center gap-2"><x-feathericon-download class="w-4 h-4" stroke-width="1.75"/>Fetch candles</span></template>
                    </button>
                    {{-- verify --}}
                    <button type="button" x-on:click="doVerify()" :disabled="!selected || busy"
                            class="{{ $btnBase }} bg-transparent text-fg-3 border-transparent hover:bg-hover hover:text-fg-1">
                        <template x-if="busy === 'verify'"><span class="flex items-center gap-2"><span class="w-[14px] h-[14px] rounded-full border-2 border-current border-t-transparent animate-spin"></span>Auditing…</span></template>
                        <template x-if="busy !== 'verify'"><span class="flex items-center gap-2"><x-feathericon-check class="w-4 h-4" stroke-width="1.75"/>Verify coverage</span></template>
                    </button>
                    {{-- run --}}
                    <button type="button" x-on:click="doRun()" :disabled="!selected || tokenLocked"
                            class="{{ $btnBase }} border-transparent text-[color:var(--on-accent)]" style="background: var(--accent)">
                        <template x-if="busy === 'run'"><span class="flex items-center gap-2"><span class="w-[14px] h-[14px] rounded-full border-2 border-current border-t-transparent animate-spin"></span><span x-text="coverageProgress || 'Simulating ladder…'"></span></span></template>
                        <template x-if="busy !== 'run'"><span class="flex items-center gap-2"><x-feathericon-play class="w-4 h-4" stroke-width="1.75"/>Run backtest</span></template>
                    </button>
                    <span class="ui-hint text-center" x-text="coverageProgress || 'Run pulls fresh candles via the fleet, then grades. Stale or gappy data is graded with a warning.'"></span>
                </div>

                {{-- [G] approval --}}
                <template x-if="selected">
                    <div class="card card--flat overflow-hidden" :style="result ? 'border-color: color-mix(in srgb, var(--accent) 30%, var(--border))' : ''">
                        <x-ui.card-head icon="shield" title="Decision" :accent="true">
                            <x-slot:right>
                                <span class="inline-flex items-center gap-[6px] py-[4px] px-[10px] rounded-chip border font-mono text-[10px] font-bold tracking-[0.06em] uppercase whitespace-nowrap"
                                      :style="`color: ${reviewMeta(status).color}; border-color: color-mix(in srgb, ${reviewMeta(status).color} 36%, transparent); background: color-mix(in srgb, ${reviewMeta(status).color} 11%, transparent)`">
                                    <span class="w-[6px] h-[6px] rounded-chip" :style="`background: ${reviewMeta(status).color}`"></span><span x-text="reviewMeta(status).label"></span>
                                </span>
                            </x-slot:right>
                        </x-ui.card-head>
                        <div class="p-4 flex flex-col gap-2.5">
                            {{-- When the standing decision was taken. Without it a
                                 re-test of an already-decided token gives no clue
                                 whether the call is a day or three months old. --}}
                            <template x-if="status && decidedAtLabel">
                                <div class="flex items-center gap-2 font-mono text-[10.5px] text-fg-mute">
                                    <x-feathericon-clock class="w-[12px] h-[12px] flex-shrink-0" stroke-width="1.75"/>
                                    <span><span x-text="reviewMeta(status).label"></span> <span class="text-fg-2" x-text="decidedAtLabel"></span></span>
                                </div>
                            </template>
                            <template x-if="status && !decidedAtLabel">
                                <div class="flex items-center gap-2 font-mono text-[10.5px] text-fg-mute">
                                    <x-feathericon-clock class="w-[12px] h-[12px] flex-shrink-0" stroke-width="1.75"/>
                                    <span>Decision date not recorded</span>
                                </div>
                            </template>
                            <span x-show="!result" class="ui-hint">Run a backtest before approving — the decision pushes the tested config live.</span>
                            {{-- system proposal — recommended decision derived from the grade --}}
                            <template x-if="result && proposal">
                                <div class="flex items-center gap-2.5 py-2.5 px-3 rounded-control border"
                                     :style="`border-color: color-mix(in srgb, ${proposal.color} 38%, transparent); background: color-mix(in srgb, ${proposal.color} 9%, transparent)`">
                                    <span class="flex-shrink-0 flex" :style="`color: ${proposal.color}`">
                                        <x-feathericon-target class="w-4 h-4" stroke-width="1.75"/>
                                    </span>
                                    <div class="flex flex-col gap-0.5 min-w-0">
                                        <span class="font-mono text-[9px] font-bold tracking-[0.1em] uppercase" :style="`color: ${proposal.color}`">Proposal · <span x-text="proposal.verb"></span></span>
                                        <span class="font-mono text-[11px] text-fg-2 tabular-nums" x-text="proposalReason"></span>
                                    </div>
                                </div>
                            </template>

                            {{-- smart adjustment — only when the proposal is "adjust" (5–10 bad).
                                 Tries small gap / SL bumps and reports which gets the token safe. --}}
                            <template x-if="result && proposal && proposal.action === 'adjust'">
                                <div class="flex flex-col gap-2">
                                    <button type="button" x-on:click="suggestAdjustment()" :disabled="adjust.loading"
                                            class="appearance-none cursor-pointer inline-flex items-center justify-center gap-2 h-[34px] rounded-control font-sans text-[12px] font-semibold border transition-colors duration-fast disabled:opacity-50"
                                            style="color: var(--warn); border-color: color-mix(in srgb, var(--warn) 40%, transparent); background: color-mix(in srgb, var(--warn) 8%, transparent)">
                                        <template x-if="adjust.loading"><span class="flex items-center gap-2"><span class="w-[13px] h-[13px] rounded-full border-2 border-current border-t-transparent animate-spin"></span>Testing small bumps…</span></template>
                                        <template x-if="!adjust.loading"><span class="flex items-center gap-2"><x-feathericon-sliders class="w-[14px] h-[14px]" stroke-width="1.75"/><span x-text="adjust.done ? 'Re-test adjustments' : 'Find a safe adjustment'"></span></span></template>
                                    </button>

                                    <template x-if="adjust.done">
                                        <div class="flex flex-col gap-1.5">
                                            <template x-if="adjust.best">
                                                <div class="flex items-start gap-2 py-2 px-2.5 rounded-control border" style="border-color: color-mix(in srgb, var(--pnl-up-fg) 40%, transparent); background: color-mix(in srgb, var(--pnl-up-fg) 8%, transparent)">
                                                    <x-feathericon-check class="w-[14px] h-[14px] mt-px flex-shrink-0" style="color: var(--pnl-up-fg)" stroke-width="2.5"/>
                                                    <div class="flex flex-col gap-1.5 min-w-0 flex-1">
                                                        <span class="text-[12px] text-fg-1 font-semibold leading-snug" x-text="adjustLabel(adjust.best) + ' → ' + adjust.best.stops + ' stops (acceptable)'"></span>
                                                        <button type="button" x-on:click="applyAdjustment(adjust.best)" :disabled="busy" class="self-start appearance-none cursor-pointer inline-flex items-center gap-1.5 font-sans text-[11.5px] font-semibold py-[5px] px-3 rounded-control border-0 disabled:opacity-50" style="color: var(--on-accent); background: var(--pnl-up-fg)"><x-feathericon-play class="w-[12px] h-[12px]" stroke-width="2.5"/>Apply config and backtest again</button>
                                                    </div>
                                                </div>
                                            </template>
                                            <template x-if="!adjust.best">
                                                <div class="flex items-start gap-2 py-2 px-2.5 rounded-control border" style="border-color: color-mix(in srgb, var(--pnl-down-fg) 40%, transparent); background: color-mix(in srgb, var(--pnl-down-fg) 8%, transparent)">
                                                    <x-feathericon-alert-triangle class="w-[14px] h-[14px] mt-px flex-shrink-0" style="color: var(--pnl-down-fg)" stroke-width="1.75"/>
                                                    <span class="text-[12px] text-fg-2 leading-snug">No bump up to +1.5% gets under {{ $envelope['approveStopsBelow'] }} stops — lean reject or rework the ladder.</span>
                                                </div>
                                            </template>
                                            <div class="flex flex-col gap-0.5 mt-0.5 pt-1.5 border-t border-line-soft">
                                                {{-- Every candidate is one click from a re-test — the leading
                                                     apply button sets that row's config and re-runs the backtest
                                                     (same path as the green best-candidate button), so the
                                                     operator can try ANY bump, not just the system's pick. --}}
                                                <template x-for="c in adjust.candidates" :key="c.lever + c.delta">
                                                    <div class="flex items-center gap-2 py-[3px]">
                                                        <button type="button" x-on:click="applyAdjustment(c)" :disabled="busy"
                                                                title="Apply this config and backtest again"
                                                                class="appearance-none cursor-pointer inline-flex items-center justify-center w-[20px] h-[20px] rounded-control border bg-transparent flex-shrink-0 transition-colors duration-fast disabled:opacity-40 disabled:cursor-not-allowed"
                                                                :style="`color: ${c.acceptable ? 'var(--pnl-up-fg)' : 'var(--fg-mute)'}; border-color: ${c.acceptable ? 'color-mix(in srgb, var(--pnl-up-fg) 40%, transparent)' : 'var(--border)'}`">
                                                            <x-feathericon-play class="w-[10px] h-[10px]" stroke-width="2.5"/>
                                                        </button>
                                                        <span class="font-mono text-[10.5px] text-fg-2 flex-1 truncate" x-text="adjustLabel(c)"></span>
                                                        <span class="font-mono text-[10.5px] font-semibold tabular-nums flex-shrink-0" :style="`color: ${c.acceptable ? 'var(--pnl-up-fg)' : 'var(--fg-mute)'}`" x-text="c.stops + ' stops'"></span>
                                                    </div>
                                                </template>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                            </template>
                            {{-- Approve is disabled on zero-resolved runs: nothing was
                                 tested, so there is no config to push live from here. --}}
                            <span x-show="result && resolvedSims === 0" class="ui-hint">Approve is locked — this run resolved no simulations, so there's nothing tested to push live.</span>
                            <span x-show="result && !configMatchesResult" class="ui-hint">The values or timeframe changed since this run. Run the backtest again before approving.</span>
                            {{-- Re-testing a decided token starts from account defaults,
                                 which are not what the token is live with. This puts the
                                 token's own approved conditions back into the form. --}}
                            <template x-if="hasLiveConfiguration">
                                <button type="button" x-on:click="loadLiveConfiguration()" :disabled="tokenLocked"
                                        class="appearance-none cursor-pointer inline-flex items-center justify-center gap-2 h-[34px] rounded-control font-sans text-[12px] font-semibold border transition-colors duration-fast disabled:opacity-40 disabled:cursor-not-allowed ui-text border-line hover:border-line-strong bg-transparent">
                                    <x-feathericon-rotate-ccw class="w-[14px] h-[14px]" stroke-width="1.75"/>Reload current configuration
                                </button>
                            </template>
                            <div class="flex gap-2">
                                {{-- tokenLocked: deciding mid-fetch/verify/adjust-search would
                                     race the in-flight op and misfire the auto-advance chain. --}}
                                <button type="button" x-on:click="submitDecision(true)" :disabled="!result || resolvedSims === 0 || tokenLocked || !configMatchesResult || tested?.approved"
                                        class="flex-1 appearance-none cursor-pointer inline-flex items-center justify-center gap-2 h-[38px] rounded-control font-sans text-[13px] font-bold text-white border-0 transition-colors duration-fast disabled:opacity-40 disabled:cursor-not-allowed" style="background: var(--pnl-up-fg)"
                                        :style="{ boxShadow: proposal && proposal.action === 'approve' ? '0 0 0 2px color-mix(in srgb, var(--pnl-up-fg) 50%, transparent)' : '' }">
                                    <x-feathericon-check class="w-[15px] h-[15px]" stroke-width="2"/>Approve
                                </button>
                                <button type="button" x-on:click="submitDecision(false)" :disabled="!result || status === 'rejected' || tokenLocked"
                                        class="flex-1 appearance-none cursor-pointer inline-flex items-center justify-center gap-2 h-[38px] rounded-control font-sans text-[13px] font-bold text-white border-0 transition-colors duration-fast disabled:opacity-40 disabled:cursor-not-allowed" style="background: var(--pnl-down-fg)"
                                        :style="{ boxShadow: proposal && proposal.action === 'reject' ? '0 0 0 2px color-mix(in srgb, var(--pnl-down-fg) 45%, transparent)' : '' }">
                                    <x-feathericon-power class="w-[15px] h-[15px]" stroke-width="2"/>Reject
                                </button>
                            </div>
                        </div>
                    </div>
                </template>
            </div>

            {{-- ===================== RIGHT PANEL ===================== --}}
            <div class="flex flex-col gap-4 min-w-0">
                {{-- thin-history alert — auto-fetch couldn't fully cover the
                     requested window; persists until the next run/selection --}}
                <template x-if="coverageWarning">
                    <div class="card card--flat flex items-start gap-2.5 py-3 px-4" style="border-color: color-mix(in srgb, var(--warn) 45%, var(--border)); background: color-mix(in srgb, var(--warn) 7%, transparent)">
                        <x-feathericon-alert-triangle class="w-4 h-4 flex-shrink-0 mt-px" style="color: var(--warn)" stroke-width="1.75"/>
                        <span class="text-[12px] text-fg-2 leading-snug" x-text="coverageWarning"></span>
                    </div>
                </template>
                {{-- [D] coverage strip --}}
                <div x-show="!cov" class="card card--flat flex items-center gap-2.5 py-3 px-4">
                    <x-feathericon-database class="w-[15px] h-[15px] text-fg-3" stroke-width="1.75"/>
                    <span class="text-[12px] text-fg-3">No coverage data — run <span class="font-semibold text-fg-2">Verify</span> or <span class="font-semibold text-fg-2">Fetch</span>.</span>
                </div>
                <template x-if="cov">
                    <div class="card card--flat overflow-hidden">
                        <div class="flex items-center gap-2.5 py-2.5 px-4 border-b border-line-soft" :style="`background: color-mix(in srgb, ${coverageHealthy(cov) ? 'var(--pnl-up-fg)' : 'var(--warn)'} 8%, transparent)`">
                            <span class="w-[8px] h-[8px] rounded-chip flex-shrink-0" :style="`background: ${coverageHealthy(cov) ? 'var(--pnl-up-fg)' : 'var(--warn)'}`"></span>
                            <span class="font-mono text-[11px] font-bold tracking-[0.04em] uppercase" :style="`color: ${coverageHealthy(cov) ? 'var(--pnl-up-fg)' : 'var(--warn)'}`"
                                  x-text="coverageLabel(cov)"></span>
                            <span x-show="!coverageHealthy(cov)" class="font-mono text-[10px] text-fg-mute ml-auto max-[520px]:hidden">Run tops up before grading</span>
                        </div>
                        <div class="grid grid-cols-4 gap-3 py-3 px-4 max-[520px]:grid-cols-2 max-[520px]:gap-y-3">
                            <div class="flex flex-col gap-1 min-w-0">
                                <span class="flex items-center gap-[5px] font-mono text-[9px] tracking-[0.08em] uppercase text-fg-3 whitespace-nowrap">Earliest<x-ui.help-dot topic="cov_earliest"/></span>
                                <span class="font-mono text-[12px] font-semibold tabular-nums text-fg-1 whitespace-nowrap" x-text="cov.earliest"></span>
                            </div>
                            <div class="flex flex-col gap-1 min-w-0">
                                <span class="flex items-center gap-[5px] font-mono text-[9px] tracking-[0.08em] uppercase text-fg-3 whitespace-nowrap">Latest<x-ui.help-dot topic="cov_latest"/></span>
                                <span class="font-mono text-[12px] font-semibold tabular-nums text-fg-1 whitespace-nowrap" x-text="cov.latest"></span>
                            </div>
                            <div class="flex flex-col gap-1 min-w-0">
                                <span class="flex items-center gap-[5px] font-mono text-[9px] tracking-[0.08em] uppercase text-fg-3 whitespace-nowrap">Candles<x-ui.help-dot topic="cov_candles"/></span>
                                <span class="font-mono text-[12px] font-semibold tabular-nums text-fg-1 whitespace-nowrap" x-text="cov.candles.toLocaleString()"></span>
                            </div>
                            <div class="flex flex-col gap-1 min-w-0">
                                <span class="flex items-center gap-[5px] font-mono text-[9px] tracking-[0.08em] uppercase text-fg-3 whitespace-nowrap">Contiguity<x-ui.help-dot topic="cov_contiguity"/></span>
                                <span class="font-mono text-[12px] font-semibold tabular-nums text-fg-1 whitespace-nowrap" x-text="cov.contiguity + '%'"></span>
                            </div>
                        </div>
                    </div>
                </template>

                {{-- [E] fetch report --}}
                <template x-if="fetchReport">
                    <div class="card card--flat overflow-hidden">
                        <button type="button" x-on:click="fetchOpen = !fetchOpen" :aria-expanded="fetchOpen" class="w-full flex items-center gap-2.5 py-[13px] px-5 bg-surface-2 border-b border-line-soft cursor-pointer hover:bg-hover transition-colors text-left">
                            <x-feathericon-download class="w-[15px] h-[15px] text-accent" stroke-width="1.75"/>
                            <h4 class="font-sans font-semibold text-[14px] text-fg-1">Fetch report</h4>
                            <x-feathericon-chevron-down class="w-[15px] h-[15px] text-fg-mute ml-auto transition-transform" ::class="fetchOpen && 'rotate-180'" stroke-width="1.75"/>
                        </button>
                        <div x-show="fetchOpen">
                            <div class="flex items-start gap-2.5 py-3 px-5 border-b border-line-soft" :style="`background: color-mix(in srgb, ${fetchReport.warn ? 'var(--warn)' : 'var(--pnl-up-fg)'} 7%, transparent)`">
                                <x-feathericon-check x-show="!fetchReport.warn" class="w-[14px] h-[14px] mt-0.5 flex-shrink-0" style="color: var(--pnl-up-fg)" stroke-width="2"/>
                                <x-feathericon-alert-triangle x-show="fetchReport.warn" class="w-[14px] h-[14px] mt-0.5 flex-shrink-0" style="color: var(--warn)" stroke-width="1.75"/>
                                <span class="text-[12px] text-fg-2 leading-snug" x-text="fetchReport.message"></span>
                            </div>
                            <template x-for="tier in [['Vision', 'database', fetchReport.vision], ['Binance REST', 'shuffle', fetchReport.rest], ['TAAPI', 'zap', fetchReport.taapi]]" :key="tier[0]">
                                <div x-show="tier[2]" class="flex items-center gap-3 py-3 px-5 border-b border-line-soft last:border-b-0">
                                    <span class="w-[30px] h-[30px] rounded-control bg-surface-3 flex items-center justify-center flex-shrink-0">
                                        <x-feathericon-database x-show="tier[1] === 'database'" class="w-[15px] h-[15px] text-fg-2" stroke-width="1.75"/>
                                        <x-feathericon-shuffle x-show="tier[1] === 'shuffle'" class="w-[15px] h-[15px] text-fg-2" stroke-width="1.75"/>
                                        <x-feathericon-zap x-show="tier[1] === 'zap'" class="w-[15px] h-[15px] text-fg-2" stroke-width="1.75"/>
                                    </span>
                                    <div class="flex flex-col min-w-0">
                                        <span class="font-sans text-[12.5px] font-semibold text-fg-1" x-text="tier[0]"></span>
                                        <span class="font-mono text-[11px] text-fg-mute leading-snug" x-text="tier[2] ? tier[2].text : ''"></span>
                                    </div>
                                    <span x-show="tier[2] && tier[2].sub" class="ml-auto font-mono text-[11px] font-semibold tabular-nums text-right" :style="`color: ${tier[2] && tier[2].err ? 'var(--warn)' : 'var(--pnl-up-fg)'}`" x-text="tier[2] ? tier[2].sub : ''"></span>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>

                {{-- empty / running states --}}
                <template x-if="!result && busy !== 'run'">
                    <div class="card card--flat flex flex-col items-center justify-center text-center py-16 px-6">
                        <span class="w-[52px] h-[52px] rounded-control bg-surface-3 flex items-center justify-center mb-4"><x-feathericon-bar-chart-2 class="w-6 h-6 text-fg-mute" stroke-width="1.5"/></span>
                        <h4 class="font-sans font-semibold text-[15px] text-fg-1 mb-1.5" x-text="selected ? 'Run a backtest to see results' : 'Select a token to begin'"></h4>
                        <p class="text-[12.5px] text-fg-mute max-w-[340px] leading-snug" x-show="selected">Fetch history, then <span class="font-semibold text-fg-2">Run backtest</span> — grade, pass rate, and per-trade rows appear here.</p>
                        <p class="text-[12.5px] text-fg-mute max-w-[340px] leading-snug" x-show="!selected">Pick a symbol from the left rail. Its config pre-fills and the actions unlock.</p>
                    </div>
                </template>
                <template x-if="busy === 'run'">
                    <div class="card card--flat flex items-center justify-center gap-3 py-16">
                        <span class="w-[18px] h-[18px] rounded-full border-2 border-t-transparent animate-spin" style="border-color: var(--accent); border-top-color: transparent"></span>
                        <span class="font-mono text-[13px] text-fg-mute">Simulating ladder over history…</span>
                    </div>
                </template>

                {{-- results --}}
                <template x-if="result">
                    <div class="flex flex-col gap-4">
                        {{-- no-sims guard --}}
                        <template x-if="sampleSize === 0">
                            <div class="card card--flat flex items-center gap-2.5 py-3 px-4" style="background: color-mix(in srgb, var(--warn) 8%, transparent); border-color: color-mix(in srgb, var(--warn) 30%, var(--border))">
                                <x-feathericon-alert-triangle class="w-[15px] h-[15px]" style="color: var(--warn)" stroke-width="1.75"/>
                                <span class="text-[12.5px] text-fg-2">No simulations resolved in this window — fetch more history or widen the candle range.</span>
                            </div>
                        </template>

                        <template x-if="sampleSize > 0">
                            <div class="flex flex-col gap-4">
                                {{-- grade hero --}}
                                <div class="card card--flat overflow-hidden flex items-stretch" :style="`border-color: color-mix(in srgb, ${GRADE_COLOR[totals.grade] || 'var(--fg-1)'} 30%, var(--border))`">
                                    <div class="flex items-center justify-center px-6 py-5 flex-shrink-0" :style="`background: color-mix(in srgb, ${GRADE_COLOR[totals.grade] || 'var(--fg-1)'} 12%, transparent); border-right: 1px solid color-mix(in srgb, ${GRADE_COLOR[totals.grade] || 'var(--fg-1)'} 22%, var(--border))`">
                                        <span class="font-mono font-bold text-[56px] leading-none tabular-nums" :style="`color: ${GRADE_COLOR[totals.grade] || 'var(--fg-1)'}`" x-text="totals.grade || '—'"></span>
                                    </div>
                                    <div class="flex flex-col justify-center gap-1.5 px-5 py-4 min-w-0">
                                        <span class="font-mono text-[10px] font-semibold tracking-[0.1em] uppercase text-fg-mute inline-flex items-center gap-[5px]">Grade · verdict<x-ui.help-dot topic="grade_verdict"/></span>
                                        <span class="font-sans font-bold text-[17px] text-fg-1 leading-tight" x-text="totals.verdict || 'No verdict'"></span>
                                        <div class="flex items-center gap-4 mt-0.5">
                                            <span class="font-mono text-[11.5px] text-fg-2">Overall <span class="font-bold tabular-nums text-fg-1" x-text="fmtFixed(totals.overall_score)"></span><span class="text-fg-faint">/100</span> <x-ui.help-dot topic="overall_score"/></span>
                                            <span class="font-mono text-[11.5px] text-fg-2">Risk <span class="font-bold tabular-nums" :style="`color: ${(totals.risk_score || 0) > 50 ? 'var(--warn)' : 'var(--fg-1)'}`" x-text="fmtFixed(totals.risk_score)"></span> <x-ui.help-dot topic="risk_score"/></span>
                                        </div>
                                    </div>
                                </div>

                                {{-- scorecards --}}
                                <div class="grid grid-cols-3 gap-3 max-[640px]:grid-cols-2">
                                    @php
                                        $statCard = 'card card--flat px-3.5 py-3 flex flex-col gap-1.5';
                                        $statLabel = 'font-mono text-[9px] tracking-[0.08em] uppercase text-fg-mute whitespace-nowrap';
                                        $statVal = 'font-mono text-[20px] font-bold tabular-nums leading-none';
                                        $statSub = 'font-mono text-[9px] tracking-[0.05em] uppercase whitespace-nowrap text-fg-3';
                                    @endphp
                                    <div class="{{ $statCard }}"><span class="{{ $statLabel }} inline-flex items-center gap-[5px]">Pass rate<x-ui.help-dot topic="pass_rate"/></span><span class="{{ $statVal }}" style="color: var(--pnl-up-fg)" x-text="passRate.toFixed(1) + '%'"></span><span class="{{ $statSub }}">resolved sims</span></div>
                                    <div class="{{ $statCard }}"><span class="{{ $statLabel }} inline-flex items-center gap-[5px]">Max daily amplitude %<x-ui.help-dot topic="max_daily_amplitude"/></span><span class="{{ $statVal }}" style="color: var(--warn)" x-text="fmtFixed(totals.max_daily_amplitude_pct, 2)"></span><span class="{{ $statSub }}" x-text="totals.max_daily_amplitude_date ? totals.max_daily_amplitude_date + ' UTC' : 'no candle data'"></span></div>
                                    <div class="{{ $statCard }}"><span class="{{ $statLabel }} inline-flex items-center gap-[5px]">Avg rung depth<x-ui.help-dot topic="avg_rung_depth"/></span><span class="{{ $statVal }} text-fg-1" x-text="fmtFixed(totals.avg_rung_depth)"></span><span class="{{ $statSub }}">of {{ $envelope['totalLimitOrders'] }} rungs</span></div>
                                    <div class="{{ $statCard }}"><span class="{{ $statLabel }} inline-flex items-center gap-[5px]">Avg → profit<x-ui.help-dot topic="avg_to_profit"/></span><span class="{{ $statVal }} text-fg-1" x-text="totals.avg_candles_to_profit == null ? '—' : totals.avg_candles_to_profit + ' c'"></span><span class="{{ $statSub }}">candles</span></div>
                                    <div class="{{ $statCard }}"><span class="{{ $statLabel }} inline-flex items-center gap-[5px]">p95 → profit<x-ui.help-dot topic="p95_to_profit"/></span><span class="{{ $statVal }} text-fg-1" x-text="totals.p95_candles_to_profit == null ? '—' : totals.p95_candles_to_profit + ' c'"></span><span class="{{ $statSub }}">candles</span></div>
                                    {{-- Thin-sample warn keys on START CANDLES vs the simulator's
                                         threshold (the grade penalty's own unit) — the headline
                                         number stays in sims (each start = LONG + SHORT). --}}
                                    <div class="{{ $statCard }}"><span class="{{ $statLabel }} inline-flex items-center gap-[5px]">Sample size<x-ui.help-dot topic="sample_size"/></span><span class="{{ $statVal }} text-fg-1" x-text="sampleSize.toLocaleString()"></span><span class="{{ $statSub }}" :style="`color: ${(totals.candles || 0) < (totals.sample_size_threshold || 180) ? 'var(--warn)' : 'var(--fg-3)'}`" x-text="(totals.candles || 0) < (totals.sample_size_threshold || 180) ? 'thin — ' + fmtNum(totals.candles) + ' starts' : 'sims · ' + fmtNum(totals.candles) + ' starts'"></span></div>
                                </div>

                                {{-- [I] stop-loss coverage (chips strip kept from the old rows
                                     table: status chips carry the failure counts, side chips
                                     filter the direction panels below) --}}
                                <div class="card card--flat overflow-hidden">
                                    <x-ui.card-head icon="shield" title="Stop-loss coverage" :accent="true" hint="SL width that would have absorbed each share of stops" tip="sl_coverage"/>

                                    {{-- failure counts for the whole run + side filter --}}
                                    <div class="flex items-center gap-1.5 flex-wrap py-2.5 px-4 border-b border-line-soft" style="background: color-mix(in srgb, var(--bg-elev-2) 40%, transparent)">
                                        <span class="font-mono text-[9px] font-bold tracking-[0.1em] uppercase text-fg-3 mr-1">Status</span>
                                        @php $chip = 'appearance-none cursor-pointer inline-flex items-center gap-1.5 h-[28px] px-2.5 rounded-chip border font-mono text-[10.5px] font-semibold tracking-[0.04em] whitespace-nowrap transition-colors duration-fast'; @endphp
                                        <span class="inline-flex items-center gap-1.5 h-[28px] px-1 font-mono text-[10.5px] font-semibold tracking-[0.04em] whitespace-nowrap text-fg-mute"><x-feathericon-alert-triangle class="w-3 h-3" stroke-width="1.75"/>Stopped · <span x-text="totals.stops || 0"></span></span>
                                        <span class="inline-flex items-center h-[28px] px-1 font-mono text-[10.5px] font-semibold tracking-[0.04em] whitespace-nowrap text-fg-mute">Inconclusive · <span class="ml-1" x-text="totals.inconclusive || 0"></span></span>
                                        <span class="w-px h-4 bg-line-soft mx-1.5"></span>
                                        <span class="font-mono text-[9px] font-bold tracking-[0.1em] uppercase text-fg-3 mr-1">Side</span>
                                        <button type="button" class="{{ $chip }}" x-on:click="dirFilter = 'all'" :style="dirFilter === 'all' ? 'color: var(--accent); border-color: color-mix(in srgb, var(--accent) 45%, transparent); background: color-mix(in srgb, var(--accent) 13%, transparent)' : 'color: var(--fg-mute); border-color: var(--border); background: transparent'">Both</button>
                                        <button type="button" class="{{ $chip }}" x-on:click="dirFilter = 'LONG'" :style="dirFilter === 'LONG' ? 'color: var(--pnl-up-fg); border-color: color-mix(in srgb, var(--pnl-up-fg) 45%, transparent); background: color-mix(in srgb, var(--pnl-up-fg) 13%, transparent)' : 'color: var(--fg-mute); border-color: var(--border); background: transparent'">Long</button>
                                        <button type="button" class="{{ $chip }}" x-on:click="dirFilter = 'SHORT'" :style="dirFilter === 'SHORT' ? 'color: var(--pnl-down-fg); border-color: color-mix(in srgb, var(--pnl-down-fg) 45%, transparent); background: color-mix(in srgb, var(--pnl-down-fg) 13%, transparent)' : 'color: var(--fg-mute); border-color: var(--border); background: transparent'">Short</button>
                                    </div>

                                    {{-- direction panels — filtered by the Side chips --}}
                                    <template x-if="slCoverageView">
                                        <div>
                                            <div class="grid gap-0 max-[640px]:grid-cols-1" :class="slCoverageView.length > 1 ? 'grid-cols-2' : 'grid-cols-1'">
                                                <template x-for="d in slCoverageView" :key="d.dir">
                                                    <div class="p-4 border-r border-line-soft last:border-r-0 max-[640px]:border-r-0 max-[640px]:border-b max-[640px]:last:border-b-0">
                                                        <div class="flex items-center gap-2 mb-2.5">
                                                            <span class="font-mono text-[9.5px] font-bold tracking-[0.05em] py-[2px] px-[7px] rounded-chip" :style="`color: ${d.dir === 'LONG' ? 'var(--pnl-up-fg)' : 'var(--pnl-down-fg)'}; background: color-mix(in srgb, ${d.dir === 'LONG' ? 'var(--pnl-up-fg)' : 'var(--pnl-down-fg)'} 13%, transparent)`" x-text="d.dir"></span>
                                                            <span class="font-mono text-[10.5px] text-fg-mute tabular-nums" x-text="d.count + (d.count === 1 ? ' stop' : ' stops')"></span>
                                                            <span class="ml-auto font-mono text-[10px] text-fg-faint tabular-nums whitespace-nowrap" x-text="'Latest SL · ' + relativeAge(d.latest_stop_at)"></span>
                                                        </div>
                                                        <div class="flex flex-col gap-1.5">
                                                            <template x-for="t in SL_TIERS" :key="t[0]">
                                                                <div class="flex items-center gap-3">
                                                                    <span class="font-mono text-[10px] font-bold tracking-[0.05em] uppercase text-fg-mute w-[34px] flex-shrink-0" x-text="t[1]"></span>
                                                                    <span class="font-mono text-[12px] font-semibold tabular-nums text-fg-1" x-text="d[t[0]] && d[t[0]].pct != null ? 'SL ' + d[t[0]].pct + '%' : '—'"></span>
                                                                    <span class="font-mono text-[10.5px] tabular-nums text-fg-mute" x-text="d[t[0]] && d[t[0]].delta != null ? (d[t[0]].delta > 0 ? '+' + d[t[0]].delta + '% wider' : 'at current SL') : ''"></span>
                                                                </div>
                                                            </template>
                                                        </div>
                                                    </div>
                                                </template>
                                            </div>
                                            <div class="py-2 px-4 border-t border-line-soft">
                                                <span class="ui-hint">Each row: the stop-loss width that would have absorbed that share of this run's stopped trades. A huge "All" value means widening SL can't save this config.</span>
                                            </div>
                                        </div>
                                    </template>
                                    <div x-show="!slCoverageView" class="py-8 text-center text-[12px] text-fg-mute">No stopped trades for this side — nothing for a stop-loss to absorb.</div>
                                </div>

                                {{-- config echo --}}
                                <div class="flex items-center gap-x-4 gap-y-1 flex-wrap py-2.5 px-4 card card--flat">
                                    <span class="font-mono text-[9px] font-bold tracking-[0.1em] uppercase text-fg-3 inline-flex items-center gap-[5px]">Config<x-ui.help-dot topic="config_echo"/></span>
                                    <template x-for="kv in configEcho" :key="kv[0]">
                                        <span class="font-mono text-[10.5px] text-fg-mute"><span class="text-fg-3" x-text="kv[0]"></span> <span class="font-semibold text-fg-2 tabular-nums" x-text="kv[1]"></span></span>
                                    </template>
                                </div>

                                {{-- verdict bar + rung chart --}}
                                <div class="grid grid-cols-2 gap-4 max-[760px]:grid-cols-1">
                                    {{-- verdict breakdown --}}
                                    <div class="card card--flat overflow-hidden">
                                        <x-ui.card-head icon="layers" title="Verdict breakdown" :accent="true" tip="verdict_breakdown">
                                            <x-slot:right><span class="font-mono text-[10.5px] text-fg-mute" x-text="verdictTotal() + ' sims'"></span></x-slot:right>
                                        </x-ui.card-head>
                                        <div class="p-4">
                                            <div class="flex h-[26px] rounded-control overflow-hidden border border-line">
                                                <template x-for="v in verdictBars" :key="v.key">
                                                    <div :title="`${v.label} · ${v.n}`" :style="`width: ${v.n / verdictTotal() * 100}%; background: ${v.striped ? `repeating-linear-gradient(45deg, color-mix(in srgb, ${v.color} 40%, transparent), color-mix(in srgb, ${v.color} 40%, transparent) 5px, transparent 5px, transparent 10px)` : v.color}`"></div>
                                                </template>
                                            </div>
                                            <div class="grid grid-cols-2 gap-x-5 gap-y-2 mt-3.5 max-[420px]:grid-cols-1">
                                                <template x-for="v in verdictBars" :key="v.key">
                                                    <div class="flex items-center gap-2">
                                                        <span class="w-[10px] h-[10px] rounded-r2 flex-shrink-0" :style="`background: ${v.color}; opacity: ${v.striped ? 0.6 : 1}`"></span>
                                                        <span class="font-mono text-[11px] text-fg-2 truncate" x-text="v.label"></span>
                                                        <span class="font-mono text-[11.5px] font-bold tabular-nums ml-auto" :style="`color: ${v.color}`" x-text="v.n"></span>
                                                        <span class="font-mono text-[10px] tabular-nums text-fg-faint w-[38px] text-right" x-text="(v.n / verdictTotal() * 100).toFixed(0) + '%'"></span>
                                                    </div>
                                                </template>
                                            </div>
                                        </div>
                                    </div>

                                    {{-- rung distribution --}}
                                    <div class="card card--flat overflow-hidden">
                                        <x-ui.card-head icon="bar-chart-2" title="Rung distribution" :accent="true" hint="ladder depth reached" tip="rung_distribution"/>
                                        <div class="p-4 flex flex-col gap-2.5">
                                            <template x-for="r in rungBars" :key="r.rung">
                                                <div class="flex items-center gap-3">
                                                    <span class="font-mono text-[10px] font-bold tracking-[0.05em] uppercase text-fg-mute w-[48px] flex-shrink-0" x-text="'Rung ' + r.rung"></span>
                                                    <div class="flex-1 h-[16px] rounded-chip bg-surface-3 overflow-hidden">
                                                        <div class="h-full rounded-chip transition-[width] duration-base" :style="`width: ${r.n / rungMax() * 100}%; background: ${rungColor(r.rung)}`"></div>
                                                    </div>
                                                    <span class="font-mono text-[11.5px] font-semibold tabular-nums text-fg-1 w-[36px] text-right" x-text="r.n"></span>
                                                </div>
                                            </template>
                                            <span class="ui-hint mt-0.5">Deeper rungs = more averaging-down — the deepest rung's reach is the key risk signal.</span>
                                        </div>
                                    </div>
                                </div>

                                {{-- [J] AI insights --}}
                                <div class="card card--flat overflow-hidden">
                                    <x-ui.card-head icon="zap" title="AI insights" :accent="true">
                                        <x-slot:right>
                                            <span x-show="ai.text" class="font-mono text-[10px] text-fg-faint" x-text="'via ' + (ai.model || 'model')"></span>
                                            <span x-show="!ai.text" class="font-mono text-[10px] text-fg-3">advisory · applies no changes</span>
                                        </x-slot:right>
                                    </x-ui.card-head>
                                    <div x-show="!ai.text && !ai.loading" class="flex items-center gap-3 p-4 max-[520px]:flex-col max-[520px]:items-stretch">
                                        <span class="text-[12.5px] text-fg-mute flex-1">Ask the model to interpret this run — diagnosis plus three single-variable tests to try next.</span>
                                        <button type="button" x-on:click="doAI()" class="appearance-none cursor-pointer inline-flex items-center justify-center gap-2 h-[38px] px-4 rounded-control font-sans text-[13px] font-bold border-0 flex-shrink-0 text-[color:var(--on-accent)]" style="background: var(--accent)">
                                            <x-feathericon-zap class="w-[15px] h-[15px]" stroke-width="2"/>Get AI insights
                                        </button>
                                    </div>
                                    <div x-show="ai.loading" class="flex items-center gap-2.5 p-5">
                                        <span class="w-[15px] h-[15px] rounded-full border-2 border-t-transparent animate-spin" style="border-color: var(--accent); border-top-color: transparent"></span>
                                        <span class="font-mono text-[12px] text-fg-mute">Analysing ladder behaviour…</span>
                                    </div>
                                    <div x-show="ai.text" class="p-5 max-w-[760px]" x-html="$store.help.renderMd(ai.text)"></div>
                                    <div x-show="rowsTruncated" class="py-2 px-4 border-t border-line-soft"><span class="ui-hint">The failure list was capped, so the model reads a sample of it. The counts above cover the whole run.</span></div>
                                </div>
                            </div>
                        </template>
                    </div>
                </template>
            </div>
        </div>

        {{-- ===================== TOAST ===================== --}}
        <template x-teleport="body">
            {{-- Stays in the page so that a screen reader hears each new message. --}}
            <div role="status" aria-live="polite" :data-theme="contentDark ? 'dark' : 'light'"
                 class="fixed inset-x-0 bottom-[calc(41px+1.5rem)] z-[90] flex justify-center px-4 pointer-events-none max-[820px]:bottom-[calc(64px+1.5rem)]">
                <template x-if="toast">
                    <div class="w-max max-w-full flex items-center gap-2.5 py-2.5 px-4 rounded-control bg-surface border shadow-3 pointer-events-auto animate-dd-in" :style="`border-color: color-mix(in srgb, ${toast.kind === 'error' ? 'var(--danger)' : toast.kind === 'reject' ? 'var(--pnl-down-fg)' : toast.kind === 'warn' ? 'var(--warn)' : 'var(--pnl-up-fg)'} 45%, var(--border))`">
                        <x-feathericon-alert-triangle x-show="toast.kind === 'error'" class="w-4 h-4 flex-shrink-0" style="color: var(--danger)" stroke-width="1.75"/>
                        <x-feathericon-alert-triangle x-show="toast.kind === 'warn'" class="w-4 h-4 flex-shrink-0" style="color: var(--warn)" stroke-width="1.75"/>
                        <x-feathericon-power x-show="toast.kind === 'reject'" class="w-4 h-4 flex-shrink-0" style="color: var(--pnl-down-fg)" stroke-width="1.75"/>
                        <x-feathericon-check x-show="toast.kind === 'ok'" class="w-4 h-4 flex-shrink-0" style="color: var(--pnl-up-fg)" stroke-width="2"/>
                        <span class="min-w-0 font-sans text-[12.5px] font-semibold leading-snug text-fg-1" x-text="toast.text"></span>
                    </div>
                </template>
            </div>
        </template>
    </div>
</x-app-layout>
