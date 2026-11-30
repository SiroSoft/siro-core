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

    // Embedding model (M28). Embeddings previously posted the chat
    // model, which 404s on /v1/embeddings for chat-only models
    // (e.g. gpt-4o-mini has no embeddings endpoint under that name in
    // some vendors). Set AI_EMBEDDING_MODEL (or a per-provider
    // 'embedding_model' below) to a real embedding model, e.g.
    // text-embedding-3-small for OpenAI-compatible providers or
    // text-embedding-004 for Gemini. When unset, embeddings fall back
    // to the chat model, as before.
    'embedding_model' => Env::get('AI_EMBEDDING_MODEL', null),

    // HTTP timeout per provider call, in seconds.
    'timeout' => (int) (Env::get('AI_TIMEOUT', '30') ?? '30'),

    // Daily token budget, ported from the SiroERP assistant pattern
    // (100k tokens/day). Enforced, not just documented: ProviderFactory
    // builds a BudgetTracker from this value (see budget_store_path
    // below) and attaches it to every Agent / ChatSession it creates, so
    // a default app enforces the budget on every provider call — the
    // estimated tokens are reserved atomically before the call and
    // settled against the provider-reported usage after it. Apps that
    // build an Agent or ChatSession directly must pass their own
    // 'budget' option / BudgetTracker to get the same enforcement.
    'daily_token_budget' => (int) (Env::get('AI_DAILY_TOKEN_BUDGET', '100000') ?? '100000'),

    // Store file shared by every BudgetTracker built from this config,
    // so Agent + ChatSession + queued jobs accumulate against the same
    // daily total. Defaults to sys_get_temp_dir()/siro-ai-budget.json.
    // Set AI_BUDGET_STORE_PATH to a per-app path when several apps share
    // a machine, or to a path writable by both the web and queue workers
    // when their temp dirs differ.
    'budget_store_path' => Env::get('AI_BUDGET_STORE_PATH', null),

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
            'embedding_model' => Env::get('AI_EMBEDDING_MODEL', null),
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
            'embedding_model' => Env::get('AI_GEMINI_EMBEDDING_MODEL', null),
        ],
    ],
];
