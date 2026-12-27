<?php

return [

    /*
    |--------------------------------------------------------------------------
    | AI Connection Resolution
    |--------------------------------------------------------------------------
    |
    | Named AI connections map to a "provider:model" string. The AiResolver
    | parses the provider name before the first colon. Fallbacks define
    | a provider-level chain tried on quota/billing exhaustion.
    |
    */

    'resolver' => [
        'connections' => [
            // Backtest result interpreter — Haiku is fast + cheap and handles
            // "read structured numbers, return structured suggestions" well.
            // Swap via BACKTEST_INSIGHTS_MODEL env without touching code.
            'backtest-insights' => env('BACKTEST_INSIGHTS_MODEL', 'anthropic:claude-haiku-4-5-20251001'),

            // Failed-step triage verdicts (Engine page). Haiku's dated id is
            // the one proven through this provider chain (the undated sonnet
            // alias bounces off it as a provider error). Swap via
            // STEP_TRIAGE_MODEL without touching code.
            'step-triage' => env('STEP_TRIAGE_MODEL', 'anthropic:claude-haiku-4-5-20251001'),
        ],
        'fallbacks' => [],
        'default' => env('AI_BRIDGE_DEFAULT', 'anthropic:claude-haiku-4-5-20251001'),

        /*
        |----------------------------------------------------------------------
        | Embedding Connection
        |----------------------------------------------------------------------
        |
        | Named embedding connection using the same "provider:model" format.
        | The provider's API key is resolved from the ai.providers config
        | (e.g. OPENAI_API_KEY for openai, GEMINI_API_KEY for gemini).
        | Set embedding_dimensions to match the chosen model output size
        | (e.g. 768 for gemini-embedding-001, 1536 for text-embedding-3-small).
        |
        */

        'embedding' => env('AI_BRIDGE_EMBEDDING', 'gemini:gemini-embedding-001'),
        'embedding_dimensions' => (int) env('AI_BRIDGE_EMBEDDING_DIMENSIONS', 768),
    ],
];
