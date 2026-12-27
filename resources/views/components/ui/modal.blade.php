{{--
    Dialog shell: dimmed blurred backdrop, card with a title band and a close
    button. Focus stays inside while open and returns to the control that
    opened it.
    Props: show (Alpine bool expression), close (Alpine statement), titleId,
    titleExpr (Alpine expression, for a title that changes), title (fixed text).
    Slots: icon (the badge before the title), default (the body).

    Uses x-show (not x-if) so Alpine's transitions run on BOTH enter and leave.

    Blur is set inline, not via Tailwind's `backdrop-blur-*` utility: this build
    doesn't emit the companion `--tw-backdrop-*` defaults, so that utility's
    backdrop-filter var-chain is invalid and Safari drops it (only the dim
    shows). An explicit filter always applies.
--}}
@props([
    'show',
    'close',
    'titleId',
    'title' => null,
    'titleExpr' => null,
    'icon' => null,
])
<div x-show="{{ $show }}"
     x-cloak
     x-transition.opacity.duration.200ms
     class="fixed inset-0 z-[80] flex items-center justify-center p-4"
     style="background: rgba(0,0,0,0.45); backdrop-filter: blur(6px); -webkit-backdrop-filter: blur(6px);"
     x-on:mousedown="{{ $close }}" x-on:keydown.escape.window="{{ $close }}">
    <div role="dialog" aria-modal="true" aria-labelledby="{{ $titleId }}" x-trap="{{ $show }}"
         {{ $attributes->class('w-[480px] max-w-full bg-surface border border-line-strong rounded-control shadow-3 overflow-hidden') }}
         x-on:mousedown.stop>
        <div class="flex items-center gap-2.5 py-3 px-5 bg-surface-2 border-b border-line-soft">
            {{ $icon }}
            <h4 id="{{ $titleId }}" class="font-sans font-bold text-[15px] text-fg-1"@if($titleExpr) x-text="{{ $titleExpr }}"@endif>{{ $title }}</h4>
            <button type="button" aria-label="Close" x-on:click="{{ $close }}" class="appearance-none bg-transparent border-0 p-0 ml-auto w-[28px] h-[28px] rounded-control inline-flex items-center justify-center text-fg-mute hover:text-fg-1 hover:bg-hover transition-colors duration-fast cursor-pointer">
                <x-feathericon-x class="w-4 h-4" stroke-width="2"/>
            </button>
        </div>
        {{ $slot }}
    </div>
</div>
