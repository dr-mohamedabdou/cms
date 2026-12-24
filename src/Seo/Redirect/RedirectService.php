<?php

declare(strict_types=1);

namespace Cms\Seo\Redirect;

use Cms\Auth\User\UserRepository;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\ActorType;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Routing\ReservedPaths;
use Cms\Security\ActorContext;
use Cms\Seo\SeoPermissions;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Creates, edits and deletes managed redirects (ADR-028). Every change is
 * authorized (redirects.manage), validated, checked for loops and audited.
 *
 * Input keys: source (a site path such as "/old-page", with its language
 * prefix), target (a site path, which may carry a query and fragment, or
 * an http(s) URL; ignored for 410) and status (301, 302, 307, 308 or 410).
 */
final readonly class RedirectService
{
    /** The most redirects createMany() takes at once. */
    public const int MAX_BATCH = 1000;

    public function __construct(
        private RedirectRepository $redirects,
        private RedirectChain $chain,
        private ReservedPaths $reserved,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
        private ActorContext $actors,
        private UserRepository $users,
        private Connection $db,
        private IdGenerator $ids,
        private EventDispatcherInterface $events,
    ) {}

    /**
     * @param array<string, mixed> $input
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function create(array $input): Redirect
    {
        $this->authorizer->authorize(SeoPermissions::REDIRECTS);
        $redirect = $this->db->transaction(function () use ($input): Redirect {
            $values = $this->normalize($input, null);
            $id = $this->redirects->insert($this->ids->uuidBytes(), $values, $this->userId());

            return $this->redirects->findBySource($values['source']) ?? throw new \LogicException('The redirect ' . $id . ' was not stored.');
        });
        $this->audit->record('redirect.created', 'redirect', $redirect->uuid, ['source' => mb_substr($redirect->source, 0, 191), 'status' => $redirect->status]);
        $this->events->dispatch(new RedirectsChanged($redirect->source));

        return $redirect;
    }

    /**
     * Creates several redirects, all or none (ADR-041: imports). Each row is
     * checked as create() checks it, against the redirects stored and the
     * rows before it; when any row is refused nothing is stored or audited,
     * and the ValidationException's keys are "{row index}.{field}".
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<Redirect>
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function createMany(array $rows): array
    {
        $this->authorizer->authorize(SeoPermissions::REDIRECTS);
        if (count($rows) > self::MAX_BATCH) {
            throw ValidationException::single('rows', 'validation.redirect.too_many');
        }
        $created = $this->db->transaction(function () use ($rows): array {
            $created = [];
            $errors = [];
            foreach ($rows as $index => $input) {
                try {
                    $values = $this->normalize($input, null);
                    $this->redirects->insert($this->ids->uuidBytes(), $values, $this->userId());
                    $created[] = $this->redirects->findBySource($values['source']) ?? throw new \LogicException('A redirect was not stored.');
                } catch (ValidationException $e) {
                    foreach ($e->errors as $field => $error) {
                        $errors[$index . '.' . $field] = $error;
                    }
                }
            }
            if ($errors !== []) {
                throw new ValidationException($errors);
            }

            return $created;
        });
        foreach ($created as $redirect) {
            $this->audit->record('redirect.created', 'redirect', $redirect->uuid, ['source' => mb_substr($redirect->source, 0, 191), 'status' => $redirect->status]);
        }
        if ($created !== []) {
            $this->events->dispatch(new RedirectsChanged($created[0]->source));
        }

        return $created;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function update(string $uuid, array $input): Redirect
    {
        $this->authorizer->authorize(SeoPermissions::REDIRECTS);
        $redirect = $this->db->transaction(function () use ($uuid, $input): Redirect {
            $existing = $this->require($uuid);
            $values = $this->normalize($input, $existing);
            $this->redirects->update($existing->id, $values, $this->userId());

            return $this->redirects->findByUuid($uuid) ?? throw new \LogicException('The redirect vanished.');
        });
        $this->audit->record('redirect.updated', 'redirect', $redirect->uuid, ['source' => mb_substr($redirect->source, 0, 191), 'status' => $redirect->status]);
        $this->events->dispatch(new RedirectsChanged($redirect->source));

        return $redirect;
    }

    /**
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function delete(string $uuid): void
    {
        $this->authorizer->authorize(SeoPermissions::REDIRECTS);
        $redirect = $this->require($uuid);
        $this->redirects->delete($redirect->id);
        $this->audit->record('redirect.deleted', 'redirect', $redirect->uuid, ['source' => mb_substr($redirect->source, 0, 191)]);
        $this->events->dispatch(new RedirectsChanged($redirect->source));
    }

    /**
     * Redirects oldest first, with the total (ADR-041: exports and plugins).
     *
     * @return array{total: int, items: list<Redirect>}
     *
     * @throws AuthorizationException
     */
    public function page(int $offset, int $limit): array
    {
        $this->authorizer->authorize(SeoPermissions::REDIRECTS);

        return ['total' => $this->redirects->count(), 'items' => $this->redirects->page(max(1, $limit), max(0, $offset))];
    }

    /**
     * Whether a redirect has this source, compared as sources are stored.
     *
     * @throws AuthorizationException
     */
    public function sourceExists(string $source): bool
    {
        $this->authorizer->authorize(SeoPermissions::REDIRECTS);
        $source = RedirectTarget::normalizePath(rawurldecode(trim($source)));

        return $source !== '' && $this->redirects->findBySource($source) !== null;
    }

    /**
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function require(string $uuid): Redirect
    {
        $this->authorizer->authorize(SeoPermissions::REDIRECTS);

        return $this->redirects->findByUuid($uuid) ?? throw ValidationException::single('redirect', 'validation.redirect.unknown');
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{source: string, target: ?string, status: int}
     *
     * @throws ValidationException
     */
    private function normalize(array $input, ?Redirect $existing): array
    {
        $text = static fn(string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : (is_int($input[$key] ?? null) ? (string) $input[$key] : '');
        $errors = [];

        $status = $text('status');
        $status = preg_match('/^\d{3}$/D', $status) === 1 ? (int) $status : 0;
        if (!in_array($status, Redirect::STATUS_CODES, true)) {
            $errors['status'] = 'validation.redirect.status';
        }

        $source = $this->source($text('source'), $errors);
        if ($source !== null && !isset($errors['source'])) {
            $other = $this->redirects->findBySource($source);
            if ($other !== null && $other->id !== $existing?->id) {
                $errors['source'] = 'validation.redirect.source_taken';
            }
        }

        $target = null;
        if ($status !== 410) {
            $target = $this->target($text('target'), $errors);
        }

        if ($errors === [] && $source !== null && $target !== null) {
            $result = $this->chain->follow($source, $target, ['source' => $source, 'target' => $target], $existing?->id);
            if ($result !== RedirectChain::OK) {
                $errors['target'] = $result === RedirectChain::LOOP ? 'validation.redirect.loop' : 'validation.redirect.chain';
            }
        }
        if ($errors !== [] || $source === null) {
            throw new ValidationException($errors === [] ? ['source' => 'validation.required'] : $errors);
        }

        return ['source' => $source, 'target' => $target, 'status' => $status];
    }

    /**
     * @param array<string, string> $errors
     */
    private function source(string $raw, array &$errors): ?string
    {
        if ($raw === '') {
            $errors['source'] = 'validation.required';

            return null;
        }
        if (!str_starts_with($raw, '/') || str_starts_with($raw, '//') || strpbrk($raw, '?#') !== false) {
            $errors['source'] = 'validation.redirect.source';

            return null;
        }
        $source = RedirectTarget::normalizePath(rawurldecode($raw));
        if (!RedirectTarget::isClean($source) || preg_match('/\s/u', $source) === 1 || mb_strlen($source) > RedirectTarget::MAX_SOURCE) {
            $errors['source'] = 'validation.redirect.source';

            return null;
        }
        if ($source === '/') {
            $errors['source'] = 'validation.redirect.source_root';

            return null;
        }
        $first = explode('/', ltrim($source, '/'))[0];
        if ($this->reserved->isSystem($first)) {
            $errors['source'] = 'validation.redirect.source_reserved';

            return null;
        }

        return $source;
    }

    /**
     * @param array<string, string> $errors
     */
    private function target(string $raw, array &$errors): ?string
    {
        if ($raw === '') {
            $errors['target'] = 'validation.required';

            return null;
        }
        if (strlen($raw) > RedirectTarget::MAX_TARGET) {
            $errors['target'] = 'validation.too_long';

            return null;
        }
        if (str_starts_with($raw, '/') && !str_starts_with($raw, '//')) {
            $parts = RedirectTarget::split($raw);
            $path = rawurldecode($parts['path']);
            if (!RedirectTarget::isClean($path) || preg_match('/\s/u', $path) === 1 || !RedirectTarget::isSafeRest($parts['rest'])) {
                $errors['target'] = 'validation.redirect.target';

                return null;
            }

            return $path . $parts['rest'];
        }
        if (preg_match('/^https?:\/\/[\x21-\x7E]+$/Di', $raw) !== 1 || strpbrk($raw, '"\'<>\\`') !== false) {
            $errors['target'] = 'validation.redirect.target';

            return null;
        }
        $parts = parse_url($raw);
        if (!is_array($parts) || !is_string($parts['host'] ?? null) || $parts['host'] === '' || isset($parts['user']) || isset($parts['pass'])) {
            $errors['target'] = 'validation.redirect.target';

            return null;
        }

        return $raw;
    }

    private function userId(): ?int
    {
        $actor = $this->actors->actor();

        return $actor->type === ActorType::User && $actor->id !== null ? $this->users->findByUuid($actor->id)?->id : null;
    }
}
