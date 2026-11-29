<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Ai\AiException;
use Siro\Core\Ai\Embeddings;
use Siro\Core\Ai\LlmProvider;

/**
 * Embeddings tests — delegation to the provider, empty-input guard,
 * single-vector unwrap. Fake provider only; no network, no real keys.
 */
final class AiEmbeddingsTest extends TestCase
{
    /** @var list<list<float>> */
    private array $fakeVectors = [[1.0, 0.0, 0.0], [0.0, 1.0, 0.0]];

    private int $embeddingsCalls = 0;

    /** @var list<string>|null */
    private ?array $lastTexts = null;

    /** @var array<string, mixed>|null */
    private ?array $lastOptions = null;

    private bool $failEmbeddings = false;

    private bool $returnNoEmbeddings = false;

    private function provider(): LlmProvider
    {
        $test = $this;

        return new class ($test) implements LlmProvider {
            public function __construct(private AiEmbeddingsTest $test)
            {
            }

            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $options = []): array
            {
                return [
                    'content' => '',
                    'model' => 'fake',
                    'finish_reason' => 'stop',
                    'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
                ];
            }

            public function embeddings(array $texts, array $options = []): array
            {
                $this->test->recordEmbeddingsCall($texts, $options);
                if ($this->test->shouldFailEmbeddings()) {
                    throw new AiException('provider unavailable');
                }
                if ($this->test->shouldReturnNoEmbeddings()) {
                    return [
                        'embeddings' => [],
                        'model' => 'fake-embed',
                        'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
                    ];
                }

                $vectors = [];
                foreach ($texts as $i => $text) {
                    $vectors[] = $this->test->fakeVectorFor($i);
                }

                return [
                    'embeddings' => $vectors,
                    'model' => 'fake-embed',
                    'usage' => [
                        'prompt_tokens' => count($texts),
                        'completion_tokens' => 0,
                        'total_tokens' => count($texts),
                    ],
                ];
            }

            public function testConnection(): bool
            {
                return true;
            }

            public function lastError(): ?string
            {
                return null;
            }
        };
    }

    /** @param list<string> $texts @param array<string, mixed> $options */
    public function recordEmbeddingsCall(array $texts, array $options): void
    {
        $this->embeddingsCalls++;
        $this->lastTexts = $texts;
        $this->lastOptions = $options;
    }

    public function shouldFailEmbeddings(): bool
    {
        return $this->failEmbeddings;
    }

    public function shouldReturnNoEmbeddings(): bool
    {
        return $this->returnNoEmbeddings;
    }

    /** @return list<float> */
    public function fakeVectorFor(int $index): array
    {
        return $this->fakeVectors[$index] ?? [0.0, 0.0, 1.0];
    }

    public function testEmbedDelegatesToProviderWithCorrectInput(): void
    {
        $embeddings = new Embeddings($this->provider());

        $result = $embeddings->embed(['cats', 'dogs'], ['model' => 'fake-embed']);

        $this->assertSame(1, $this->embeddingsCalls);
        $this->assertSame(['cats', 'dogs'], $this->lastTexts);
        $this->assertSame(['model' => 'fake-embed'], $this->lastOptions);
        $this->assertSame([[1.0, 0.0, 0.0], [0.0, 1.0, 0.0]], $result['embeddings']);
        $this->assertSame('fake-embed', $result['model']);
    }

    public function testEmbedEmptyInputThrowsAndDoesNotCallProvider(): void
    {
        $embeddings = new Embeddings($this->provider());

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('empty');

        try {
            $embeddings->embed([]);
        } finally {
            $this->assertSame(0, $this->embeddingsCalls);
        }
    }

    public function testEmbedOneReturnsSingleVector(): void
    {
        $embeddings = new Embeddings($this->provider());

        $vector = $embeddings->embedOne('cats');

        $this->assertSame([1.0, 0.0, 0.0], $vector);
        $this->assertSame(['cats'], $this->lastTexts);
    }

    public function testEmbedOneThrowsWhenProviderReturnsNoEmbedding(): void
    {
        $this->returnNoEmbeddings = true;

        $embeddings = new Embeddings($this->provider());

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('no embedding');

        $embeddings->embedOne('cats');
    }

    public function testEmbedPropagatesProviderFailure(): void
    {
        $this->failEmbeddings = true;

        $embeddings = new Embeddings($this->provider());

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('provider unavailable');

        $embeddings->embed(['cats']);
    }
}
