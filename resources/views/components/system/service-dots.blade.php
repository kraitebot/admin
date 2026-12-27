{{-- One dot per supervised service of the `node` in the surrounding Alpine scope; hover for name and state. --}}
@props(['empty' => '—'])
<div {{ $attributes->merge(['class' => 'flex items-center gap-[6px] flex-wrap']) }}>
    <span x-show="unitList(node.units).length === 0" class="font-mono text-[10px] text-fg-mute">{{ $empty }}</span>
    <template x-for="u in unitList(node.units)" :key="u.name">
        <span class="relative group inline-flex items-center justify-center w-[13px] h-[13px] cursor-default rounded-chip focus-visible:outline focus-visible:outline-2 focus-visible:outline-[var(--accent)]"
              tabindex="0" role="img" :aria-label="`${u.name}: ${u.state}`">
            <span class="w-[7px] h-[7px] rounded-chip flex-shrink-0 transition-transform duration-fast group-hover:scale-150" :style="`background: ${unitOk(u.state) ? 'var(--pnl-up-fg)' : 'var(--danger)'}`"></span>
            <div class="absolute bottom-[calc(100%+6px)] left-1/2 -translate-x-1/2 z-50 hidden group-hover:block group-focus-visible:block whitespace-nowrap bg-surface border border-line-strong rounded-control shadow-3 px-2.5 py-1.5 pointer-events-none">
                <div class="font-mono text-[10px] font-bold text-fg-1 flex items-center gap-1.5">
                    <span class="w-[6px] h-[6px] rounded-chip flex-shrink-0" :style="`background: ${unitOk(u.state) ? 'var(--pnl-up-fg)' : 'var(--danger)'}`"></span>
                    <span x-text="u.name"></span>
                </div>
                <div class="font-mono text-[9px] tracking-[0.06em] uppercase mt-0.5" :style="`color: ${unitOk(u.state) ? 'var(--pnl-up-fg)' : 'var(--danger)'}`" x-text="u.state"></div>
            </div>
        </span>
    </template>
</div>
