<?php

declare(strict_types=1);

namespace Siro\Core\Ai\Mcp;

use Siro\Core\Ai\AiException;
use Siro\Core\Ai\SseResponse;
use Siro\Core\Http;
use Siro\Core\HttpResponse;

/**
 * MCP client — JSON-RPC 2.0 over HTTP POST, per CONTRACT.md §4 (frozen).
 *
 * Talks to an external MCP server (the `siro-mcp-server` package stays a
 * separate package and is never merged into core). The server endpoint is
 * the base URL itself: every call POSTs one JSON-RPC message to it.
 *
 * Transport seam (same shape as A1): tests inject a fake
 * `callable(string $method, string $url, array $payload, array $headers):
 * HttpResponse`, so no test ever touches the network. Without a fake, the
 * default transport is `Http::post()` — SSRF protection stays ON; this
 * client never calls `Http::disableSsrfProtection()`.
 *
 * Auth: when the server requires it, send `Authorization: Bearer <token>`.
 * The token comes from `setAuth()` / `withAuth()` with
 * `['type' => 'bearer'|'oauth2', 'token' => ...]` (the `oauth2` type uses
 * the G2 OAuth2 access token verbatim as a bearer token) or from an
 * `Authorization` header passed to the constructor. The token is never
 * logged and never appears in an exception message.
 *
 * SSE transport: streaming uses `Http::stream()` (CONTRACT.md §2, A2).
 * There is no streaming call method here yet — the SSE end-to-end test
 * runs at integration. The SSE *parsing* path delegates to A2's
 * `Ai\SseResponse::parse()` via the pure function `parseSse()` below.
 *
 * @package Siro\Core\Ai
 */
final class McpClient
{
    public const PROTOCOL_VERSION = '2024-11-05';

    public const CLIENT_NAME = 'siro-core-mcp-client';

    public const CLIENT_VERSION = '1.6.0';

    /**
     * Http's own default timeout (seconds). Http::timeout() is a
     * setter-only global with no getter, so callers that temporarily
     * change it can only restore this framework default afterwards.
     */
    private const HTTP_DEFAULT_TIMEOUT = 30;

    private int $nextId = 1;

    /** @var array<string, string> */
    private array $headers;

    /** @var array{type: string, token: string}|null */
    private ?array $auth = null;

    /** @var (callable(string, string, array<string, mixed>, array<string, string>): HttpResponse)|null */
    private mixed $transport;

    /**
     * @param array<string, string> $headers Extra headers sent on every call
     *        (e.g. `['Authorization' => 'Bearer <token>']`).
     * @param (callable(string, string, array<string, mixed>, array<string, string>): HttpResponse)|null $transport
     *        Test seam; when null the real `Http` client is used.
     */
    public function __construct(
        private string $baseUrl,
        array $headers = [],
        private int $timeout = 30,
        ?callable $transport = null,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->headers = $headers;
        $this->transport = $transport;
    }

    /**
     * Configure bearer auth for calls that require it.
     *
     * @param array{type?: string, token?: string} $auth `type` is `'bearer'`
     *        (default) or `'oauth2'` — both send `Authorization: Bearer <token>`.
     * @throws AiException on an unsupported type or an empty token.
     */
    public function setAuth(array $auth): void
    {
        $type = strtolower((string) ($auth['type'] ?? 'bearer'));
        if (!in_array($type, ['bearer', 'oauth2'], true)) {
            throw new AiException("MCP auth type '{$type}' is not supported (use 'bearer' or 'oauth2').");
        }
        $token = (string) ($auth['token'] ?? '');
        if ($token === '') {
            throw new AiException('MCP auth token is not configured.');
        }
        $this->auth = ['type' => $type, 'token' => $token];
    }

    /**
     * Clone of this client with the given auth configured; the original is
     * left untouched.
     *
     * @param array{type?: string, token?: string} $auth
     */
    public function withAuth(array $auth): static
    {
        $clone = clone $this;
        $clone->setAuth($auth);
        return $clone;
    }

    /**
     * MCP handshake: JSON-RPC `initialize` (protocol version `2024-11-05`)
     * followed by the `notifications/initialized` notification.
     *
     * @return array<string, mixed> The server's `result` object
     *         (`protocolVersion`, `capabilities`, `serverInfo`).
     * @throws AiException on a transport error, a non-2xx status, a
     *         JSON-RPC error object, or a malformed response.
     */
    public function initialize(): array
    {
        $result = $this->rpc('initialize', [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'capabilities' => [],
            'clientInfo' => ['name' => self::CLIENT_NAME, 'version' => self::CLIENT_VERSION],
        ]);
        $this->notify('notifications/initialized');
        return $result;
    }

    /**
     * @return list<array<string, mixed>> The server's tool list.
     * @throws AiException on a transport error, a non-2xx status, a
     *         JSON-RPC error object, or a malformed response.
     */
    public function listTools(): array
    {
        $result = $this->rpc('tools/list', []);
        $raw = $result['tools'] ?? [];
        if (!is_array($raw)) {
            throw new AiException('MCP tools/list failed: result has no tools list.');
        }
        $tools = [];
        foreach ($raw as $tool) {
            if (is_array($tool)) {
                /** @var array<string, mixed> $tool */
                $tools[] = $tool;
            }
        }
        return $tools;
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed> The tool call `result` object.
     * @throws AiException on a transport error, a non-2xx status, a
     *         JSON-RPC error object, or a malformed response.
     */
    public function callTool(string $name, array $arguments = []): array
    {
        if (trim($name) === '') {
            throw new AiException('MCP tool name must not be empty.');
        }
        return $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments]);
    }

    /**
     * Parse one SSE body into events — pure function, no I/O.
     *
     * Thin delegate to A2's `Ai\SseResponse::parse()` (same semantics:
     * `data:` / `event:` lines, multi-line data joined with `\n`,
     * ignores `:comment` lines and `data: [DONE]` lines). Kept so the
     * parsing path stays unit-tested through this class.
     *
     * @return list<array{event: string|null, data: string}>
     */
    public static function parseSse(string $body): array
    {
        return SseResponse::parse($body);
    }

    /**
     * One JSON-RPC request/response round trip; returns the `result` object.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function rpc(string $method, array $params): array
    {
        $id = $this->nextId++;
        $response = $this->post([
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => $params,
        ]);
        $data = $this->requireOk($response, $method);
        // JSON-RPC 2.0 response validation (M9): a response that is
        // not `jsonrpc: "2.0"`, or whose `id` does not match the
        // request, is not an answer to this call — accept it and a
        // stale/misrouted reply (or a confused-deputy server) would
        // be treated as success.
        if (($data['jsonrpc'] ?? null) !== '2.0') {
            throw new AiException(
                'MCP ' . $method . ' failed: response has invalid or missing jsonrpc version.'
            );
        }
        if (($data['id'] ?? null) !== $id) {
            throw new AiException(
                'MCP ' . $method . ' failed: response id does not match the request id.'
            );
        }
        $error = $data['error'] ?? null;
        if (is_array($error)) {
            $message = is_string($error['message'] ?? null) && $error['message'] !== '' ?
                $error['message'] : 'unknown MCP error';
            $code = $error['code'] ?? null;
            throw new AiException(
                'MCP ' . $method . ' failed' . (is_int($code) ? ' (code ' . $code . ')' : '') . ': ' . $message
            );
        }
        $result = $data['result'] ?? null;
        if (!is_array($result)) {
            throw new AiException('MCP ' . $method . ' failed: response has no result object.');
        }
        // A tool result with isError:true is a failed tool call, not
        // a success — surface the tool's own message when present.
        if (($result['isError'] ?? null) === true) {
            $detail = '';
            $content = $result['content'] ?? null;
            if (is_array($content)) {
                foreach ($content as $part) {
                    if (is_array($part) && isset($part['text']) && is_string($part['text']) && $part['text'] !== '') {
                        $detail = $part['text'];
                        break;
                    }
                }
            }
            throw new AiException(
                'MCP ' . $method . ' failed: tool reported an error'
                . ($detail !== '' ? ': ' . $detail : '.')
            );
        }
        /** @var array<string, mixed> $result */
        return $result;
    }

    /**
     * One JSON-RPC notification (no `id`, no result expected). Only the
     * HTTP status is checked; the body is ignored.
     *
     * @param array<string, mixed> $params
     */
    private function notify(string $method, array $params = []): void
    {
        $response = $this->post(['jsonrpc' => '2.0', 'method' => $method, 'params' => $params]);
        if ($response->status() >= 400) {
            throw new AiException('MCP ' . $method . ' failed (HTTP ' . $response->status() . ').');
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function post(array $payload): HttpResponse
    {
        $headers = $this->requestHeaders();
        if ($this->transport !== null) {
            // The callable's contract returns HttpResponse; the declared
            // return type enforces it (a bad transport fails loudly here).
            return ($this->transport)('POST', $this->baseUrl, $payload, $headers);
        }

        // Http::timeout() sets a process-global default: only touch it
        // when this client's timeout differs from Http's own default,
        // and restore that default afterwards (try/finally).
        $restoreTimeout = $this->timeout !== self::HTTP_DEFAULT_TIMEOUT;
        if ($restoreTimeout) {
            Http::timeout($this->timeout);
        }
        try {
            return Http::post($this->baseUrl, $payload, $headers);
        } finally {
            if ($restoreTimeout) {
                Http::timeout(self::HTTP_DEFAULT_TIMEOUT);
            }
        }
    }

    /** @return array<string, string> */
    private function requestHeaders(): array
    {
        $headers = $this->headers;
        $headers['Content-Type'] = 'application/json';
        $headers['Accept'] = 'application/json';
        if ($this->auth !== null) {
            foreach (array_keys($headers) as $key) {
                if (strtolower($key) === 'authorization') {
                    unset($headers[$key]);
                }
            }
            $headers['Authorization'] = 'Bearer ' . $this->auth['token'];
        }
        return $headers;
    }

    /**
     * Throw on a non-2xx status or an unparsable body, otherwise return the
     * decoded JSON. The token never appears in the message.
     *
     * @return array<string, mixed>
     */
    private function requireOk(HttpResponse $response, string $action): array
    {
        $body = trim($response->body());
        if ($body === '') {
            throw new AiException(
                'MCP ' . $action . ' failed (HTTP ' . $response->status() . '): empty response body.'
            );
        }
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new AiException(
                'MCP ' . $action . ' failed (HTTP ' . $response->status() . '): response is not valid JSON.'
            );
        }
        /** @var array<string, mixed> $data */
        if ($response->status() >= 400) {
            $message = $this->extractErrorMessage($data, $response);
            throw new AiException(
                'MCP ' . $action . ' failed (HTTP ' . $response->status() . '): ' . $message
            );
        }
        return $data;
    }

    /** @param array<string, mixed> $data */
    private function extractErrorMessage(array $data, HttpResponse $response): string
    {
        $error = $data['error'] ?? null;
        if (is_array($error) && isset($error['message']) && is_string($error['message'])) {
            return $error['message'];
        }
        if (is_string($error) && $error !== '') {
            return $error;
        }
        if (isset($data['message']) && is_string($data['message']) && $data['message'] !== '') {
            return $data['message'];
        }
        $body = trim($response->body());
        return $body !== '' ? substr($body, 0, 200) : 'unknown MCP error';
    }
}
