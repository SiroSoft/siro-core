<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Commands\MakeAuthCommand;
use Siro\Core\Tests\TestCase;

/**
 * F2 (template): generated auth must revoke refresh tokens on logout
 * and password reset, and refresh rotation must refuse tokens minted
 * at an older token_version. Bumping token_version alone left
 * verifyAndRotate able to mint a fresh pair after logout/reset.
 */
final class MakeAuthTemplateRevocationTest extends TestCase
{
    private function template(string $method): string
    {
        $cmd = new MakeAuthCommand(sys_get_temp_dir());
        $ref = new \ReflectionMethod($cmd, $method);
        $result = $ref->invoke($cmd);
        $this->assertIsString($result);
        return $result;
    }

    public function testLogoutRevokesRefreshTokens(): void
    {
        $controller = $this->template('controllerTemplate');
        $logout = substr($controller, (int) strpos($controller, 'function logout'));
        $this->assertStringContainsString('incrementTokenVersion', $logout);
        $this->assertStringContainsString('revokeAllForUser($userId)', $logout);
    }

    public function testPasswordResetRevokesRefreshTokens(): void
    {
        $service = $this->template('userServiceTemplate');
        $reset = substr($service, (int) strpos($service, 'function resetPassword'));
        $this->assertStringContainsString("'token_version' => \$currentVersion + 1", $reset);
        $this->assertStringContainsString("DB::table('refresh_tokens')", $reset);
        $this->assertStringContainsString("'revoked' => 1", $reset);
    }

    public function testRefreshRotationChecksTokenVersion(): void
    {
        $service = $this->template('refreshTokenServiceTemplate');
        $rotate = substr($service, (int) strpos($service, 'function verifyAndRotate'));
        $this->assertStringContainsString("\$claims['ver']", $rotate);
        $this->assertStringContainsString('getTokenVersion($userId)', $rotate);
    }
}
