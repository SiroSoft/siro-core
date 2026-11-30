<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

use Siro\Core\Ai\Budget\BudgetTracker;
use Siro\Core\Config;
use Siro\Core\Encrypter;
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
        $ai = Config::get('ai', []);
        if (!is_array($ai)) {
            $ai = [];
        }

        $name ??= is_string($ai['default'] ?? null) && $ai['default'] !== '' ? $ai['default'] : 'openai';

        $providers = $ai['providers'] ?? [];
        if (!is_array($providers) || !isset($providers[$name]) || !is_array($providers[$name])) {
            throw new AiException("AI provider '{$name}' is not configured in config/ai.php.");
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

        return match ($driver) {
            'openai' => new OpenAiCompatibleProvider(
                is_string($entry['base_url'] ?? null) && $entry['base_url'] !== ''
                    ? $entry['base_url']
                    : OpenAiCompatibleProvider::DEFAULT_BASE_URL,
                $key,
                $model,
                $timeout,
                $transport,
            ),
            'anthropic' => new AnthropicProvider(
                is_string($entry['base_url'] ?? null) && $entry['base_url'] !== ''
                    ? $entry['base_url']
                    : AnthropicProvider::DEFAULT_BASE_URL,
                $key,
                $model,
                $timeout,
                $transport,
            ),
            'gemini' => new GeminiProvider(
                is_string($entry['base_url'] ?? null) && $entry['base_url'] !== ''
                    ? $entry['base_url']
                    : GeminiProvider::DEFAULT_BASE_URL,
                $key,
                $model,
                $timeout,
                $transport,
            ),
            default => throw new AiException("Unknown AI provider driver '{$driver}' for '{$name}'."),
        };
    }

    public static function defaultProviderName(): string
    {
        $ai = Config::get('ai', []);
        if (is_array($ai) && isset($ai['default']) && is_string($ai['default']) && $ai['default'] !== '') {
            return $ai['default'];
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
