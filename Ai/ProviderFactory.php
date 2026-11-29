<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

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
