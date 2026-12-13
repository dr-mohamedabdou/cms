<?php

declare(strict_types=1);

namespace Cms\Management;

use Cms\Auth\User\UserRepository;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\Actor;
use Cms\Contracts\Auth\ActorType;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Database\Connection;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Platform\Identity\IdentityService;
use Cms\Security\ActorContext;
use Psr\Clock\ClockInterface;

/**
 * Pairing with a central platform (API_DOCUMENTATION.md §4.2). A Super
 * Administrator creates a one-time code; the platform presents it with its
 * public key and becomes a `pending` peer; the administrator compares the key
 * fingerprints and confirms, and only then is the peer `active`. Either side
 * can end the pairing at once.
 *
 * @internal
 */
final readonly class PairingService
{
    public const int CODE_MINUTES = 15;

    private const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function __construct(
        private ManagementRepository $repository,
        private IdentityService $identity,
        private UserRepository $users,
        private Connection $db,
        private IdGenerator $ids,
        private ClockInterface $clock,
        private ActorContext $actors,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
    ) {}

    /**
     * Creates a one-time pairing code and withdraws any earlier one. The code
     * is shown once; only its hash is stored.
     *
     * @param list<string> $scopes
     *
     * @return array{code: string, expires_at: \DateTimeImmutable, scopes: list<string>}
     */
    public function createCode(array $scopes, string $mode = 'pull'): array
    {
        $this->authorizer->authorize(ManagementPermissions::MANAGE);
        $scopes = Scopes::normalize($scopes);
        if ($scopes === []) {
            throw new ManagementException('validation.management.scopes', 'Choose at least one scope.');
        }
        if (!in_array($mode, Scopes::MODES, true)) {
            throw new ManagementException('validation.management.mode', 'The mode is not valid.');
        }
        $now = $this->clock->now();
        $code = self::encode(random_bytes(16));
        $expires = $now->modify('+' . self::CODE_MINUTES . ' minutes');
        $this->repository->withdrawCodes($now);
        $this->repository->insertCode([
            'code_hash' => hash('sha256', $code),
            'scopes' => json_encode($scopes, JSON_THROW_ON_ERROR),
            'mode' => $mode,
            'created_by' => $this->currentUserId(),
            'created_at' => $now,
            'expires_at' => $expires,
        ]);
        $this->audit->record('management.pairing_code_created', 'management', null, ['scopes' => $scopes, 'mode' => $mode, 'expires_at' => $expires->format(DATE_ATOM)]);

        return ['code' => implode('-', str_split($code, 4)), 'expires_at' => $expires, 'scopes' => $scopes];
    }

    /** Withdraws the code that is still usable, if any. */
    public function withdrawCode(): void
    {
        $this->authorizer->authorize(ManagementPermissions::MANAGE);
        if ($this->repository->withdrawCodes($this->clock->now()) > 0) {
            $this->audit->record('management.pairing_code_withdrawn', 'management');
        }
    }

    /** Whether a pairing code is waiting to be used: only then does POST /pairing answer. */
    public function pairingOpen(): bool
    {
        return $this->repository->hasLiveCode($this->clock->now());
    }

    public function codeExpiry(): ?\DateTimeImmutable
    {
        return $this->repository->liveCodeExpiry($this->clock->now());
    }

    /**
     * The platform's side of pairing: the code is the authentication. On
     * success the peer is pending until an administrator confirms it.
     *
     * @param array<mixed> $input code, platform_id, platform_name, platform_public_key, base_url (optional)
     *
     * @return array<string, mixed> the answer for the platform
     *
     * @throws ManagementException validation.management.* for malformed input, management.error.* otherwise
     */
    public function pair(array $input): array
    {
        $values = self::validate($input);
        $identity = $this->identity->current();
        if (hash_equals($identity->publicKey, $values['public_key'])) {
            throw new ManagementException('validation.management.platform_public_key', 'The platform key is not valid.');
        }
        $now = $this->clock->now();
        $code = $this->repository->liveCode(hash('sha256', $values['code']), $now);
        if ($code === null || !$this->repository->useCode($code['id'], $now)) {
            throw new ManagementException('management.error.code_invalid', 'The pairing code is not valid.');
        }
        $keyId = 'platform:' . $values['platform_id'];
        if ($this->repository->activeByKeyId($keyId) !== null) {
            throw new ManagementException('management.error.already_paired', 'This platform is already paired. Unpair it first.');
        }

        $uuid = $this->ids->uuid();
        $this->db->transaction(function () use ($values, $code, $keyId, $uuid, $now): void {
            foreach ($this->repository->current() as $peer) {
                if ($peer->status === Peer::PENDING) {
                    $this->repository->updatePeer($peer->id, ['status' => Peer::REVOKED, 'revoked_at' => $now]);
                }
            }
            $this->repository->insertPeer([
                'uuid' => IdGenerator::uuidToBytes($uuid),
                'platform_id' => $values['platform_id'],
                'name' => $values['name'],
                'base_url' => $values['base_url'],
                'public_key' => $values['public_key'],
                'key_id' => $keyId,
                'scopes' => json_encode($code['scopes'], JSON_THROW_ON_ERROR),
                'mode' => $code['mode'],
                'status' => Peer::PENDING,
                'paired_by' => $code['created_by'],
                'created_at' => $now,
            ]);
        });

        $statement = [
            'installation_uuid' => $identity->uuid,
            'installation_public_key' => $identity->publicKeyBase64(),
            'platform_id' => $values['platform_id'],
            'platform_key_fingerprint' => Fingerprints::of($values['public_key']),
            'scopes' => $code['scopes'],
            'mode' => $code['mode'],
            'issued_at' => $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
        ];
        $encoded = json_encode($statement, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->actors->runAs(Actor::management($uuid, $values['name']), fn() => $this->audit->record('management.peer_pending', 'management_peer', $uuid, ['platform_id' => $values['platform_id'], 'key_fingerprint' => $statement['platform_key_fingerprint'], 'scopes' => $code['scopes']]));

        return [
            'status' => Peer::PENDING,
            'installation_uuid' => $identity->uuid,
            'public_key' => $identity->publicKeyBase64(),
            'key_fingerprint' => $identity->publicKeyFingerprint(),
            'key_id' => 'installation:' . $identity->uuid,
            'peer_key_id' => $keyId,
            'scopes' => $code['scopes'],
            'mode' => $code['mode'],
            'statement' => $encoded,
            'statement_signature' => base64_encode($this->identity->sign($encoded)),
        ];
    }

    /** The administrator compared the fingerprints: the peer becomes active. */
    public function confirm(string $uuid): Peer
    {
        $this->authorizer->authorize(ManagementPermissions::MANAGE);
        $peer = $this->repository->peer($uuid);
        if ($peer === null || $peer->status !== Peer::PENDING) {
            throw new ManagementException('management.error.not_pending', 'This pairing is not waiting for confirmation.');
        }
        if ($this->repository->activeByKeyId($peer->keyId) !== null) {
            throw new ManagementException('management.error.already_paired', 'This platform is already paired. Unpair it first.');
        }
        $now = $this->clock->now();
        $this->repository->updatePeer($peer->id, ['status' => Peer::ACTIVE, 'paired_at' => $now, 'paired_by' => $this->currentUserId()]);
        $this->audit->record('management.peer_confirmed', 'management_peer', $peer->uuid, ['platform_id' => $peer->platformId, 'key_fingerprint' => $peer->keyFingerprint(), 'scopes' => $peer->scopes]);

        return $this->repository->peer($uuid) ?? $peer;
    }

    /** Ends a pairing (pending or active) from this side. */
    public function revoke(string $uuid): void
    {
        $this->authorizer->authorize(ManagementPermissions::MANAGE);
        $peer = $this->repository->peer($uuid);
        if ($peer === null || $peer->status === Peer::REVOKED) {
            throw new ManagementException('management.error.not_found', 'There is no such pairing.');
        }
        $this->end($peer);
        $this->audit->record('management.peer_revoked', 'management_peer', $peer->uuid, ['platform_id' => $peer->platformId]);
    }

    /**
     * The platform ends its own pairing (DELETE /pairing). Only the peer
     * itself, as the current management actor, may do this.
     */
    public function unpairSelf(Peer $peer): void
    {
        $actor = $this->actors->actor();
        if ($actor->type !== ActorType::Management || $actor->id !== $peer->uuid || !$peer->active()) {
            throw new ManagementException('management.error.not_found', 'There is no such pairing.');
        }
        $this->end($peer);
        $this->audit->record('management.peer_unpaired', 'management_peer', $peer->uuid, ['platform_id' => $peer->platformId]);
    }

    /**
     * @return list<Peer> pending and active peers
     */
    public function peers(): array
    {
        return $this->repository->current();
    }

    /**
     * @return list<Peer>
     */
    public function revokedPeers(): array
    {
        return $this->repository->revoked();
    }

    public function find(string $uuid): ?Peer
    {
        return $this->repository->peer($uuid);
    }

    private function end(Peer $peer): void
    {
        $this->db->transaction(function () use ($peer): void {
            $this->repository->updatePeer($peer->id, ['status' => Peer::REVOKED, 'revoked_at' => $this->clock->now()]);
            $this->repository->forgetNonces($peer->id);
        });
    }

    private function currentUserId(): ?int
    {
        $actor = $this->actors->actor();

        return $actor->type === ActorType::User && $actor->id !== null ? $this->users->findByUuid($actor->id)?->id : null;
    }

    /**
     * @param array<mixed> $input
     *
     * @return array{code: string, platform_id: string, name: string, public_key: string, base_url: ?string}
     */
    private static function validate(array $input): array
    {
        $string = static fn(string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        $code = strtoupper(str_replace(['-', ' '], '', $string('code')));
        if (preg_match('/^[A-Z2-7]{26}$/D', $code) !== 1) {
            throw new ManagementException('validation.management.code', 'The pairing code is malformed.');
        }
        $platformId = $string('platform_id');
        if (preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/D', $platformId) !== 1) {
            throw new ManagementException('validation.management.platform_id', 'The platform id is not valid.');
        }
        $name = $string('platform_name');
        if ($name === '' || mb_strlen($name) > 191 || preg_match('/[\x00-\x1f\x7f]/', $name) === 1 || !mb_check_encoding($name, 'UTF-8')) {
            throw new ManagementException('validation.management.platform_name', 'The platform name is not valid.');
        }
        $key = base64_decode($string('platform_public_key'), true);
        if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new ManagementException('validation.management.platform_public_key', 'The platform key is not valid.');
        }
        $baseUrl = $string('base_url');
        if ($baseUrl !== '' && (strlen($baseUrl) > 255 || filter_var($baseUrl, FILTER_VALIDATE_URL) === false || preg_match('#^https?://#Di', $baseUrl) !== 1)) {
            throw new ManagementException('validation.management.base_url', 'The platform address is not valid.');
        }

        return ['code' => $code, 'platform_id' => $platformId, 'name' => $name, 'public_key' => $key, 'base_url' => $baseUrl !== '' ? $baseUrl : null];
    }

    /** RFC 4648 base32 without padding. */
    private static function encode(string $bytes): string
    {
        $out = '';
        $buffer = 0;
        $bits = 0;
        foreach (str_split($bytes) as $byte) {
            $buffer = ($buffer << 8) | ord($byte);
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $out .= self::ALPHABET[($buffer >> $bits) & 31];
            }
            $buffer &= (1 << $bits) - 1;
        }
        if ($bits > 0) {
            $out .= self::ALPHABET[($buffer << (5 - $bits)) & 31];
        }

        return $out;
    }
}
