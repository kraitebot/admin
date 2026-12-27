<x-app-layout active="engine" :title="'Kraite — Engine'">
    {{-- State and helpers live in resources/js/pages/engine.js --}}

    <div x-data="enginePage(@js([
            'data' => route('system.engine.data'),
            'failures' => route('system.engine.failures'),
            'troubleshoot' => route('system.engine.troubleshoot'),
            'resolve' => route('system.engine.resolve'),
            'resolveAll' => route('system.engine.resolve-all'),
            'fleet' => [
                'default' => route('system.steps.data', 'default'),
                'trading' => route('system.steps.data', 'trading'),
            ],
        ]), @js($engine))">

        {{-- ===================== PAGE HEADER ===================== --}}
        <div class="flex items-end justify-between gap-5 pb-5 mb-6 border-b border-line max-[820px]:flex-col max-[820px]:items-start">
            <div>
                <div class="font-mono text-[11px] font-medium tracking-[0.12em] uppercase text-fg-3 mb-2 flex items-center gap-2">
                    <x-feathericon-cpu class="w-[13px] h-[13px]" stroke-width="1.75"/>PLATFORM
                </div>
                <h1 class="font-sans font-bold text-[28px] tracking-[-0.02em] text-fg-1 leading-[1.1] max-[640px]:text-[24px]">Engine</h1>
                <div class="text-[13px] text-fg-3 mt-1.5">Step-dispatcher performance — backlog, throughput, and failure triage across both fleets.</div>
            </div>
            {{-- passive auto-sync indicator — the page refreshes itself every
                 10s; the icon spins while a refresh is in flight. --}}
            <div class="inline-flex items-center gap-[7px] rounded-control border border-line whitespace-nowrap h-[36px] px-3.5 text-[13px] font-sans font-semibold text-fg-3 flex-shrink-0 cursor-default select-none">
                <x-feathericon-refresh-cw class="w-[15px] h-[15px]" stroke-width="1.75" ::class="syncing && 'animate-spin'"/>
                <span>Auto-sync · 10s</span>
            </div>
        </div>

        {{-- ===================== HEALTH STRIP ===================== --}}
        <div class="grid grid-cols-4 gap-3 mb-6 max-[1100px]:grid-cols-2 max-[560px]:grid-cols-1">
            {{-- total processing — leaf steps genuinely Running right now --}}
            <div class="tile kpi-invert overflow-hidden bg-surface border border-line rounded-control py-[13px] px-[15px] flex flex-col gap-[9px]">
                <span class="font-mono text-[10px] font-semibold tracking-[0.1em] uppercase text-fg-mute flex items-center gap-[7px]">
                    <x-feathericon-activity class="w-3.5 h-3.5 text-fg-3" stroke-width="1.75"/>Total processing
                </span>
                <div class="min-h-[60px] flex items-center gap-2">
                    <span class="font-mono text-[26px] font-bold tabular-nums tracking-[-0.01em] leading-none"
                          :style="`color: ${(gauges.combined?.processing ?? 0) > 0 ? 'var(--pnl-up-fg)' : 'var(--fg-1)'}`"
                          x-text="fmt(gauges.combined?.processing)"></span>
                    <span class="font-mono text-[11px] text-fg-mute">running</span>
                </div>
                <span class="mt-auto font-mono text-[9.5px] tracking-[0.08em] uppercase text-fg-mute" x-text="fleetSub('processing')"></span>
            </div>

            {{-- chew rate --}}
            <div class="tile kpi-invert overflow-hidden bg-surface border border-line rounded-control py-[13px] px-[15px] flex flex-col gap-[9px]">
                <div class="flex items-center justify-between gap-2">
                    <span class="font-mono text-[10px] font-semibold tracking-[0.1em] uppercase text-fg-mute flex items-center gap-[7px]">
                        <x-feathericon-zap class="w-3.5 h-3.5 text-fg-3" stroke-width="1.75"/>Chew rate
                    </span>
                    {{-- Demonstrated capacity: a low current rate with a healthy
                         peak means "idle", not "sick". --}}
                    <span class="font-mono text-[9px] font-bold tabular-nums py-0.5 px-1.5 rounded-chip whitespace-nowrap"
                          style="color: var(--info, var(--fg-mute)); background: color-mix(in srgb, currentColor 13%, transparent)"
                          x-text="`PEAK ${fmt(gauges.combined?.peak_per_min_1h)} / MIN · 1H`"></span>
                </div>
                <div class="min-h-[60px] flex items-center gap-2">
                    <span class="font-mono text-[26px] font-bold tabular-nums tracking-[-0.01em] text-fg-1 leading-none" x-text="fmt(gauges.combined?.chew_per_min)"></span>
                    <span class="font-mono text-[11px] text-fg-mute">steps/min</span>
                </div>
                <span class="mt-auto font-mono text-[9.5px] tracking-[0.08em] uppercase text-fg-mute"
                      x-text="`${fleetSub('chew_per_min')} · PEAK ${fmt(gauges.fleets?.default?.peak_per_min_1h)} / ${fmt(gauges.fleets?.trading?.peak_per_min_1h)}`"></span>
            </div>

            {{-- backlog --}}
            <div class="tile kpi-invert overflow-hidden bg-surface border border-line rounded-control py-[13px] px-[15px] flex flex-col gap-[9px]">
                <div class="flex items-center justify-between gap-2">
                    <span class="font-mono text-[10px] font-semibold tracking-[0.1em] uppercase text-fg-mute flex items-center gap-[7px]">
                        <x-feathericon-layers class="w-3.5 h-3.5 text-fg-3" stroke-width="1.75"/>Backlog
                    </span>
                    <span class="font-mono text-[9px] font-bold tabular-nums py-0.5 px-1.5 rounded-chip whitespace-nowrap"
                          :style="`color: ${trendMeta().color}; background: color-mix(in srgb, ${trendMeta().color} 13%, transparent)`"
                          x-text="trendMeta().label"></span>
                </div>
                <div class="min-h-[60px] flex items-center gap-2">
                    <span class="font-mono text-[26px] font-bold tabular-nums tracking-[-0.01em] text-fg-1 leading-none" x-text="fmt(gauges.combined?.pending)"></span>
                    <span class="font-mono text-[11px] text-fg-mute">pending</span>
                </div>
                <span class="mt-auto font-mono text-[9.5px] tracking-[0.08em] uppercase text-fg-mute" x-text="fleetSub('pending')"></span>
            </div>

            {{-- failures --}}
            <div class="tile kpi-invert overflow-hidden bg-surface border border-line rounded-control py-[13px] px-[15px] flex flex-col gap-[9px]">
                <span class="font-mono text-[10px] font-semibold tracking-[0.1em] uppercase text-fg-mute flex items-center gap-[7px]">
                    <x-feathericon-alert-triangle class="w-3.5 h-3.5 text-fg-3" stroke-width="1.75"/>Failures
                </span>
                <div class="min-h-[60px] flex items-center">
                    <span class="font-mono text-[26px] font-bold tabular-nums tracking-[-0.01em] leading-none"
                          :style="`color: ${gauges.combined?.failures == null ? 'var(--fg-mute)' : (gauges.combined.failures > 0 ? 'var(--danger)' : 'var(--pnl-up-fg)')}`"
                          x-text="fmt(gauges.combined?.failures)"></span>
                </div>
                <span class="mt-auto font-mono text-[9.5px] tracking-[0.08em] uppercase text-fg-mute">Non-recovered · unresolved</span>
            </div>
        </div>

        <div x-show="gaugesError || gauges.combined?.failures == null" x-cloak role="status"
             class="-mt-3 mb-6 flex items-center gap-2 font-mono text-[11px]" style="color: var(--danger)">
            <x-feathericon-alert-triangle class="w-[13px] h-[13px] flex-shrink-0" stroke-width="1.75"/>
            <span x-text="gaugesError ? `Could not refresh the gauges. Last read ${new Date(gaugesAt).toLocaleTimeString('en-GB')}.` : 'Could not read the step tables. The gauges are unknown.'"></span>
        </div>

        {{-- ===================== TABS ===================== --}}
        <div role="tablist" class="flex items-center gap-1 mb-4 border-b border-line overflow-x-auto">
            <template x-for="t in [['default','Calculation'],['trading','Trading'],['failures','Failures']]" :key="t[0]">
                <button type="button" role="tab" :aria-selected="tab === t[0]" @click="switchTab(t[0])"
                        :class="tab === t[0] ? 'text-fg-1 border-accent' : 'text-fg-3 border-transparent hover:text-fg-1'"
                        class="appearance-none bg-transparent cursor-pointer font-mono text-[12px] font-semibold tracking-[0.05em] uppercase px-4 h-[42px] inline-flex items-center gap-2 border-0 border-b-2 whitespace-nowrap transition-colors duration-fast"
                        style="border-bottom-style: solid">
                    <span x-text="t[1]"></span>
                    <span x-show="t[0] === 'failures' && failures.length"
                          class="font-mono text-[10px] font-bold tabular-nums py-px px-1.5 rounded-chip"
                          style="color: var(--danger); background: color-mix(in srgb, var(--danger) 14%, transparent)"
                          x-text="failures.length"></span>
                </button>
            </template>
        </div>

        {{-- ===================== FLEET PIVOTS ===================== --}}
        <template x-for="prefix in ['default', 'trading']" :key="prefix">
            <div x-show="tab === prefix" class="card card--flat overflow-hidden">
                <div class="flex items-center justify-between gap-3 py-[13px] px-5 bg-surface-2 rounded-t-surface border-b border-line-soft max-[640px]:px-4">
                    <h4 class="font-sans font-semibold text-[14px] text-fg-1 flex items-center gap-[9px] whitespace-nowrap leading-none">
                        <x-feathericon-git-branch class="w-4 h-4 text-accent" stroke-width="1.75"/>
                        <span x-text="prefix === 'default' ? 'Calculation fleet' : 'Trading fleet'"></span>
                    </h4>
                    <div class="flex items-center gap-3.5">
                        {{-- only-processing switcher: classes with running work --}}
                        <button type="button" role="switch" :aria-checked="onlyProcessing" @click="onlyProcessing = !onlyProcessing"
                                class="appearance-none bg-transparent border-0 cursor-pointer inline-flex items-center gap-2 p-0 focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent">
                            <span class="w-[30px] h-[17px] rounded-chip relative transition-colors duration-fast"
                                  :style="`background: ${onlyProcessing ? 'var(--accent)' : 'var(--bg-elev-3)'}`">
                                <span class="absolute top-[2px] w-[13px] h-[13px] rounded-chip bg-white transition-all duration-fast"
                                      :style="onlyProcessing ? 'left: 15px' : 'left: 2px'"></span>
                            </span>
                            <span class="font-mono text-[10px] font-semibold tracking-[0.06em] uppercase"
                                  :class="onlyProcessing ? 'text-fg-1' : 'text-fg-mute'">Only processing</span>
                        </button>
                        <span class="font-mono text-[10.5px] text-fg-mute tabular-nums"
                              x-text="fleet[prefix] ? `${fleetRows(prefix).length} classes` : (fleetError[prefix] ? 'unavailable' : 'loading…')"></span>
                    </div>
                </div>
                <div x-show="!fleet[prefix] && !fleetError[prefix]" class="py-10 text-center font-mono text-[11px] text-fg-mute">Loading fleet…</div>
                <div x-show="fleetError[prefix]" x-cloak role="status" class="py-3 text-center font-mono text-[11px]" style="color: var(--danger)"
                     x-text="fleet[prefix] ? 'Could not refresh this fleet. The rows below are older.' : 'Could not load this fleet.'"></div>
                <div x-show="fleet[prefix]" class="overflow-x-auto">
                    <table class="w-full border-collapse min-w-[880px]">
                        <thead>
                            <tr class="border-b border-line-soft">
                                <th class="text-left py-2 px-4 font-mono text-[9px] font-semibold tracking-[0.1em] uppercase text-fg-faint">Step class</th>
                                <template x-for="s in STATES" :key="s">
                                    <th class="text-left py-2 px-2 font-mono text-[9px] font-semibold tracking-[0.1em] uppercase text-fg-faint" x-text="s"></th>
                                </template>
                                <th class="text-left py-2 px-3 font-mono text-[9px] font-semibold tracking-[0.1em] uppercase text-fg-faint">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr x-show="fleet[prefix] && fleetRows(prefix).length === 0">
                                <td :colspan="STATES.length + 2" class="py-8 text-center font-mono text-[11px] text-fg-mute"
                                    x-text="onlyProcessing ? 'Nothing processing right now.' : 'No steps.'"></td>
                            </tr>
                            <template x-for="row in fleetRows(prefix)" :key="row.class">
                                <tr class="border-b border-line-soft align-middle hover:bg-hover transition-colors duration-fast">
                                    <td class="py-2 px-4">
                                        <span class="font-mono text-[11.5px] font-semibold text-fg-1 whitespace-nowrap" x-text="row.short_name"></span>
                                        <span x-show="row.is_parent" class="ml-1.5 font-mono text-[8px] font-bold tracking-[0.06em] uppercase py-px px-1 rounded-chip text-fg-mute bg-surface-3">block</span>
                                    </td>
                                    <template x-for="s in STATES" :key="s">
                                        <td class="py-2 px-2 font-mono text-[11.5px] tabular-nums"
                                            :class="stateCount(row, s) === 0 ? 'text-fg-faint' : (s === 'Failed' ? 'font-bold' : 'text-fg-2')"
                                            :style="s === 'Failed' && stateCount(row, s) > 0 ? 'color: var(--danger)' : ''"
                                            x-text="stateCount(row, s) || '·'"></td>
                                    </template>
                                    <td class="py-2 px-3 font-mono text-[11.5px] font-bold tabular-nums text-fg-1" x-text="fmt(rowTotal(row))"></td>
                                </tr>
                            </template>
                        </tbody>
                        <tfoot>
                            <tr>
                                <td class="py-2.5 px-4 font-mono text-[10px] font-bold tracking-[0.08em] uppercase text-fg-3">Totals</td>
                                <template x-for="s in STATES" :key="s">
                                    <td class="py-2.5 px-2 font-mono text-[11.5px] font-bold tabular-nums"
                                        :class="(fleet[prefix]?.totals?.[s] ?? 0) === 0 ? 'text-fg-faint' : 'text-fg-1'"
                                        :style="s === 'Failed' && (fleet[prefix]?.totals?.[s] ?? 0) > 0 ? 'color: var(--danger)' : ''"
                                        x-text="fleet[prefix]?.totals?.[s] ?? '·'"></td>
                                </template>
                                <td class="py-2.5 px-3 font-mono text-[11.5px] font-bold tabular-nums text-fg-1"
                                    x-text="fmt(Object.values(fleet[prefix]?.totals || {}).reduce((a, b) => a + b, 0))"></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </template>

        {{-- ===================== FAILURES ===================== --}}
        <div x-show="tab === 'failures'" class="card card--flat overflow-hidden">
            <x-ui.card-head icon="alert-triangle" title="Failures — last 2 weeks" :accent="true">
                <x-slot:right>
                    <span class="inline-flex items-center gap-3">
                        <span class="font-mono text-[10.5px] text-fg-mute tabular-nums max-[640px]:hidden"
                              x-text="`${failures.length} class${failures.length === 1 ? '' : 'es'} · grouped · non-recovered`"></span>
                        {{-- master resolve: tap once to arm, again to sweep everything --}}
                        <button type="button" x-show="failures.length > 0" @click="resolveAll()"
                                class="appearance-none font-sans font-semibold rounded-control border cursor-pointer inline-flex items-center gap-[6px] whitespace-nowrap transition-colors duration-fast ease-out h-[30px] px-2.5 text-[11.5px]"
                                :class="resolveAllArmed ? 'text-white border-transparent' : 'bg-transparent text-fg-1 border-line-strong hover:bg-hover'"
                                :style="resolveAllArmed ? 'background: var(--danger)' : ''">
                            <x-feathericon-check-circle class="w-[13px] h-[13px]" stroke-width="1.75"/>
                            <span x-text="resolveAllArmed ? 'Tap again to resolve ALL' : 'Mark all as resolved'"></span>
                        </button>
                    </span>
                </x-slot:right>
            </x-ui.card-head>

            <div x-show="failuresError" x-cloak role="status" class="py-3 px-5 text-center font-mono text-[11px]" style="color: var(--danger)"
                 x-text="failures.length ? 'Could not refresh the failures. The list below is older.' : 'Could not load the failures.'"></div>

            <div x-show="failures.length === 0 && !failuresError" class="py-12 text-center">
                <div class="font-sans text-[14px] font-semibold text-fg-1 mb-1">Nothing to triage.</div>
                <div class="font-mono text-[11px] text-fg-mute">No unresolved, non-recovered failures in the last two weeks.</div>
            </div>

            <template x-for="row in failures" :key="row.class">
                <div class="flex items-start gap-4 py-3.5 px-5 border-b border-line-soft last:border-b-0 max-[640px]:flex-col max-[640px]:gap-2.5 max-[640px]:px-4">
                    <div class="flex-1 min-w-0">
                        <div class="flex items-center gap-2.5 flex-wrap">
                            <span class="font-mono text-[12.5px] font-semibold text-fg-1" x-text="row.short_name"></span>
                            <span class="font-mono text-[10px] font-bold tabular-nums py-px px-1.5 rounded-chip"
                                  style="color: var(--danger); background: color-mix(in srgb, var(--danger) 14%, transparent)"
                                  x-text="`×${row.occurrences}`"></span>
                            <span class="font-mono text-[10px] text-fg-mute tabular-nums" x-text="`last ${row.age} ago`"></span>
                        </div>
                        <div class="font-mono text-[10px] text-fg-mute tracking-[0.01em] mt-0.5 break-all" x-text="row.class"></div>
                        <div x-show="row.error_snippet" class="font-mono text-[11px] text-fg-3 mt-1.5 leading-snug" x-text="row.error_snippet"></div>
                    </div>
                    <div class="flex items-center gap-2 flex-shrink-0 max-[640px]:w-full max-[640px]:flex-wrap">
                        <button type="button" @click="troubleshoot(row)" :disabled="busyClass !== null"
                                class="appearance-none font-sans font-semibold rounded-control border cursor-pointer inline-flex items-center gap-[7px] whitespace-nowrap transition-colors duration-fast ease-out h-[38px] px-3 text-[12px] bg-transparent text-fg-1 border-line-strong hover:bg-hover disabled:opacity-50 max-[640px]:flex-1 max-[640px]:justify-center">
                            <template x-if="busyClass === row.class"><span class="w-[13px] h-[13px] rounded-full border-2 border-current border-t-transparent animate-spin"></span></template>
                            <template x-if="busyClass !== row.class"><x-feathericon-zap class="w-[13px] h-[13px]" stroke-width="1.75"/></template>
                            <span x-text="busyClass === row.class ? 'Analysing…' : 'Troubleshoot with AI'"></span>
                        </button>
                        <button type="button" x-show="row.verdict" @click="openVerdict(row)"
                                class="appearance-none font-sans font-semibold rounded-control border border-transparent cursor-pointer inline-flex items-center gap-[6px] whitespace-nowrap transition-colors duration-fast ease-out h-[38px] px-2.5 text-[12px] bg-transparent hover:bg-hover max-[640px]:flex-1 max-[640px]:justify-center"
                                style="color: var(--accent)">
                            <x-feathericon-file-text class="w-[13px] h-[13px]" stroke-width="1.75"/>Verdict
                        </button>
                        <button type="button" @click="resolve(row)" :disabled="resolving.includes(row.class) || resolvingAll"
                                class="disabled:opacity-50 appearance-none font-sans font-semibold rounded-control border border-transparent cursor-pointer inline-flex items-center gap-[6px] whitespace-nowrap transition-colors duration-fast ease-out h-[38px] px-2.5 text-[12px] bg-transparent text-fg-3 hover:bg-hover hover:text-fg-1 max-[640px]:flex-1 max-[640px]:justify-center">
                            <x-feathericon-check class="w-[13px] h-[13px]" stroke-width="1.75"/>Resolve
                        </button>
                    </div>
                </div>
            </template>
        </div>

        {{-- ===================== VERDICT POPUP ===================== --}}
        <div x-show="verdictFor" x-cloak
             @keydown.escape.window="closeVerdict()"
             @keydown.tab="trapVerdictFocus($event)"
             class="fixed inset-0 z-[80] flex items-center justify-center p-4">
            <div class="absolute inset-0 bg-black/60 backdrop-blur-[2px]" @click="closeVerdict()"></div>
            <div x-ref="verdictDialog" role="dialog" aria-modal="true" aria-labelledby="engine-verdict-title"
                 class="relative bg-surface border border-line-strong rounded-surface shadow-3 w-full max-w-[560px] max-h-[80vh] flex flex-col">
                <div class="flex items-center justify-between gap-3 py-3.5 px-5 border-b border-line-soft">
                    <div class="min-w-0">
                        <div id="engine-verdict-title" class="font-sans text-[14px] font-bold text-fg-1">AI verdict</div>
                        <div class="font-mono text-[10px] text-fg-mute break-all" x-text="verdictFor?.class"></div>
                    </div>
                    <button type="button" x-ref="verdictClose" @click="closeVerdict()" aria-label="Close"
                            class="appearance-none bg-transparent border-0 cursor-pointer text-fg-3 hover:text-fg-1 p-1 focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent">
                        <x-feathericon-x class="w-[18px] h-[18px]" stroke-width="1.75"/>
                    </button>
                </div>
                <div class="p-5 overflow-y-auto text-[13px] text-fg-2 leading-relaxed whitespace-pre-wrap" x-text="verdictFor?.verdict"></div>
                <div class="flex items-center justify-end gap-2 py-3 px-5 border-t border-line-soft">
                    <button type="button" @click="closeVerdict()"
                            class="appearance-none font-sans font-semibold rounded-control border border-transparent cursor-pointer inline-flex items-center whitespace-nowrap transition-colors duration-fast ease-out bg-transparent text-fg-3 hover:bg-hover hover:text-fg-1 h-[34px] px-3 text-[12.5px]">Close</button>
                    <button type="button" @click="resolve(verdictFor)" :disabled="resolvingAll || resolving.includes(verdictFor?.class)"
                            class="disabled:opacity-50 appearance-none font-sans font-semibold rounded-control border-0 cursor-pointer inline-flex items-center gap-[7px] whitespace-nowrap transition-colors duration-fast ease-out text-white hover:opacity-90 h-[34px] px-3.5 text-[12.5px]"
                            style="background: var(--pnl-up-fg)">
                        <x-feathericon-check class="w-[14px] h-[14px]" stroke-width="1.75"/>Mark resolved
                    </button>
                </div>
            </div>
        </div>

        {{-- ===================== TOAST ===================== --}}
        <template x-teleport="body">
            <div x-show="toast" x-cloak
                 :data-theme="contentDark ? 'dark' : 'light'"
                 class="fixed inset-x-0 bottom-[calc(41px+1.5rem)] z-[90] flex justify-center px-4 pointer-events-none max-[820px]:bottom-[calc(64px+1.5rem)]">
                <div class="w-max max-w-full font-mono text-[12px] font-semibold py-2.5 px-4 rounded-control border shadow-3 pointer-events-auto"
                     :style="`color: ${toast?.kind === 'error' ? 'var(--danger)' : 'var(--pnl-up-fg)'}; background: var(--bg-elev-3); border-color: color-mix(in srgb, ${toast?.kind === 'error' ? 'var(--danger)' : 'var(--pnl-up-fg)'} 40%, transparent)`"
                     x-text="toast?.text"></div>
            </div>
        </template>
    </div>
</x-app-layout>
