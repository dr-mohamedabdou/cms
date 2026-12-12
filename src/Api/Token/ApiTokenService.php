<?php

declare(strict_types=1);

namespace Cms\Api\Token;

use Cms\Api\ApiPermissions;
use Cms\Auth\User\User;
use Cms\Auth\User\UserRepository;
use Cms\Auth\User\UserStatus;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\ActorType;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Security\ActorContext;
use Psr\Clock\ClockInterface;

/**
 * Personal access tokens (ADR-029): `cms_pat_` plus 32 random bytes
 * (base64url), stored only as a SHA-256 hash and shown once. Users manage
 * their own tokens; the console (system actor) may create one for any user.
 */
final readonly class ApiTokenService
{
    public const string PREFIX = 'cms_pat_';
    public const int MAX_ACTIVE = 50;
    public const int MAX_IPS = 20;
    public const int MAX_DAYS = 730;

    /** Minimum interval between two writes of last_used_at. */
    private const int TOUCH_SECONDS = 60;

    public function __construct(
        private ApiTokenRepository $tokens,
        private UserRepository $users,
        private AuthorizerInterface $authorizer,
        private ActorContext $actors,
        private AuditLoggerInterface $audit,
        private IdGenerator $ids,
        private ClockInterface $clock,
    ) {}

    /**
     * @param list<string> $scopes
     * @param list<string> $allowedIps
     *
     * @return array{token: ApiToken, secret: string} the secret is never stored
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function create(User $owner, string $name, array $scopes, ?int $expiresInDays, array $allowedIps): array
    {
        $this->authorizeFor($owner);
        $now = $this->clock->now();
        $errors = [];
        $name = trim($name);
        if ($name === '') {
            $errors['name'] = 'validation.required';
        } elseif (mb_strlen($name) > 100 || preg_match('/[\x00-\x1F\x7F]/u', $name) !== 0) {
            $errors['name'] = 'validation.too_long';
        }
        $normalized = Scopes::normalize($scopes);
        if ($normalized === [] || count($normalized) !== count(array_unique($scopes))) {
            $errors['scopes'] = 'validation.api.scopes';
        }
        if ($expiresInDays !== null && ($expiresInDays < 1 || $expiresInDays > self::MAX_DAYS)) {
            $errors['expires'] = 'validation.api.expires';
        }
        $ips = array_values(array_unique(array_filter(array_map(trim(...), $allowedIps), static fn(string $ip): bool => $ip !== '')));
        if (count($ips) > self::MAX_IPS || array_filter($ips, static fn(string $ip): bool => !IpRanges::isValid($ip)) !== []) {
            $errors['allowed_ips'] = 'validation.api.ips';
        }
        if ($this->tokens->countActive($owner->id, $now) >= self::MAX_ACTIVE) {
            $errors['name'] = 'validation.api.too_many';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $random = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $secret = self::PREFIX . $random;
        $uuid = $this->ids->uuidBytes();
        $this->tokens->insert([
            'uuid' => $uuid,
            'user_id' => $owner->id,
            'name' => $name,
            'token_prefix' => substr($random, 0, 8),
            'token_hash' => hash('sha256', $secret),
            'scopes' => json_encode($normalized, JSON_THROW_ON_ERROR),
            'allowed_ips' => $ips === [] ? null : json_encode($ips, JSON_THROW_ON_ERROR),
            'expires_at' => $expiresInDays === null ? null : $now->modify('+' . $expiresInDays . ' days'),
            'created_at' => $now,
        ]);
        $token = $this->tokens->findForUser($owner->id, IdGenerator::bytesToUuid($uuid)) ?? throw new \LogicException('The token vanished.');
        $this->audit->record('api.token.created', 'user', $owner->uuid, [
            'token' => $token->uuid,
            'name' => $name,
            'scopes' => $normalized,
            'expires_at' => $token->expiresAt?->format(DATE_ATOM),
            'ip_restricted' => $ips !== [],
        ]);

        return ['token' => $token, 'secret' => $secret];
    }

    /**
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function revoke(User $owner, string $uuid): void
    {
        $this->authorizeFor($owner, false);
        $token = $this->tokens->findForUser($owner->id, $uuid) ?? throw ValidationException::single('token', 'validation.api.token');
        if ($token->revokedAt !== null) {
            return;
        }
        $this->tokens->revoke($token->id, $this->clock->now());
        $this->audit->record('api.token.revoked', 'user', $owner->uuid, ['token' => $token->uuid, 'name' => $token->name]);
    }

    /**
     * @return list<ApiToken>
     */
    public function forUser(User $owner): array
    {
        return $this->tokens->forUser($owner->id);
    }

    /**
     * Resolves a bearer token. Returns null for a malformed, unknown,
     * revoked or expired token, an inactive user, or an address outside
     * the token's allow-list.
     *
     * @return array{token: ApiToken, user: User}|null
     */
    public function authenticate(#[\SensitiveParameter] string $secret, ?string $ip): ?array
    {
        if (preg_match('/^cms_pat_[A-Za-z0-9_-]{43}$/D', $secret) !== 1) {
            return null;
        }
        $token = $this->tokens->findByHash(hash('sha256', $secret));
        $now = $this->clock->now();
        if ($token === null || !$token->isActive($now) || !IpRanges::contains($token->allowedIps, $ip)) {
            return null;
        }
        $user = $this->users->findById($token->userId);
        if ($user === null || $user->status !== UserStatus::Active) {
            return null;
        }
        if ($token->lastUsedAt === null || $now->getTimestamp() - $token->lastUsedAt->getTimestamp() >= self::TOUCH_SECONDS) {
            $this->tokens->touch($token->id, $now);
        }

        return ['token' => $token, 'user' => $user];
    }

    /**
     * Users manage their own tokens; the system actor may act for anyone.
     *
     * @throws AuthorizationException
     */
    private function authorizeFor(User $owner, bool $creating = true): void
    {
        $actor = $this->actors->actor();
        if ($actor->type === ActorType::System) {
            return;
        }
        if ($creating) {
            $this->authorizer->authorize(ApiPermissions::TOKENS);
        }
        if ($actor->type !== ActorType::User || $actor->id !== $owner->uuid) {
            throw new AuthorizationException(ApiPermissions::TOKENS);
        }
    }
}
