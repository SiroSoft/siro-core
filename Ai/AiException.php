<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

use RuntimeException;

/**
 * Thrown when an LLM provider call fails: transport error, provider
 * error response (4xx/5xx), or a response that cannot be parsed.
 *
 * Messages never contain the API key — providers only surface the
 * provider's own error text and the HTTP status.
 *
 * @package Siro\Core\Ai
 */
final class AiException extends RuntimeException
{
}
