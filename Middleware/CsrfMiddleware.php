<?php

declare(strict_types=1);

namespace Siro\Core\Middleware;

use Siro\Core\Request;
use Siro\Core\Response;
use Siro\Core\Session;

final class CsrfMiddleware implements MiddlewareInterface
{
    private const TOKEN_LENGTH = 32;

    public function handle(Request $request, callable $next): mixed
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        $hasSession = false;
        /** @var \Siro\Core\Session|null $session */
        $session = null;

        try {
            $session = Session::instance();
            $session->start();
            $hasSession = $session->isStarted();
        } catch (\Throwable) {
            $hasSession = false;
        }

        if (!$hasSession) {
            // Fallback when no session could be started. Note: no code in
            // the framework ever sets the `csrf_token` cookie this branch
            // reads, and `Session::start()` effectively never fails, so
            // this branch is not a working stateless mode — see
            // docs/SECURITY.md ("CSRF Protection"). When the session
            // cannot be started, state-changing requests are rejected (419).
            $cookieToken = isset($_COOKIE['csrf_token']) && is_string($_COOKIE['csrf_token']) ? $_COOKIE['csrf_token'] :
                '';
            $headerToken = (string) ($request->header('X-CSRF-TOKEN', '') ?: $request->header('X-XSRF-TOKEN', ''));
            if ($cookieToken === '' || $headerToken === '') {
                return Response::json([
                    'success' => false,
                    'message' => 'CSRF token missing.',
                ], 419);
            }
            if (!hash_equals($cookieToken, $headerToken)) {
                return Response::json([
                    'success' => false,
                    'message' => 'CSRF token mismatch.',
                ], 419);
            }
            return $next($request);
        }

        // Session-based CSRF for web apps
        $token = $this->getTokenFromRequest($request);

        if ($token === null || $token === '') {
            return Response::json([
                'success' => false,
                'message' => 'CSRF token missing.',
            ], 419);
        }

        if (!$this->verifyToken($token)) {
            return Response::json([
                'success' => false,
                'message' => 'CSRF token mismatch.',
            ], 419);
        }

        // Rotate token after successful validation with grace period.
        // $session is a started Session here: the stateless branch above
        // already returned when no session could be started.
        $rotatedAt = $session->get('_csrf_rotated_at', 0);
        if (is_numeric($rotatedAt) && (time() - (int) $rotatedAt) > 5) {
            $newToken = self::generateToken();
            $session->set('_csrf_token', $newToken);
            $session->set('_csrf_rotated_at', time());
        }

        return $next($request);
    }

    public static function generateToken(): string
    {
        return bin2hex(random_bytes(self::TOKEN_LENGTH));
    }

    public static function getToken(): string
    {
        $session = Session::instance();
        $session->start();

        $token = $session->get('_csrf_token');
        if (!is_string($token) || $token === '') {
            $token = self::generateToken();
            $session->set('_csrf_token', $token);
        }

        return $token;
    }

    public static function metaTag(): string
    {
        $token = self::getToken();
        return '<meta name="csrf-token" content="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">';
    }

    public static function field(): string
    {
        $token = self::getToken();
        return '<input type="hidden" name="_csrf_token" value="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">';
    }

    private function getTokenFromRequest(Request $request): ?string
    {
        $headerToken = $request->header('X-CSRF-TOKEN') ?? $request->header('X-XSRF-TOKEN');
        if (is_string($headerToken) && $headerToken !== '') {
            return $headerToken;
        }

        $contentType = $request->header('Content-Type', '');
        if (is_string($contentType) && str_contains(strtolower($contentType), 'application/json')) {
            return null;
        }

        $postToken = $request->input('_csrf_token') ?? $request->input('_token');
        if (is_string($postToken) && $postToken !== '') {
            return $postToken;
        }

        return null;
    }

    private function verifyToken(string $token): bool
    {
        $session = Session::instance();
        $session->start();

        $sessionToken = $session->get('_csrf_token');
        if (!is_string($sessionToken) || $sessionToken === '') {
            return false;
        }

        return hash_equals($sessionToken, $token);
    }
}
