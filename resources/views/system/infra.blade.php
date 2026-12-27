<x-app-layout active="infra" :title="'Kraite — Infrastructure'">

    {{-- no x-init: Alpine auto-runs the component's init(); a second call
         would stack a duplicate 15s poll timer and leak the first one --}}
    {{-- State and helpers live in resources/js/pages/system-infra.js --}}
    <div x-data="infraPage(@js(route('system.infra.data')), @js(route('system.dashboard.health')), @js(collect($egressIps)->pluck('ip', 'id')), @js($initial))">
        {{-- ===================== PAGE HEADER ===================== --}}
        <div class="flex items-end justify-between gap-5 pb-5 mb-6 border-b border-line max-[820px]:flex-col max-[820px]:items-start">
            <div>
                <div class="font-mono text-[11px] font-medium tracking-[0.12em] uppercase text-fg-3 mb-2 flex items-center gap-2">
                    <x-feathericon-server class="w-[13px] h-[13px]" stroke-width="1.75"/>INFRASTRUCTURE
                </div>
                <h1 class="font-sans font-bold text-[28px] tracking-[-0.02em] text-fg-1 leading-[1.1] max-[640px]:text-[24px]">Infrastructure</h1>
                <div class="text-[13px] text-fg-3 mt-1.5">Every server in the fleet — health, vitals, services and its egress IP, one tile per box.</div>
            </div>
            <div class="flex items-center gap-3 flex-shrink-0 max-[640px]:flex-wrap">
                <span x-show="syncFailed" x-cloak class="font-mono text-[11px]" style="color: var(--warn)" x-text="syncText()"></span>
                <button type="button" @click="refresh()" :disabled="loading"
                        class="appearance-none font-sans font-semibold rounded-control border cursor-pointer inline-flex items-center gap-[7px] whitespace-nowrap transition-colors duration-fast ease-out h-[36px] px-3.5 text-[13px] bg-transparent text-fg-1 border-line-strong hover:bg-hover disabled:opacity-50">
                    <x-feathericon-refresh-cw class="w-[15px] h-[15px]" stroke-width="1.75" ::class="loading && 'animate-spin'"/>Re-check
                </button>
            </div>
        </div>

        {{-- ===================== KPI STRIP ===================== --}}
        <div class="grid grid-cols-4 gap-3 mb-5 max-[760px]:grid-cols-2">
            {{-- nodes monitored --}}
            <div class="tile kpi-invert overflow-hidden bg-surface border border-line rounded-control py-[13px] px-[15px] flex flex-col gap-[9px]">
                <span class="font-mono text-[10px] font-semibold tracking-[0.1em] uppercase text-fg-mute flex items-center gap-[7px]"><x-feathericon-server class="w-3.5 h-3.5 text-fg-3" stroke-width="1.75"/>Fleet nodes</span>
                <span class="font-mono text-[26px] font-bold tabular-nums tracking-[-0.01em] text-fg-1 leading-none" x-text="loaded ? fleet.length : '—'"></span>
                <span class="font-mono text-[9.5px] tracking-[0.08em] uppercase text-fg-mute">HOSTS MONITORED</span>
            </div>
            {{-- reachable --}}
            <div class="tile kpi-invert overflow-hidden bg-surface border border-line rounded-control py-[13px] px-[15px] flex flex-col gap-[9px]">
                <span class="font-mono text-[10px] font-semibold tracking-[0.1em] uppercase text-fg-mute flex items-center gap-[7px]"><x-feathericon-activity class="w-3.5 h-3.5 text-fg-3" stroke-width="1.75"/>Reachable</span>
                <span class="font-mono text-[26px] font-bold tabular-nums tracking-[-0.01em] leading-none" :style="`color: ${loaded ? 'var(--pnl-up-fg)' : 'var(--fg-1)'}`" x-text="loaded ? counts().online : '—'"></span>
                <span class="font-mono text-[9.5px] tracking-[0.08em] uppercase text-fg-mute">REPORTING IN</span>
            </div>
            {{-- needs attention --}}
            <div class="tile kpi-invert overflow-hidden bg-surface border border-line rounded-control py-[13px] px-[15px] flex flex-col gap-[9px]">
                <span class="font-mono text-[10px] font-semibold tracking-[0.1em] uppercase text-fg-mute flex items-center gap-[7px]"><x-feathericon-alert-triangle class="w-3.5 h-3.5 text-fg-3" stroke-width="1.75"/>Needs attention</span>
                <span class="font-mono text-[26px] font-bold tabular-nums tracking-[-0.01em] leading-none" :style="`color: ${loaded && attention() > 0 ? 'var(--warn)' : 'var(--fg-1)'}`" x-text="loaded ? attention() : '—'"></span>
                <span class="font-mono text-[9.5px] tracking-[0.08em] uppercase text-fg-mute">STALE · UNREACHABLE</span>
            </div>
            {{-- egress IPs (server-rendered, real) --}}
            <x-ui.stat-tile icon="shield" label="Egress IPs" value="{{ count($egressIps) }}" sub="ALLOWLISTED"/>
        </div>

        {{-- ===================== PLATFORM PULSE STRIP ===================== --}}
        {{-- not per-server signals: dispatcher fleets + DB slow queries --}}
        <div class="card card--flat overflow-hidden mb-5">
            <div class="flex items-center gap-8 py-3 px-5 flex-wrap max-[640px]:px-4 max-[640px]:gap-4">
                <span class="flex items-center gap-2.5 text-[12.5px] text-fg-3"><x-feathericon-git-branch class="w-3.5 h-3.5 text-fg-mute" stroke-width="1.75"/>Step dispatcher</span>
                <span class="flex items-center gap-2.5">
                    <span class="font-mono text-[10px] text-fg-mute tracking-[0.02em]" x-text="tickLabel()"></span>
                    <span class="inline-flex items-center gap-1.5 font-mono text-[10px] font-bold tracking-[0.07em] uppercase" :style="`color: ${dispatch().color}`">
                        <span class="w-[6px] h-[6px] rounded-chip" :class="control?.step_dispatcher?.running && 'animate-pulse'" :style="`background: ${dispatch().color}`"></span>
                        <span x-text="dispatch().label"></span>
                    </span>
                </span>
                <span class="w-px h-[18px] bg-line-soft max-[640px]:hidden"></span>
                <span class="flex items-center gap-2.5 text-[12.5px] text-fg-3"><x-feathericon-database class="w-3.5 h-3.5 text-fg-mute" stroke-width="1.75"/>Slow queries</span>
                <span class="font-mono text-[11px] font-semibold tabular-nums inline-flex items-center gap-[2px] py-0.5 px-[7px] rounded-chip"
                      :style="(slowCount() ?? 0) > 0 ? 'color: var(--warn); background: color-mix(in srgb, var(--warn) 14%, transparent)' : 'color: var(--fg-2)'">
                    <span x-text="slowCount() ?? '—'"></span><span class="text-fg-mute ml-0.5">/ 1h</span>
                </span>
            </div>
        </div>

        {{-- ===================== FLEET SERVERS — ONE TILE PER BOX ===================== --}}
        <div class="card card--flat !overflow-visible relative z-20">
            <x-ui.card-head icon="server" title="Fleet servers" :accent="true" hint="heartbeat · 15s">
                <x-slot:right>
                    <span class="flex items-center gap-3">
                        <span class="font-mono text-[10.5px] text-fg-mute tabular-nums"
                              x-text="fleetSummary()"></span>
                        <button type="button" @click="copyAllEgress()"
                                :style="copiedAll ? 'color: var(--pnl-up-fg); border-color: color-mix(in srgb, var(--pnl-up-fg) 40%, transparent)' : ''"
                                class="appearance-none cursor-pointer inline-flex items-center gap-1.5 rounded-[7px] border border-line bg-surface-3 text-fg-2 font-mono text-[10.5px] font-semibold tracking-[0.04em] transition-colors duration-fast hover:border-line-strong hover:text-fg-1 h-[30px] px-3">
                            <span x-show="!copiedAll"><x-feathericon-copy class="w-[13px] h-[13px]" stroke-width="1.75"/></span>
                            <span x-show="copiedAll" x-cloak><x-feathericon-check class="w-[13px] h-[13px]" stroke-width="2"/></span>
                            <span x-text="copiedAll ? 'Copied' : (copyFailed === 'all' ? 'Copy failed' : 'Copy egress IPs')"></span>
                        </button>
                    </span>
                </x-slot:right>
            </x-ui.card-head>
            <p class="text-[12px] text-fg-3 leading-snug px-5 py-3 border-b border-line-soft max-[640px]:px-4">Tiles marked <span class="font-mono text-[10px] font-bold tracking-[0.05em] uppercase text-pnlup">allowlisted</span> are the API-calling hosts whose egress IPs traders allowlist on the exchange side — rotating any of those needs a coordinated announcement.</p>

            <div x-show="!loaded && !syncFailed" class="py-12 text-center font-mono text-[11px] text-fg-mute">Pinging fleet…</div>
            <div x-show="!loaded && syncFailed" x-cloak class="py-12 text-center font-mono text-[11px]" style="color: var(--warn)">Fleet status unavailable.</div>

            <div x-show="loaded" x-cloak class="grid grid-cols-3 gap-3 p-4 max-[1200px]:grid-cols-2 max-[760px]:grid-cols-1">
                <template x-for="node in fleet" :key="node.hostname">
                    <div class="bg-surface border rounded-control p-4 flex flex-col gap-3 relative"
                         :style="node.status === 'stale' ? 'border-color: color-mix(in srgb, var(--warn) 40%, transparent)' : (node.status === 'missing' ? 'border-color: color-mix(in srgb, var(--danger) 45%, transparent)' : 'border-color: var(--line)')">
                        {{-- head: hostname + type | status --}}
                        <div class="flex items-center justify-between gap-3">
                            <span class="flex items-center gap-2 min-w-0">
                                <span class="font-mono text-[13.5px] font-bold text-fg-1 whitespace-nowrap overflow-hidden text-ellipsis" x-text="node.hostname"></span>
                                <span class="font-mono text-[8.5px] font-bold tracking-[0.08em] uppercase py-[2px] px-1.5 rounded-chip bg-surface-3 text-fg-3 flex-shrink-0" x-text="node.type ?? '—'"></span>
                                <span x-show="node.recently_rebooted" class="font-mono text-[8px] font-bold tracking-[0.06em] uppercase py-px px-1 rounded-chip flex-shrink-0" style="color: var(--warn); background: color-mix(in srgb, var(--warn) 14%, transparent)">rebooted</span>
                            </span>
                            <span class="inline-flex items-center gap-1.5 font-mono text-[10px] font-bold tracking-[0.07em] uppercase flex-shrink-0" :style="`color: ${statusMeta(node.status).color}`">
                                <span class="w-[6px] h-[6px] rounded-chip" :class="node.status === 'online' && 'animate-pulse'" :style="`background: ${statusMeta(node.status).color}`"></span>
                                <span x-text="statusMeta(node.status).label"></span>
                            </span>
                        </div>

                        {{-- ip + allowlist + copy --}}
                        <div class="flex items-center gap-2.5">
                            <span class="font-mono text-[12px] font-semibold tabular-nums text-fg-1 tracking-[0.02em]" x-text="node.ip_address ?? '—'"></span>
                            <span x-show="isAllowlisted(node)" class="font-mono text-[8.5px] font-bold tracking-[0.06em] uppercase text-pnlup">Allowlisted</span>
                            <button type="button" x-show="node.ip_address" @click="copyIp(node)"
                                    :style="copied === node.hostname ? 'color: var(--pnl-up-fg); border-color: color-mix(in srgb, var(--pnl-up-fg) 40%, transparent)' : ''"
                                    class="ml-auto appearance-none cursor-pointer inline-flex items-center gap-1.5 rounded-[7px] border border-line bg-surface-3 text-fg-2 font-mono text-[10px] font-semibold tracking-[0.04em] transition-colors duration-fast hover:border-line-strong hover:text-fg-1 h-[24px] px-2">
                                <span x-show="copied !== node.hostname"><x-feathericon-copy class="w-[12px] h-[12px]" stroke-width="1.75"/></span>
                                <span x-show="copied === node.hostname" x-cloak><x-feathericon-check class="w-[12px] h-[12px]" stroke-width="2"/></span>
                                <span x-text="copied === node.hostname ? 'Copied' : (copyFailed === node.hostname ? 'Copy failed' : 'Copy')"></span>
                            </button>
                        </div>

                        {{-- vitals --}}
                        <div class="grid grid-cols-3 gap-3">
                            <template x-for="metric in [['CPU', node.cpu], ['MEM', node.ram], ['DISK', node.disk]]" :key="metric[0]">
                                <div class="flex flex-col gap-1">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="font-mono text-[9px] tracking-[0.08em] uppercase text-fg-mute" x-text="metric[0]"></span>
                                        <span class="font-mono text-[11px] font-semibold tabular-nums"
                                              :style="`color: ${metric[1]?.percent >= 75 ? barColor(metric[1].percent) : 'var(--fg-2)'}`"
                                              x-text="metric[1]?.percent != null ? metric[1].percent + '%' : '—'"></span>
                                    </div>
                                    <div class="h-[4px] rounded-chip bg-surface-3 overflow-hidden"><div class="h-full rounded-chip transition-[width] duration-base" :style="`width: ${metric[1]?.percent ?? 0}%; background: ${barColor(metric[1]?.percent ?? 0)}`"></div></div>
                                </div>
                            </template>
                        </div>

                        {{-- footer: services | uptime + last sync --}}
                        <div class="flex items-center gap-3 pt-2.5 border-t border-line-soft">
                            <x-system.service-dots empty="no services" class="min-h-[13px]"/>
                            <span class="ml-auto font-mono text-[10px] text-fg-mute tracking-[0.04em] uppercase whitespace-nowrap">
                                up <span class="text-fg-2 font-semibold tabular-nums" x-text="uptimeHuman(node.uptime_seconds)"></span>
                                · sync <span class="text-fg-2 font-semibold tabular-nums" x-text="node.status === 'missing' ? '—' : ageHuman(node.age_seconds)"></span>
                            </span>
                        </div>
                        <div x-show="serverIssues(node).length > 0" x-cloak class="flex flex-col gap-1.5 pt-2.5 border-t border-line-soft">
                            <template x-for="issue in serverIssues(node)" :key="issue.key">
                                <div class="flex items-start gap-2 font-mono text-[10px] font-semibold tracking-[0.02em]" :style="`color: ${issue.color}`">
                                    <x-feathericon-alert-triangle class="w-3 h-3 mt-px flex-shrink-0" stroke-width="2"/>
                                    <span x-text="issue.message"></span>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>
            </div>
        </div>
    </div>
</x-app-layout>
