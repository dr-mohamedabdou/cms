<?php

declare(strict_types=1);

namespace Cms\Session;

use Cms\Foundation\Config\Config;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Starts and commits sessions (SECURITY.md §4, ADR-023): 256-bit random IDs,
 * idle and absolute timeouts, ID regeneration and hardened cookies.
 * A cookie is only sent once the session holds data.
 */
final readonly class SessionManager
{
    private const string CREATED = '_created';
    private const string LAST = '_last';

    public function __construct(private SessionStoreInterface $store, private Config $config, private ClockInterface $clock) {}

    public function start(ServerRequestInterface $request): Session
    {
        $id = $request->getCookieParams()[$this->cookieName($request)] ?? null;
        if (is_string($id) && preg_match('/^[a-f0-9]{64}$/D', $id) === 1) {
            $data = $this->store->read($id);
            if ($data !== null && !$this->expired($data)) {
                return new Session($id, $data, false);
            }
            if ($data !== null) {
                $this->store->destroy($id);
            }
        }

        return new Session(self::newId(), [], true);
    }

    public function commit(Session $session, ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $now = $this->clock->now()->getTimestamp();
        if ($session->needsRegeneration()) {
            if (!$session->isNew()) {
                $this->store->destroy($session->id());
            }
            $session->assignId(self::newId());
        }

        $data = $session->all();
        $hasData = array_diff_key($data, [self::CREATED => true, self::LAST => true]) !== [];
        if (!$hasData) {
            if (!$session->isNew()) {
                $this->store->destroy($session->id());

                return $response->withAddedHeader('Set-Cookie', $this->cookie($request, '', -1));
            }

            return $response;
        }

        $data[self::CREATED] = is_int($data[self::CREATED] ?? null) ? $data[self::CREATED] : $now;
        $data[self::LAST] = $now;
        $this->store->write($session->id(), $data);
        if (random_int(1, 100) === 1) {
            $this->store->gc($this->idleTimeout());
        }

        return $response->withAddedHeader('Set-Cookie', $this->cookie($request, $session->id(), 0));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function expired(array $data): bool
    {
        $now = $this->clock->now()->getTimestamp();
        $created = $data[self::CREATED] ?? null;
        $last = $data[self::LAST] ?? null;

        return !is_int($created) || !is_int($last)
            || $now - $last > $this->idleTimeout()
            || $now - $created > $this->config->int('session.absolute_timeout', 43200);
    }

    private function idleTimeout(): int
    {
        return $this->config->int('session.idle_timeout', 7200);
    }

    private function cookie(ServerRequestInterface $request, string $value, int $maxAge): string
    {
        $secure = $request->getUri()->getScheme() === 'https';

        return sprintf(
            '%s=%s; Path=/; HttpOnly; SameSite=Lax%s%s',
            $this->cookieName($request),
            $value,
            $secure ? '; Secure' : '',
            $maxAge < 0 ? '; Max-Age=0' : '',
        );
    }

    private function cookieName(ServerRequestInterface $request): string
    {
        return $request->getUri()->getScheme() === 'https' ? '__Host-cms_session' : 'cms_session';
    }

    private static function newId(): string
    {
        return bin2hex(random_bytes(32));
    }
}
