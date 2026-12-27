@php
    // Positions — REAL DATA (DB), rendered server-side from
    // PositionsController::index ($positions, $closed, $details). NOT wired:
    //  - Liq price (exchange-only) shows "—"
    //  - the DB-vs-exchange reconcile sub-row (live data() endpoint) is omitted
    //  - the "All accounts" picker is display-only (positions already span all
    //    of the user's accounts); per-account filtering isn't wired yet
    // ---- formatters (shared with partials.position-detail) ----
    $num = \App\Support\PositionFormat::num(...);
    $usd0 = \App\Support\PositionFormat::usd0(...);
    $usdSigned = \App\Support\PositionFormat::usdSigned(...);
    $pctSigned = \App\Support\PositionFormat::pctSigned(...);
    $tone = \App\Support\PositionFormat::tone(...);
    $fmtAge = \App\Support\PositionFormat::age(...);
    $fmtTime = \App\Support\PositionFormat::time(...);

    // close-reason metadata
    $reasonMeta = [
        'tp'     => ['label' => 'TP HIT', 'color' => 'var(--pnl-up-fg)'],
        'stop'   => ['label' => 'STOP',   'color' => 'var(--pnl-down-fg)'],
        'manual' => ['label' => 'MANUAL', 'color' => 'var(--fg-mute)'],
        'regime' => ['label' => 'REGIME', 'color' => 'var(--bsi-blackswan)'],
    ];

    $closedPer = 6;

    // shared row cell class strings (color applied per cell to avoid conflicts)
    $tdNum = 'py-[12px] px-3 border-b border-line-soft whitespace-nowrap tabular-nums font-mono text-[12.5px] text-left';
    $tdNumClosed = 'py-[11px] px-3 border-b border-line-soft whitespace-nowrap tabular-nums font-mono text-[12.5px] text-left';
@endphp

<x-app-layout active="positions" :title="'Kraite — Positions'">

    {{-- State and helpers live in resources/js/pages/account-positions.js --}}

    <div data-positions-page x-data="positionsRefresh('{{ route('accounts.positions') }}', '{{ route('accounts.positions.data') }}', @js($accounts->pluck('id')->values()))"
         @positions-reconcile.window="reconcile()">

    {{-- ===================== PAGE HEADER ===================== --}}
    <div class="flex items-end justify-between gap-5 pb-5 mb-6 border-b border-line max-[820px]:flex-col max-[820px]:items-start">
        <div>
            <div class="font-mono text-[11px] font-medium tracking-[0.12em] uppercase text-fg-3 mb-2 flex items-center gap-2">
                <x-feathericon-layers class="w-[13px] h-[13px]" stroke-width="1.75"/>PORTFOLIO
            </div>
            <h1 class="font-sans font-bold text-[28px] tracking-[-0.02em] text-fg-1 leading-[1.1] max-[640px]:text-[24px]">Positions</h1>
            <div class="text-[13px] text-fg-3 mt-1.5">{{ $noPositions ? 'Full lifecycle — no positions opened or closed yet on this account.' : 'Full lifecycle — open positions, realized history, and per-market detail.' }}</div>
        </div>
        <div class="flex items-center gap-3 flex-shrink-0 max-[820px]:flex-wrap max-[820px]:gap-y-2.5">
            {{-- live reconcile status (5-min DB↔exchange check) --}}
            <span x-show="$store.reconcile && ($store.reconcile.lastAt || $store.reconcile.checking)" x-cloak
                  class="inline-flex items-center gap-[7px] font-mono text-[10.5px] tracking-[0.04em]"
                  :class="reconcileStatus($store.reconcile).tone === 'warn' ? 'text-warn' : 'text-fg-mute'">
                <template x-if="$store.reconcile?.checking">
                    <span class="inline-flex items-center gap-[6px]"><span class="w-1.5 h-1.5 rounded-chip animate-pulse-soft" style="background: var(--info)"></span>Reconciling…</span>
                </template>
                <template x-if="!$store.reconcile?.checking">
                    <span class="inline-flex items-center gap-[6px]">
                        <span class="w-1.5 h-1.5 rounded-chip" :style="`background: ${({ ok: 'var(--pnl-up-fg)', warn: 'var(--warn)', mute: 'var(--fg-mute)' })[reconcileStatus($store.reconcile).tone]}`"></span>
                        <span x-text="reconcileStatus($store.reconcile).text"></span>
                        {{-- age of the engine's exchange snapshot the comparison ran against --}}
                        <span x-show="$store.reconcile?.asOfSeconds !== null" class="text-fg-mute"
                              x-text="'· exchange picture ' + ($store.reconcile.asOfSeconds < 60 ? $store.reconcile.asOfSeconds + 's' : Math.floor($store.reconcile.asOfSeconds / 60) + 'm') + ' old'"></span>
                    </span>
                </template>
            </span>
            <span x-show="stale" x-cloak role="status" class="inline-flex items-center gap-[6px] font-mono text-[10.5px] tracking-[0.04em] text-warn">
                <span class="w-1.5 h-1.5 rounded-chip" style="background: var(--warn)"></span>Could not refresh — showing older data
            </span>
            <button type="button" @click="refresh()" :disabled="spinning"
                    class="appearance-none font-sans font-semibold rounded-control border cursor-pointer inline-flex items-center gap-[7px] whitespace-nowrap transition-colors duration-fast ease-out active:translate-y-px h-[34px] px-3 text-[12px] bg-transparent text-fg-1 border-line-strong hover:bg-hover disabled:opacity-60">
                <x-feathericon-refresh-cw class="w-[15px] h-[15px]" stroke-width="1.75" ::class="spinning ? 'animate-spin' : ''"/>Sync
            </button>
        </div>
    </div>

    @if($noPositions)
        {{-- first-run empty state: this account has never traded --}}
        <div class="flex flex-col items-center justify-center text-center py-[110px] px-5 border border-dashed border-line rounded-surface bg-surface">
            <div class="w-14 h-14 rounded-control border border-line flex items-center justify-center text-fg-mute mb-5">
                <x-feathericon-layers class="w-[26px] h-[26px]" stroke-width="1.75"/>
            </div>
            <h4 class="font-sans font-semibold text-[22px] text-fg-1 leading-[1.2] tracking-[-0.01em] mb-2">No positions yet</h4>
            <p class="text-[14px] text-fg-3 max-w-[460px] leading-[1.5]">This account hasn't opened or closed a single position. The moment the engine takes its first trade, open positions and realized history will populate here.</p>
        </div>
    @else
    {{-- auto-refreshable region: swapped wholesale on each 10s sync --}}
    <div id="posContent" x-ref="content">
    {{-- ===================== AGGREGATE SUMMARY STRIP ===================== --}}
    <div class="card flex items-stretch mb-7 max-[900px]:flex-wrap">
        @foreach($aggCells as $i => $c)
            <div class="flex-1 min-w-[150px] py-[15px] px-5 flex flex-col gap-1.5 {{ $i ? 'border-l border-line-soft max-[900px]:border-l-0' : '' }}{{ $i >= 3 ? ' max-[900px]:border-t max-[900px]:border-line-soft' : '' }}">
                <span class="font-mono text-[9.5px] font-medium tracking-[0.1em] uppercase text-fg-mute">{{ $c['label'] }}</span>
                <span class="font-mono text-[22px] font-semibold leading-none tabular-nums tracking-[-0.02em] {{ $c['tone'] === 'up' ? 'text-pnlup' : ($c['tone'] === 'down' ? 'text-pnldown' : 'text-fg-1') }}">{{ $c['value'] }}</span>
                <span class="font-mono text-[9.5px] tracking-[0.06em] text-fg-mute">{{ $c['sub'] }}</span>
            </div>
        @endforeach
    </div>

    {{-- ===================== OPEN POSITIONS ===================== --}}
    <section class="mb-8" x-data="posTable({ key: 'open', sortKey: 'notional' })">
        <div class="flex items-end justify-between gap-4 mb-4 max-[640px]:flex-col max-[640px]:items-start">
            <div>
                <div class="font-sans font-semibold text-[16px] text-fg-1 flex items-center gap-[9px]">
                    <x-feathericon-layers class="w-[17px] h-[17px] text-fg-3" stroke-width="1.75"/>Open positions
                </div>
                <div class="text-[12.5px] text-fg-3 mt-1" x-text="count + ' managed across the lifecycle · click any row for detail'">{{ count($positions) }} managed across the lifecycle · click any row for detail</div>
            </div>
            <div class="flex items-center gap-4 flex-shrink-0 max-[640px]:w-full max-[640px]:flex-wrap max-[640px]:gap-y-2.5">
                @include('partials.segmented', ['options' => ['ALL', 'LONG', 'SHORT']])
                {{-- Display only: positions already span all of the trader's accounts. --}}
                <span class="inline-flex items-center gap-[9px] h-[34px] border border-line rounded-control bg-surface px-3 text-[12.5px] text-fg-2 max-w-[280px] max-[640px]:max-w-none max-[640px]:flex-1">
                    <span class="w-[7px] h-[7px] rounded-chip bg-green-500 flex-shrink-0"></span>
                    <span class="whitespace-nowrap overflow-hidden text-ellipsis">All accounts</span>
                </span>
            </div>
        </div>

        <div class="card overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full border-collapse min-w-[920px]" x-ref="table">
                    <thead>
                        <tr>
                            @include('partials.sort-th', ['id' => 'sym',      'label' => 'Market',   'w' => '200px'])
                            @include('partials.sort-th', ['id' => 'side',     'label' => 'Side',     'w' => null])
                            @include('partials.sort-th', ['id' => 'entry',    'label' => 'Entry',    'w' => null])
                            @include('partials.sort-th', ['id' => 'mark',     'label' => 'Mark',     'w' => null])
                            @include('partials.sort-th', ['id' => 'liq',      'label' => 'Liq.',     'w' => null])
                            @include('partials.sort-th', ['id' => 'notional', 'label' => 'Notional', 'w' => null])
                            @include('partials.sort-th', ['id' => 'margin',   'label' => 'Margin',   'w' => null])
                            @include('partials.sort-th', ['id' => 'pnl',      'label' => 'P&L',      'w' => null])
                            @include('partials.sort-th', ['id' => 'roe',      'label' => 'ROE',      'w' => null])
                            @include('partials.sort-th', ['id' => 'age',      'label' => 'Age',      'w' => null])
                            <th class="w-9 bg-accent"></th>
                        </tr>
                    </thead>
                    @foreach($positions as $p)
                        @php $d = $details[$p['rowId']]; @endphp
                        <tbody data-row
                               data-pid="{{ $p['rowId'] }}"
                               data-side="{{ strtoupper($p['side']) }}"
                               data-s-sym="{{ $p['sym'] }}"
                               data-s-side="{{ $p['side'] === 'long' ? 1 : 0 }}"
                               data-s-entry="{{ $num($p['open']) }}"
                               data-s-mark="{{ $num($p['mark']) }}"
                               data-s-liq="{{ $num($p['liq']) }}"
                               data-s-notional="{{ $p['notional'] }}"
                               data-s-margin="{{ $p['margin'] }}"
                               data-s-pnl="{{ $p['pnl'] }}"
                               data-s-roe="{{ $p['roe'] }}"
                               data-s-age="{{ $p['ageH'] }}">
                            <tr @click="toggle({{ $p['rowId'] }})"
                                tabindex="0"
                                @keydown.enter.self="toggle({{ $p['rowId'] }})"
                                @keydown.space.self.prevent="toggle({{ $p['rowId'] }})"
                                :class="(open === {{ $p['rowId'] }} || $store.reconcile.drift[{{ $p['rowId'] }}]) ? 'bg-hover' : ''"
                                :style="$store.reconcile.drift[{{ $p['rowId'] }}] ? 'box-shadow: inset 3px 0 0 var(--warn)' : ''"
                                class="align-middle cursor-pointer transition-colors duration-fast ease-out hover:bg-hover">
                                <td class="py-[12px] pl-5 pr-3 border-b border-line-soft">
                                    <div class="flex items-center gap-2.5 min-w-0">
                                        <span class="w-[26px] h-[26px] rounded-full flex items-center justify-center flex-shrink-0 overflow-hidden bg-surface-3 font-mono font-bold text-[10px] text-fg-2">
                                            @if($p['icon'])<img src="{{ $p['icon'] }}" alt="{{ $p['sym'] }}" class="block w-full h-full object-cover"/>@else{{ mb_substr($p['sym'], 0, 1) }}@endif
                                        </span>
                                        <div class="flex flex-col leading-[1.2] min-w-0">
                                            <span class="font-sans font-bold text-[13px] text-fg-1 tracking-[-0.01em] whitespace-nowrap">{{ $p['market'] }}</span>
                                            <span class="text-[11px] text-fg-mute whitespace-nowrap overflow-hidden text-ellipsis">{{ $p['name'] }}</span>
                                        </div>
                                        @if(($p['status'] ?? null) === 'opening')
                                            <span class="font-mono text-[8.5px] font-bold tracking-[0.08em] uppercase text-fg-3 bg-surface-3 rounded-chip py-0.5 px-1.5">OPENING</span>
                                        @endif
                                        @if(($p['status'] ?? null) === 'waped')
                                            <span class="font-mono text-[8.5px] font-bold tracking-[0.08em] uppercase text-warn rounded-chip py-0.5 px-1.5" style="background: color-mix(in srgb, var(--warn) 16%, transparent);">WAP'D</span>
                                        @endif
                                        {{-- live reconcile: DB ↔ exchange mismatch on this position --}}
                                        <span x-show="$store.reconcile.drift[{{ $p['rowId'] }}]" x-cloak class="inline-flex items-center text-warn flex-shrink-0" title="Out of sync with the exchange">
                                            <x-feathericon-alert-triangle class="w-[14px] h-[14px]" stroke-width="2"/>
                                        </span>
                                    </div>
                                </td>
                                <td class="py-[12px] px-3 border-b border-line-soft text-left">@include('partials.side-tag', ['side' => $p['side'], 'lev' => $p['lev']])</td>
                                <td class="{{ $tdNum }} text-fg-1">{{ $p['open'] }}</td>
                                <td class="{{ $tdNum }} text-fg-1">{{ $p['mark'] }}</td>
                                <td class="{{ $tdNum }} text-warn">{{ $p['liq'] }}</td>
                                <td class="{{ $tdNum }} text-fg-1">{{ $usd0($p['notional']) }}</td>
                                <td class="{{ $tdNum }} text-fg-3">{{ $usd0($p['margin']) }}</td>
                                <td class="{{ $tdNum }} font-semibold {{ $tone($p['pnl']) }}">{{ $usdSigned($p['pnl']) }}</td>
                                <td class="{{ $tdNum }} font-semibold {{ $tone($p['roe']) }}">{{ $pctSigned($p['roe']) }}</td>
                                <td class="{{ $tdNum }} text-fg-3">{{ $fmtAge($p['ageH']) }}</td>
                                <td class="py-[12px] pr-5 pl-1 border-b border-line-soft text-center">
                                    <span class="inline-flex text-fg-mute transition-transform duration-fast ease-out"
                                          :style="(open === {{ $p['rowId'] }} || $store.reconcile.drift[{{ $p['rowId'] }}]) ? 'transform: rotate(180deg)' : ''">
                                        <x-feathericon-chevron-down class="w-4 h-4" stroke-width="1.75"/>
                                    </span>
                                </td>
                            </tr>
                            <tr :aria-hidden="!(open === {{ $p['rowId'] }} || $store.reconcile.drift[{{ $p['rowId'] }}])">
                                <td colspan="11" class="p-0 border-0">
                                    <div x-show="open === {{ $p['rowId'] }} || $store.reconcile.drift[{{ $p['rowId'] }}]" x-collapse.duration.360ms x-cloak>
                                        @include('partials.position-detail', ['p' => $p, 'd' => $d])
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    @endforeach
                </table>
            </div>
            <div class="py-3 px-5 border-t border-line-soft flex items-center justify-between gap-3">
                <span class="font-mono tabular-nums text-[11px] text-fg-mute" x-text="count + ' OPEN'">{{ count($positions) }} OPEN</span>
                <span class="font-mono text-[11px] text-fg-mute tracking-[0.04em] inline-flex items-center gap-[7px]"><span class="w-1.5 h-1.5 rounded-chip" :style="`background: ${stale ? 'var(--warn)' : 'var(--pnl-up-fg)'}`"></span><span x-text="stale ? 'NOT UPDATING' : 'LIVE · SYNC 10s'">LIVE · SYNC 10s</span></span>
            </div>
        </div>
    </section>

    {{-- Section separator between open and history --}}
    <div class="flex items-center gap-4 my-7" role="separator" aria-label="History">
        <span class="h-px flex-1 bg-line"></span>
        <span class="font-mono text-[10px] font-medium tracking-[0.14em] uppercase text-fg-mute flex items-center gap-[7px] whitespace-nowrap">
            <x-feathericon-clock class="w-[13px] h-[13px]" stroke-width="1.75"/>History
        </span>
        <span class="h-px flex-1 bg-line"></span>
    </div>

    {{-- ===================== CLOSED POSITIONS ===================== --}}
    <section x-data="posTable({ key: 'closed', sortKey: 'pnl', per: {{ $closedPer }} })">
        <div class="flex items-end justify-between gap-4 mb-4 max-[640px]:flex-col max-[640px]:items-start">
            <div>
                <div class="font-sans font-semibold text-[16px] text-fg-1 flex items-center gap-[9px]">
                    <x-feathericon-clock class="w-[17px] h-[17px] text-fg-3" stroke-width="1.75"/>Closed positions
                </div>
                <div class="text-[12.5px] text-fg-3 mt-1">Realized over the last 48 hours · click any row for detail</div>
            </div>
            <div class="flex items-center gap-3 flex-shrink-0 max-[640px]:w-full max-[640px]:flex-wrap max-[640px]:gap-y-2.5">
                {{-- Position search. Filters the same row set the segmented
                     control and the pager work on, so page counts follow.
                     Icon, field and clear button share one flex row rather
                     than being positioned over the input — a `type="search"`
                     field also brought its own browser clear widget next to
                     ours, which differed per browser. --}}
                <div class="h-[34px] w-[200px] max-[640px]:w-full inline-flex items-center gap-2 bg-surface border border-line rounded-control px-[10px] transition-colors duration-fast ease-out focus-within:border-accent">
                    <x-feathericon-search class="w-[13px] h-[13px] text-fg-mute flex-shrink-0" stroke-width="1.75"/>
                    <input type="text" autocomplete="off" aria-label="Search closed positions"
                           placeholder="Search positions…"
                           x-model="query"
                           @keydown.escape="clearQuery()"
                           class="flex-1 min-w-0 bg-transparent border-0 p-0 outline-none font-mono text-[11px] leading-none text-fg-1 placeholder:text-fg-mute"/>
                    <button type="button" x-show="query !== ''" x-cloak @click="clearQuery()" aria-label="Clear search"
                            class="appearance-none bg-transparent border-0 p-0 flex-shrink-0 inline-flex items-center cursor-pointer text-fg-mute hover:text-fg-1">
                        <x-feathericon-x class="w-[13px] h-[13px]" stroke-width="2"/>
                    </button>
                </div>
                @include('partials.segmented', ['options' => ['ALL', 'LONG', 'SHORT']])
            </div>
        </div>

        <div class="card overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full border-collapse min-w-[860px]" x-ref="table">
                    <thead>
                        <tr>
                            @include('partials.sort-th', ['id' => 'sym',    'label' => 'Market',       'w' => '200px'])
                            @include('partials.sort-th', ['id' => 'side',   'label' => 'Side',         'w' => null])
                            @include('partials.sort-th', ['id' => 'entry',  'label' => 'Entry',        'w' => null])
                            @include('partials.sort-th', ['id' => 'exit',   'label' => 'Exit',         'w' => null])
                            @include('partials.sort-th', ['id' => 'dur',    'label' => 'Held',         'w' => null])
                            @include('partials.sort-th', ['id' => 'pnl',    'label' => 'Realized P&L', 'w' => null])
                            @include('partials.sort-th', ['id' => 'roe',    'label' => 'ROE',          'w' => null])
                            @include('partials.sort-th', ['id' => 'reason', 'label' => 'Closed',       'w' => null])
                            <th class="w-9 bg-accent"></th>
                        </tr>
                    </thead>
                    @foreach($closed as $i => $p)
                        @php
                            $d = $details[$p['rowId']];
                            $rm = $reasonMeta[$p['reason']] ?? $reasonMeta['manual'];
                        @endphp
                        <tbody data-row
                               data-pid="{{ $p['rowId'] }}"
                               data-side="{{ strtoupper($p['side']) }}"
                               data-s-sym="{{ $p['sym'] }}"
                               data-s-side="{{ $p['side'] === 'long' ? 1 : 0 }}"
                               data-s-entry="{{ $num($p['entry']) }}"
                               data-s-exit="{{ $num($p['exit']) }}"
                               data-s-pnl="{{ $p['pnl'] }}"
                               data-s-roe="{{ $p['roe'] }}"
                               data-s-dur="{{ $p['durH'] }}"
                               data-s-reason="{{ $p['reason'] }}"
                               @if($i >= $closedPer) style="display: none;" @endif>
                            <tr @click="toggle({{ $p['rowId'] }})"
                                tabindex="0"
                                @keydown.enter.self="toggle({{ $p['rowId'] }})"
                                @keydown.space.self.prevent="toggle({{ $p['rowId'] }})"
                                :class="open === {{ $p['rowId'] }} ? 'bg-hover' : ''"
                                class="align-middle cursor-pointer transition-colors duration-fast ease-out hover:bg-hover">
                                <td class="py-[11px] pl-5 pr-3 border-b border-line-soft">
                                    <div class="flex items-center gap-2.5">
                                        <span class="w-6 h-6 rounded-full flex items-center justify-center flex-shrink-0 overflow-hidden bg-surface-3 font-mono font-bold text-[10px] text-fg-2">
                                            @if($p['icon'])<img src="{{ $p['icon'] }}" alt="{{ $p['sym'] }}" class="block w-full h-full object-cover"/>@else{{ mb_substr($p['sym'], 0, 1) }}@endif
                                        </span>
                                        <div class="flex flex-col leading-[1.2]">
                                            <span class="font-sans font-bold text-[12.5px] text-fg-1 tracking-[-0.01em] whitespace-nowrap">{{ $p['sym'] }}-PERP</span>
                                            <span class="text-[10.5px] text-fg-mute">closed {{ $p['closedAgo'] }} ago</span>
                                        </div>
                                    </div>
                                </td>
                                <td class="py-[11px] px-3 border-b border-line-soft text-left">@include('partials.side-tag', ['side' => $p['side'], 'lev' => $p['lev']])</td>
                                <td class="{{ $tdNumClosed }} text-fg-3">{{ $p['entry'] }}</td>
                                <td class="{{ $tdNumClosed }} text-fg-1">{{ $p['exit'] }}</td>
                                <td class="{{ $tdNumClosed }} text-fg-3">{{ $fmtAge($p['durH']) }}</td>
                                <td class="{{ $tdNumClosed }} font-semibold {{ $tone($p['pnl']) }}">{{ $usdSigned($p['pnl']) }}</td>
                                <td class="{{ $tdNumClosed }} font-semibold {{ $tone($p['roe']) }}">{{ $pctSigned($p['roe']) }}</td>
                                <td class="py-[11px] px-3 border-b border-line-soft text-left">
                                    <span class="inline-flex items-center gap-[6px] font-mono text-[9.5px] font-bold tracking-[0.08em] uppercase rounded-chip py-[3px] px-2 whitespace-nowrap"
                                          style="color: {{ $rm['color'] }}; background: color-mix(in srgb, {{ $rm['color'] }} 13%, transparent);">
                                        <span class="w-1.5 h-1.5 rounded-chip" style="background: {{ $rm['color'] }};"></span>{{ $rm['label'] }}
                                    </span>
                                </td>
                                <td class="py-[11px] pr-5 pl-1 border-b border-line-soft text-center">
                                    <span class="inline-flex text-fg-mute transition-transform duration-fast ease-out"
                                          :style="open === {{ $p['rowId'] }} ? 'transform: rotate(180deg)' : ''">
                                        <x-feathericon-chevron-down class="w-4 h-4" stroke-width="1.75"/>
                                    </span>
                                </td>
                            </tr>
                            <tr :aria-hidden="open !== {{ $p['rowId'] }}">
                                <td colspan="9" class="p-0 border-0">
                                    <div x-show="open === {{ $p['rowId'] }}" x-collapse.duration.360ms x-cloak>
                                        @include('partials.position-detail', ['p' => $p, 'd' => $d])
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    @endforeach
                </table>
            </div>
            {{-- A search that matches nothing must say so; an empty table with
                 a pager reads as a loading failure. --}}
            <div x-show="count === 0" x-cloak class="py-10 text-center border-t border-line-soft">
                <div class="font-sans text-[13.5px] font-semibold text-fg-1 mb-1">No closed position matches that.</div>
                <div class="font-mono text-[11px] text-fg-mute">
                    Nothing in the last 48 hours for <span class="text-fg-2" x-text="query.trim() === '' ? 'this filter' : `“${query.trim()}”`"></span>.
                </div>
            </div>

            <div class="py-3 px-5 border-t border-line-soft flex items-center justify-between gap-3">
                <span class="font-mono tabular-nums text-[11px] text-fg-mute" x-text="count + ' CLOSED · 48H WINDOW' + (query.trim() === '' ? '' : ' · FILTERED')">{{ count($closed) }} CLOSED · 48H WINDOW</span>
                {{-- Numbered pager --}}
                <div class="flex items-center gap-1.5" x-show="pageCount > 1">
                    <button type="button" :disabled="page === 0" @click="setPage(Math.max(0, page - 1))" aria-label="Previous page"
                            class="appearance-none cursor-pointer w-[26px] h-[26px] inline-flex items-center justify-center rounded-control border border-line bg-surface text-fg-2 transition-colors duration-fast ease-out hover:border-line-strong hover:text-fg-1 disabled:opacity-35 disabled:cursor-not-allowed disabled:hover:border-line disabled:hover:text-fg-2">
                        <x-feathericon-chevron-left class="w-3.5 h-3.5" stroke-width="1.75"/>
                    </button>
                    <template x-for="i in pageCount" :key="i">
                        <button type="button" @click="setPage(i - 1)" :aria-current="page === i - 1" :aria-label="'Page ' + i"
                                :class="page === i - 1 ? 'border-accent bg-accent text-accent-on' : 'border-line bg-surface text-fg-3 hover:text-fg-1 hover:border-line-strong'"
                                class="appearance-none cursor-pointer w-[26px] h-[26px] inline-flex items-center justify-center rounded-control font-mono text-[11px] font-semibold tabular-nums border transition-colors duration-fast ease-out"
                                x-text="i"></button>
                    </template>
                    <button type="button" :disabled="page === pageCount - 1" @click="setPage(Math.min(pageCount - 1, page + 1))" aria-label="Next page"
                            class="appearance-none cursor-pointer w-[26px] h-[26px] inline-flex items-center justify-center rounded-control border border-line bg-surface text-fg-2 transition-colors duration-fast ease-out hover:border-line-strong hover:text-fg-1 disabled:opacity-35 disabled:cursor-not-allowed disabled:hover:border-line disabled:hover:text-fg-2">
                        <x-feathericon-chevron-right class="w-3.5 h-3.5" stroke-width="1.75"/>
                    </button>
                </div>
                {{-- Placeholder: there is no full-history page yet, so it must not look clickable. --}}
                <span class="text-[12px] font-sans font-semibold text-fg-mute inline-flex items-center gap-[5px]" title="Not available yet">Full history <x-feathericon-arrow-right class="w-[13px] h-[13px]" stroke-width="1.75"/></span>
            </div>
        </div>
    </section>
    </div>{{-- /#posContent --}}
    @endif

    </div>{{-- /positionsRefresh --}}

    </x-app-layout>
