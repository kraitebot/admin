@props([
    'active' => 'dashboard',
])
@php
    // Surface follows the route group, not the host: any `system.*` route is
    // the sysadmin console and swaps the whole UI to staff-mode violet via
    // data-surface; every other route is the trader surface. EnsureAdmin gates
    // the `system.*` group on is_admin, so data-surface=console ⇔ a sysadmin
    // is looking at it.
    $surface = request()->routeIs('system.*') ? 'console' : 'trader';
@endphp
<!DOCTYPE html>
<html lang="en" data-theme="dark" data-surface="{{ $surface }}">
<head>
    <meta charset="UTF-8"/>
    <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
    <title>{{ $title ?? 'Kraite — Admin' }}</title>
    <link rel="icon" href="{{ asset('svg/snake-green.svg') }}"/>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
<div data-shell-grid
     class="grid grid-cols-[112px_1fr] grid-rows-[minmax(0,1fr)_auto] h-screen w-screen bg-black text-ink-9 font-sans max-[640px]:grid-cols-[1fr]"
     data-density="compact">

    {{-- Raw x-persist divs, NOT the @persist directive — the directive
         compiles to forceAssetInjection(), which overrides
         livewire.inject_assets=false and loads a SECOND Livewire+Alpine
         alongside the Vite bundle (two instances then fight over the
         rail's data-current state). The runtime handles the x-persist
         attribute itself; the directive only adds the force-inject. --}}
    <div x-persist="rail" class="contents">
        <x-rail :active="$active"/>
    </div>

    <div data-shell-main
         class="flex flex-col min-w-0 min-h-0 bg-[#07090b]"
         {{-- Pages read `contentDark` from here; the value itself lives in the theme store. --}}
         x-data="{ get contentDark() { return this.$store.theme.contentDark } }">

        <div x-persist="top-bar" class="contents">
            <x-top-bar/>
        </div>

        <div class="content flex-1 min-h-0 overflow-y-auto bg-canvas text-fg rounded-t-2xl relative z-[2] max-[640px]:rounded-t-xl"
             :data-theme="contentDark ? 'dark' : 'light'">
            <div class="max-w-wide mx-auto pt-6 px-8 pb-12 max-[640px]:pt-4 max-[640px]:px-3 max-[640px]:pb-6">
                {{ $slot }}
            </div>
        </div>

    </div>

    <div x-persist="footer" class="contents">
        <x-footer/>
    </div>
</div>

{{-- Global help/explainer modal — one instance for the whole app; opened by any
     <x-ui.help-dot> via the `help` Alpine store. --}}
<x-ui.help-modal/>
</body>
</html>
