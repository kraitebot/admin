<x-auth-layout title="Kraite — Top up">
    <div class="mb-5">
        <div class="font-mono text-[10px] font-medium tracking-[0.12em] uppercase text-fg-3 mb-1.5">Wallet top-up</div>
        <h1 class="font-sans font-bold text-[22px] tracking-[-0.02em] text-ink-9 leading-tight">{{ number_format($amount, 2) }} USDT · {{ $coin }}</h1>
        <p class="mt-2 text-[12.5px] text-fg-3 leading-snug">Opening the NOWPayments checkout.</p>
    </div>

    <form id="quickTopUpForm" method="POST" action="{{ $action }}" class="flex flex-col">
        @csrf
        <button type="submit" class="appearance-none h-10 px-3 rounded-control bg-accent text-accent-on font-sans font-semibold text-[13px] cursor-pointer transition-colors duration-fast ease-out hover:bg-accent-hover active:translate-y-px">
            Continue to checkout
        </button>
    </form>

    <script>
        document.getElementById('quickTopUpForm').requestSubmit();
    </script>
</x-auth-layout>
