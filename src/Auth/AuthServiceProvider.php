<?php

declare(strict_types=1);

namespace Cms\Auth;

use Cms\Auth\Http\AccountController;
use Cms\Auth\Http\AuthenticationMiddleware;
use Cms\Auth\Http\InvitationController;
use Cms\Auth\Http\LoginController;
use Cms\Auth\Http\PasswordController;
use Cms\Auth\Rbac\CorePermissions;
use Cms\Auth\Rbac\PermissionRegistry;
use Cms\Auth\Rbac\RbacAuthorizer;
use Cms\Auth\Rbac\RbacPermissionChecker;
use Cms\Console\CommandProviderInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Auth\PermissionCheckerInterface;
use Cms\Contracts\Auth\PermissionProviderInterface;
use Cms\Contracts\Auth\PermissionRegistrarInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Middleware\MiddlewareProviderInterface;
use Cms\Http\Middleware\MiddlewareStack;
use Cms\Http\Routing\Route;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;
use Cms\Scheduler\Frequency;
use Cms\Scheduler\ScheduledTask;
use Cms\Scheduler\TaskProviderInterface;
use Cms\Security\Crypto\ReencryptorProviderInterface;

use function DI\factory;
use function DI\get;

final class AuthServiceProvider implements ServiceProviderInterface, RouteProviderInterface, MiddlewareProviderInterface, CommandProviderInterface, PermissionProviderInterface, ReencryptorProviderInterface, TaskProviderInterface
{
    public function definitions(): array
    {
        return [
            AuthorizerInterface::class => get(RbacAuthorizer::class),
            PermissionCheckerInterface::class => get(RbacPermissionChecker::class),
            PermissionRegistrarInterface::class => get(Rbac\DatabasePermissionRegistrar::class),
            PermissionRegistry::class => factory([PermissionRegistry::class, 'fromProviders']),
        ];
    }

    public function routes(RouteCollector $routes): void
    {
        $token = '{token:[a-f0-9]{64}}';
        $routes->get('/login', [LoginController::class, 'show'], permission: Route::PUBLIC, name: 'login');
        $routes->post('/login', [LoginController::class, 'submit'], permission: Route::PUBLIC);
        $routes->get('/login/2fa', [LoginController::class, 'showSecondFactor'], permission: Route::PUBLIC, name: 'login.2fa');
        $routes->post('/login/2fa', [LoginController::class, 'submitSecondFactor'], permission: Route::PUBLIC);
        $routes->post('/logout', [LoginController::class, 'logout'], permission: Route::PUBLIC, name: 'logout');
        $routes->get('/password/forgot', [PasswordController::class, 'showForgot'], permission: Route::PUBLIC, name: 'password.forgot');
        $routes->post('/password/forgot', [PasswordController::class, 'submitForgot'], permission: Route::PUBLIC);
        $routes->get('/password/reset/' . $token, [PasswordController::class, 'showReset'], permission: Route::PUBLIC, name: 'password.reset');
        $routes->post('/password/reset/' . $token, [PasswordController::class, 'submitReset'], permission: Route::PUBLIC);
        $routes->get('/invite/' . $token, [InvitationController::class, 'show'], permission: Route::PUBLIC, name: 'invite');
        $routes->post('/invite/' . $token, [InvitationController::class, 'submit'], permission: Route::PUBLIC);
        $routes->get('/sudo', [AccountController::class, 'showSudo'], permission: Route::AUTHENTICATED, name: 'sudo');
        $routes->post('/sudo', [AccountController::class, 'submitSudo'], permission: Route::AUTHENTICATED);
        $routes->get('/account/2fa', [AccountController::class, 'showTwoFactor'], permission: Route::AUTHENTICATED, name: 'account.2fa');
        $routes->post('/account/2fa/enable', [AccountController::class, 'enableTwoFactor'], permission: Route::AUTHENTICATED);
        $routes->post('/account/2fa/disable', [AccountController::class, 'disableTwoFactor'], permission: Route::AUTHENTICATED);
        $routes->post('/account/2fa/recovery-codes', [AccountController::class, 'regenerateRecoveryCodes'], permission: Route::AUTHENTICATED);
    }

    public function middleware(MiddlewareStack $stack): void
    {
        $stack->add(AuthenticationMiddleware::class, MiddlewareStack::AUTHENTICATION);
    }

    public function commands(): array
    {
        return [
            Command\UserCreateCommand::class,
            Command\UserInviteCommand::class,
            Command\UserListCommand::class,
            Command\UserUpdateCommand::class,
            Command\RbacSyncCommand::class,
        ];
    }

    public function permissions(): array
    {
        return CorePermissions::definitions();
    }

    public function reencryptors(): array
    {
        return [TwoFactorReencryptor::class];
    }

    public function scheduledTasks(): array
    {
        return [
            new ScheduledTask('auth.prune', Frequency::Daily, [Task\AuthRetentionTask::class, '__invoke'], 190, 'Removes expired rate limits and old one-time tokens.'),
        ];
    }
}
