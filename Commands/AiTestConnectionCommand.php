<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

use Siro\Core\Ai\AiException;
use Siro\Core\Ai\LlmProvider;
use Siro\Core\Ai\ProviderFactory;
use Siro\Core\Config;

/**
 * Test the configured LLM provider connection.
 *
 *   php siro ai:test-connection [--provider=openai]
 *
 * Makes a minimal provider call (models list — no tokens spent) and
 * reports success or failure. The API key is never printed.
 *
 * @package Siro\Core\Commands
 */
final class AiTestConnectionCommand implements CommandInterface
{
    use CommandSupport;

    /**
     * Test seam: when set, the command builds its provider through this
     * callable instead of ProviderFactory::fromConfig(). Tests use it to
     * inject a provider backed by a fake transport; production never sets it.
     *
     * @var (callable(string): LlmProvider)|null
     */
    public static mixed $providerFactory = null;

    public function __construct(private readonly string $basePath)
    {
    }

    /** @param array<int, string> $args */
    public function run(array $args): int
    {
        if (!Config::isLoaded()) {
            Config::load($this->basePath . DIRECTORY_SEPARATOR . 'config');
        }

        $providerName = ProviderFactory::defaultProviderName();
        foreach ($args as $arg) {
            if (str_starts_with($arg, '--provider=')) {
                $value = substr($arg, strlen('--provider='));
                if ($value !== '') {
                    $providerName = $value;
                }
            }
        }

        $this->write("Testing AI provider '{$providerName}'...");

        try {
            $provider = $this->buildProvider($providerName);
        } catch (AiException $e) {
            $this->error('Provider configuration error: ' . $e->getMessage());
            return 1;
        }

        if ($provider->testConnection()) {
            $this->success("Connected to '{$provider->name()}' — test-connection OK.");
            return 0;
        }

        $reason = $provider->lastError();
        $this->error(
            "Connection to '{$provider->name()}' failed."
            . ($reason !== null && $reason !== '' ? ' ' . $reason : '')
        );
        $this->write('Check the provider key and base URL in config/ai.php (or its env vars).');
        return 1;
    }

    private function buildProvider(string $name): LlmProvider
    {
        if (self::$providerFactory !== null) {
            // The callable's contract returns LlmProvider; the declared
            // return type enforces it (a bad factory fails loudly here).
            return (self::$providerFactory)($name);
        }

        return ProviderFactory::fromConfig($name);
    }
}
