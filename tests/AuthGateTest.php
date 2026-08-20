<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/auth.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AuthGateTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, bool, string, ?string, string, string}>
     */
    public static function authorizationMatrix(): iterable
    {
        yield 'login page is public after setup' => [
            false, false, 'login', null, 'GET', 'allow',
        ];
        yield 'matching login submit is public after setup' => [
            false, false, 'login', 'do_login', 'POST', 'allow',
        ];
        yield 'public login action cannot open a protected page' => [
            false, false, 'trendyol_settings', 'do_login', 'GET', 'redirect_login',
        ];
        yield 'public login page cannot run a protected action' => [
            false, false, 'login', 'trendyol_save', 'POST', 'redirect_login',
        ];
        yield 'login action is POST only' => [
            false, false, 'login', 'do_login', 'GET', 'redirect_login',
        ];
        yield 'setup page is public only when setup is required' => [
            false, true, 'setup_admin', null, 'GET', 'allow',
        ];
        yield 'matching setup submit is public when setup is required' => [
            false, true, 'setup_admin', 'do_setup_admin', 'POST', 'allow',
        ];
        yield 'public setup action cannot open a protected page' => [
            false, true, 'trendyol_settings', 'do_setup_admin', 'GET', 'redirect_setup',
        ];
        yield 'public setup page cannot run a protected action' => [
            false, true, 'setup_admin', 'trendyol_save', 'POST', 'redirect_setup',
        ];
        yield 'login is unavailable until initial setup finishes' => [
            false, true, 'login', 'do_login', 'POST', 'redirect_setup',
        ];
        yield 'setup is unavailable after an admin exists' => [
            false, false, 'setup_admin', 'do_setup_admin', 'POST', 'redirect_login',
        ];
        yield 'authenticated user may access a protected route' => [
            true, false, 'trendyol_settings', 'trendyol_save', 'POST', 'allow',
        ];
        yield 'authenticated user is redirected away from login' => [
            true, false, 'login', null, 'GET', 'redirect_home',
        ];
        yield 'authenticated user is redirected away from setup' => [
            true, false, 'setup_admin', null, 'GET', 'redirect_home',
        ];
    }

    #[DataProvider('authorizationMatrix')]
    public function testAuthorizationMatrix(
        bool $authenticated,
        bool $needsSetup,
        string $page,
        ?string $action,
        string $method,
        string $expected
    ): void {
        self::assertSame(
            $expected,
            authGateDecision($authenticated, $needsSetup, $page, $action, $method)
        );
    }
}
