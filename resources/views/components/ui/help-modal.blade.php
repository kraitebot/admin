{{--
    Global help/explainer modal. Rendered ONCE by the app layout and driven by
    the `help` Alpine store (resources/js/app.js) — so any `<x-ui.help-dot>` on
    any page can open it with no per-page boilerplate.
--}}
<div x-data>
    <x-ui.modal show="$store.help.open" close="$store.help.close()" title-id="help-modal-title" title-expr="$store.help.title">
        <x-slot:icon>
            <span class="w-[28px] h-[28px] rounded-control flex items-center justify-center flex-shrink-0" style="background: color-mix(in srgb, var(--accent) 14%, transparent); color: var(--accent)">
                <x-feathericon-help-circle class="w-[16px] h-[16px]" stroke-width="1.75"/>
            </span>
        </x-slot:icon>
        <div class="p-5 max-h-[60vh] overflow-y-auto" x-html="$store.help.renderMd($store.help.body)"></div>
    </x-ui.modal>
</div>
