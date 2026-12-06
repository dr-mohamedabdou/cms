<?php

declare(strict_types=1);

namespace Cms\Auth\Http;

use Cms\Auth\SessionAuthenticator;
use Cms\Auth\User\User;
use Cms\Auth\User\UserRepository;
use Cms\Contracts\Auth\Actor;
use Cms\Http\Exception\UnauthorizedHttpException;
use Cms\Http\RequestAttribute;
use Cms\Http\Response\Responses;
use Cms\Http\Routing\BasePath;
use Cms\Security\ActorContext;
use Cms\Session\Session;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Resolves the signed-in user from the session, sets the actor for the
 * request (attribute cms.user), sends browsers to the sign-in page when a
 * page needs a user, and makes users whose role requires two-factor
 * authentication set it up before anything else.
 */
final readonly class AuthenticationMiddleware implements MiddlewareInterface
{
    /** Paths a user who must enrol in 2FA may still reach. */
    private const array ENROLMENT_PATHS = ['/account/2fa', '/account/2fa/enable', '/sudo', '/logout'];

    public function __construct(
        private SessionAuthenticator $auth,
        private UserRepository $users,
        private ActorContext $actors,
        private Responses $responses,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $session = $request->getAttribute(RequestAttribute::SESSION);
        $user = $session instanceof Session ? $this->auth->user($session) : null;
        $this->actors->set($user !== null ? Actor::user($user->uuid, $user->email) : Actor::anonymous());

        try {
            if ($user !== null) {
                $request = $request->withAttribute(RequestAttribute::USER, $user)
                    ->withAttribute(RequestAttribute::LOCALE_PREFERENCE, $user->adminLocale)
                    ->withAttribute(RequestAttribute::TIMEZONE_PREFERENCE, $user->timezone);
                if ($this->mustEnrol($user, $request)) {
                    return $this->responses->redirect(BasePath::fromRequest($request) . '/account/2fa', 303);
                }
            }

            return $handler->handle($request);
        } catch (UnauthorizedHttpException $e) {
            if ($request->getMethod() !== 'GET' || !self::wantsHtml($request)) {
                throw $e;
            }
            $next = BasePath::routePath($request);
            $query = $request->getUri()->getQuery();

            return $this->responses->redirect(BasePath::fromRequest($request) . '/login?next=' . rawurlencode($next . ($query !== '' ? '?' . $query : '')), 303);
        } finally {
            // The container outlives the request in tests and long-running servers.
            $this->actors->set(Actor::anonymous());
        }
    }

    private function mustEnrol(User $user, ServerRequestInterface $request): bool
    {
        return !$user->hasTwoFactor()
            && !in_array(BasePath::routePath($request), self::ENROLMENT_PATHS, true)
            && $this->users->requiresTwoFactor($user->id);
    }

    private static function wantsHtml(ServerRequestInterface $request): bool
    {
        $accept = $request->getHeaderLine('Accept');

        return $accept === '' || str_contains($accept, 'text/html') || str_contains($accept, '*/*');
    }
}
