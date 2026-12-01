<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

use Siro\Core\Ai\Budget\BudgetTracker;
use Siro\Core\Config;
use Siro\Core\Encrypter;
use Siro\Core\Env;
use Siro\Core\HttpResponse;

/**
 * Builds an LlmProvider from config/ai.php.
 *
 * Keys come from the environment (AI_API_KEY, AI_ANTHROPIC_API_KEY,
 * AI_GEMINI_API_KEY). A stored key may also be given encrypted: a value
 * starting with "enc:" is decrypted with Encrypter before use, so apps
 * that persist keys (e.g. in a database, as the SiroERP assistant does)
 * never hand the provider a plaintext secret from storage.
 *
 * Env-only fallback (M27): in a fresh app with no config/ai.php
 * published (or a config that does not define the requested provider),
 * the provider is built straight from the environment — the same
 * AI_BASE_URL / AI_API_KEY / AI_MODEL trio the SenseNova live test
 * used (plus the per-vendor AI_ANTHROPIC_* / AI_GEMINI_* vars). A
 * config entry, when present, always wins over the env fallback.
 * `ai:test-connection` therefore works in a fresh app with only env
 * vars set — no publish step is needed.
 *
 * The daily token budget is wired here too: {@see budgetTracker()}
 * builds a BudgetTracker from the configured `daily_token_budget` (and
 * the shared `budget_store_path`), and {@see chatSession()} /
 * {@see agent()} attach it, so a default app enforces the budget on
 * every provider call. {@see fromConfig()} itself stays budget-free —
 * it returns a bare provider for callers that manage the budget
 * themselves.
 *
 * @package Siro\Core\Ai
 */
final class ProviderFactory
{
    /**
     * @param (callable(string, string, array<string, mixed>, array<string, string>): HttpResponse)|null $transport
     *   Optional transport override (tests only — injects a fake).
     */
    public static function fromConfig(?string $name = null, ?callable $transport = null): LlmProvider
    {
        $aiRaw = Config::get('ai', []);
        /** @var array<string, mixed> $ai */
        $ai = is_array($aiRaw) ? $aiRaw : [];

        $name ??= is_string($ai['default'] ?? null) && $ai['default'] !== ''
            ? $ai['default']
            : self::defaultProviderName();

        $providers = $ai['providers'] ?? [];
        if (!is_array($providers) || !isset($providers[$name]) || !is_array($providers[$name])) {
            // No config entry: fall back to the environment (M27).
            // Throws the same "no API key" AiException when the env
            // carries no key for this provider.
            $entry = self::envEntry($name);
            $driver = $name;
            $key = self::resolveKey($entry, $name);
            $model = is_string($entry['model'] ?? null) && $entry['model'] !== ''
                ? $entry['model']
                : self::defaultModel($driver);
            $timeout = isset($ai['timeout']) && is_numeric($ai['timeout']) ? (int) $ai['timeout'] : 30;
            $embeddingModel = self::envEmbeddingModel($name, $ai);
            return self::buildProvider($name, $driver, $entry, $key, $model, $timeout, $embeddingModel, $transport);
        }

        /** @var array<string, mixed> $entry */
        $entry = $providers[$name];
        $driver = is_string($entry['driver'] ?? null) && $entry['driver'] !== '' ? $entry['driver'] : $name;
        $key = self::resolveKey($entry, $name);
        $model = is_string($entry['model'] ?? null) && $entry['model'] !== ''
            ? $entry['model']
            : self::defaultModel($driver);
        $timeout = isset($entry['timeout']) && is_numeric($entry['timeout'])
            ? (int) $entry['timeout']
            : (isset($ai['timeout']) && is_numeric($ai['timeout']) ? (int) $ai['timeout'] : 30);
        // Embedding model (M28): per-provider entry wins, then the
        // top-level `embedding_model`, then the chat model.
        $embeddingModel = is_string($entry['embedding_model'] ?? null) && $entry['embedding_model'] !== ''
            ? $entry['embedding_model']
            : (is_string($ai['embedding_model'] ?? null) && $ai['embedding_model'] !== ''
                ? $ai['embedding_model']
                : self::envEmbeddingModel($name, $ai));

        return self::buildProvider($name, $driver, $entry, $key, $model, $timeout, $embeddingModel, $transport);
    }

    /**
     * Instantiate the provider for a resolved driver/entry pair.
     *
     * @param array<string, mixed> $entry
     * @param (callable(string, string, array<string, mixed>, array<string, string>): HttpResponse)|null $transport
     */
    private static function buildProvider(
        string $name,
        string $driver,
        array $entry,
        string $key,
        string $model,
        int $timeout,
        ?string $embeddingModel,
        ?callable $transport
    ): LlmProvider {
        return match ($driver) {
            'openai' => new OpenAiCompatibleProvider(
                is_string($entry['base_url'] ?? null) && $entry['base_url'] !== ''
                    ? $entry['base_url']
                    : OpenAiCompatibleProvider::DEFAULT_BASE_URL,
                $key,
                $model,
                $timeout,
                $transport,
                $embeddingModel,
            ),
            'anthropic' => new AnthropicProvider(
                is_string($entry['base_url'] ?? null) && $entry['base_url'] !== ''
                    ? $entry['base_url']
                    : AnthropicProvider::DEFAULT_BASE_URL,
                $key,
                $model,
                $timeout,
                $transport,
                $embeddingModel,
            ),
            'gemini' => new GeminiProvider(
                is_string($entry['base_url'] ?? null) && $entry['base_url'] !== ''
                    ? $entry['base_url']
                    : GeminiProvider::DEFAULT_BASE_URL,
                $key,
                $model,
                $timeout,
                $transport,
                $embeddingModel,
            ),
            default => throw new AiException("Unknown AI provider driver '{$driver}' for '{$name}'."),
        };
    }

    /**
     * Build a provider entry purely from the environment (M27).
     *
     * Env vars per provider (mirroring config/ai.php):
     * openai: AI_BASE_URL / AI_API_KEY / AI_MODEL;
     * anthropic: AI_ANTHROPIC_BASE_URL / AI_ANTHROPIC_API_KEY /
     * AI_ANTHROPIC_MODEL; gemini: AI_GEMINI_BASE_URL /
     * AI_GEMINI_API_KEY / AI_GEMINI_MODEL. An unknown name falls back
     * to the openai trio under that name.
     *
     * @return array<string, mixed>
     */
    private static function envEntry(string $name): array
    {
        return match ($name) {
            'anthropic' => [
                'base_url' => Env::get('AI_ANTHROPIC_BASE_URL', AnthropicProvider::DEFAULT_BASE_URL),
                'key' => Env::get('AI_ANTHROPIC_API_KEY', ''),
                'model' => Env::get('AI_ANTHROPIC_MODEL', ''),
            ],
            'gemini' => [
                'base_url' => Env::get('AI_GEMINI_BASE_URL', GeminiProvider::DEFAULT_BASE_URL),
                'key' => Env::get('AI_GEMINI_API_KEY', ''),
                'model' => Env::get('AI_GEMINI_MODEL', ''),
            ],
            default => [
                'base_url' => Env::get('AI_BASE_URL', OpenAiCompatibleProvider::DEFAULT_BASE_URL),
                'key' => Env::get('AI_API_KEY', ''),
                'model' => Env::get('AI_MODEL', ''),
            ],
        };
    }

    /**
     * Embedding-model env fallback (M28): AI_EMBEDDING_MODEL for the
     * OpenAI-compatible provider, AI_GEMINI_EMBEDDING_MODEL for
     * Gemini; Anthropic has no embeddings API.
     *
     * @param array<string, mixed> $ai
     */
    private static function envEmbeddingModel(string $name, array $ai): ?string
    {
        $topLevel = is_string($ai['embedding_model'] ?? null) && $ai['embedding_model'] !== ''
            ? $ai['embedding_model']
            : null;
        $env = match ($name) {
            'gemini' => Env::get('AI_GEMINI_EMBEDDING_MODEL', ''),
            'anthropic' => null,
            default => Env::get('AI_EMBEDDING_MODEL', ''),
        };
        if (is_string($env) && $env !== '') {
            return $env;
        }
        return $topLevel;
    }

    public static function defaultProviderName(): string
    {
        $ai = Config::get('ai', []);
        if (is_array($ai) && isset($ai['default']) && is_string($ai['default']) && $ai['default'] !== '') {
            return $ai['default'];
        }
        // Env-only app (M27): AI_PROVIDER names the default.
        $env = Env::get('AI_PROVIDER', '');
        if (is_string($env) && $env !== '') {
            return $env;
        }
        return 'openai';
    }

    /**
     * Build the daily token budget tracker from config/ai.php.
     *
     * Limit comes from `daily_token_budget` (default 100000); the store
     * file from `budget_store_path` (default
     * sys_get_temp_dir()/siro-ai-budget.json). Every tracker built from
     * the same config shares that one store file, so an Agent, a
     * ChatSession and a queued ProcessConversationJob in one app all
     * accumulate against the same daily total. A fresh instance is
     * returned on every call — the counter itself lives in the store
     * file, and the file lock makes concurrent instances (and
     * processes) safe.
     */
    public static function budgetTracker(): BudgetTracker
    {
        $ai = Config::get('ai', []);
        if (!is_array($ai)) {
            $ai = [];
        }
        $limit = $ai['daily_token_budget'] ?? 100000;
        $limit = is_numeric($limit) ? (int) $limit : 100000;
        $storePath = $ai['budget_store_path'] ?? null;
        $storePath = is_string($storePath) && $storePath !== '' ? $storePath : null;
        return new BudgetTracker($limit, $storePath);
    }

    /**
     * Build a ChatSession over the configured provider, with the
     * configured daily token budget attached, so a default app enforces
     * the budget on every turn (reserve before the call, settle after).
     *
     * @param list<array{role: string, content: string}> $messages
     * @param (callable(string, string, array<string, mixed>, array<string, string>): HttpResponse)|null $transport
     *   Optional transport override (tests only — injects a fake).
     */
    public static function chatSession(
        ?string $name = null,
        array $messages = [],
        ?callable $transport = null
    ): ChatSession {
        return new ChatSession(self::fromConfig($name, $transport), $messages, self::budgetTracker());
    }

    /**
     * Build an Agent over the configured provider, with the configured
     * daily token budget attached unless the caller passes their own
     * 'budget' option. An explicit 'budget' => null opts out of
     * enforcement (the Agent then runs unenforced, as before).
     *
     * @param array<string, mixed> $options Agent options (see Agent::__construct).
     * @param (callable(string, string, array<string, mixed>, array<string, string>): HttpResponse)|null $transport
     *   Optional transport override (tests only — injects a fake).
     */
    public static function agent(
        ToolRegistry $registry,
        string $instructions = '',
        array $options = [],
        ?string $name = null,
        ?callable $transport = null,
    ): Agent {
        if (!array_key_exists('budget', $options)) {
            $options['budget'] = self::budgetTracker();
        }
        return new Agent(self::fromConfig($name, $transport), $registry, $instructions, $options);
    }

    /**
     * @param array<string, mixed> $entry
     */
    private static function resolveKey(array $entry, string $name): string
    {
        $key = $entry['key'] ?? '';
        if (!is_string($key)) {
            $key = '';
        }
        if ($key === '') {
            throw new AiException(
                "AI provider '{$name}' has no API key configured. Set its key env var (see config/ai.php)."
            );
        }
        if (str_starts_with($key, 'enc:')) {
            return Encrypter::decrypt(substr($key, 4));
        }
        return $key;
    }

    private static function defaultModel(string $driver): string
    {
        return match ($driver) {
            'anthropic' => 'claude-sonnet-4-5',
            'gemini' => 'gemini-2.5-flash',
            default => 'gpt-4o-mini',
        };
    }
}
