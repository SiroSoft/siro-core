<?php

/**
 * AI configuration (siro-core v1.6.0, G9 A1 — provider abstraction).
 *
 * One entry per provider. The "openai" entry is OpenAI-compatible, so
 * OpenAI, Groq, DeepSeek, OpenRouter and any compatible vendor all go
 * through it — only base_url / key / model change.
 *
 * Keys come from the environment and are never committed here. A key may
 * also be stored encrypted (value starting with "enc:", produced by
 * Encrypter::encrypt()) — ProviderFactory decrypts it before use.
 */

use Siro\Core\Env;

return [
    // Provider used when none is named: openai | anthropic | gemini
    // (or a custom key added under 'providers' below).
    'default' => Env::get('AI_PROVIDER', 'openai'),

    // Default chat model for the default provider.
    'model' => Env::get('AI_MODEL', 'gpt-4o-mini'),

    // HTTP timeout per provider call, in seconds.
    'timeout' => (int) (Env::get('AI_TIMEOUT', '30') ?? '30'),

    // Daily token budget, ported from the SiroERP assistant pattern
    // (100k tokens/day). Enforced by the A6 budget check, not by
    // providers — this is only the default.
    'daily_token_budget' => (int) (Env::get('AI_DAILY_TOKEN_BUDGET', '100000') ?? '100000'),

    // Maximum tool-call rounds per agent session (port of the SiroERP
    // assistant's cap). Enforced by the A3 agent loop.
    'max_tool_rounds' => 5,

    'providers' => [
        'openai' => [
            'driver' => 'openai',
            // OpenAI default; point at Groq / DeepSeek / OpenRouter by
            // changing AI_BASE_URL, e.g. https://api.groq.com/openai/v1
            'base_url' => Env::get('AI_BASE_URL', 'https://api.openai.com/v1'),
            'key' => Env::get('AI_API_KEY', ''),
            'model' => Env::get('AI_MODEL', 'gpt-4o-mini'),
        ],
        'anthropic' => [
            'driver' => 'anthropic',
            'base_url' => Env::get('AI_ANTHROPIC_BASE_URL', 'https://api.anthropic.com'),
            'key' => Env::get('AI_ANTHROPIC_API_KEY', ''),
            'model' => Env::get('AI_ANTHROPIC_MODEL', 'claude-sonnet-4-5'),
        ],
        'gemini' => [
            'driver' => 'gemini',
            'base_url' => Env::get('AI_GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com'),
            'key' => Env::get('AI_GEMINI_API_KEY', ''),
            'model' => Env::get('AI_GEMINI_MODEL', 'gemini-2.5-flash'),
        ],
    ],
];
