<?php

declare(strict_types=1);

namespace Cms\Admin\Http;

use Cms\Auth\AuthenticationService;
use Cms\Auth\Http\AuthPage;
use Cms\Auth\User\User;
use Cms\Session\Session;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Shared plumbing for admin screens: rendering in the shell, flash messages,
 * Post/Redirect/Get, form input, pagination and the sudo check.
 *
 * @internal
 */
final readonly class AdminPage
{
    public const int PER_PAGE = 25;

    public function __construct(private AuthPage $page, private AuthenticationService $auth) {}

    /**
     * @param array<string, mixed> $context
     */
    public function render(ServerRequestInterface $request, string $template, array $context = [], int $status = 200): ResponseInterface
    {
        return $this->page->render($request, $template, $context, $status);
    }

    public function redirect(ServerRequestInterface $request, string $path): ResponseInterface
    {
        return $this->page->redirect($request, $path);
    }

    /**
     * @param 'success'|'info'|'warning'|'danger' $level
     * @param array<string, string|int|float> $parameters
     */
    public function flash(ServerRequestInterface $request, string $level, string $key, array $parameters = []): void
    {
        $this->session($request)->flash($level, $key, $parameters);
    }

    public function session(ServerRequestInterface $request): Session
    {
        return $this->page->session($request);
    }

    public function user(ServerRequestInterface $request): User
    {
        return $this->page->user($request);
    }

    public function locale(ServerRequestInterface $request): string
    {
        return $this->page->locale($request);
    }

    public function input(ServerRequestInterface $request, string $field): string
    {
        return $this->page->input($request, $field);
    }

    /**
     * A list field (checkboxes, multi-selects): only string values are kept.
     *
     * @return list<string>
     */
    public function inputList(ServerRequestInterface $request, string $field): array
    {
        $body = $request->getParsedBody();
        $value = is_array($body) ? ($body[$field] ?? []) : [];

        return array_values(array_filter(is_array($value) ? $value : [], is_string(...)));
    }

    /**
     * A map field such as name[en], name[ar].
     *
     * @return array<string, string>
     */
    public function inputMap(ServerRequestInterface $request, string $field): array
    {
        $body = $request->getParsedBody();
        $value = is_array($body) ? ($body[$field] ?? []) : [];
        $map = [];
        foreach (is_array($value) ? $value : [] as $key => $text) {
            if (is_string($key) && is_string($text)) {
                $map[$key] = $text;
            }
        }

        return $map;
    }

    /**
     * A route parameter (e.g. {uuid}).
     */
    public function parameter(ServerRequestInterface $request, string $name): string
    {
        $value = $request->getAttribute($name);

        return is_string($value) ? $value : '';
    }

    public function query(ServerRequestInterface $request, string $name): string
    {
        $value = $request->getQueryParams()[$name] ?? '';

        return is_string($value) ? trim(mb_substr($value, 0, 191)) : '';
    }

    /**
     * The requested page number (1-based) and pagination data for the template.
     *
     * @param array<string, string> $query filters to keep in the page links
     *
     * @return array{page: int, offset: int, limit: int, pages: int, total: int, query: array<string, string>}
     */
    public function pagination(ServerRequestInterface $request, int $total, array $query = [], int $perPage = self::PER_PAGE): array
    {
        $pages = max(1, (int) ceil($total / $perPage));
        $raw = $request->getQueryParams()['page'] ?? '1';
        $page = is_string($raw) && preg_match('/^\d{1,6}$/D', $raw) === 1 ? min(max(1, (int) $raw), $pages) : 1;

        return ['page' => $page, 'offset' => ($page - 1) * $perPage, 'limit' => $perPage, 'pages' => $pages, 'total' => $total, 'query' => array_filter($query, static fn(string $v): bool => $v !== '')];
    }

    /**
     * Null when the user confirmed their password in the last 15 minutes;
     * otherwise a redirect to the confirmation page, returning to $returnPath.
     */
    public function requireSudo(ServerRequestInterface $request, string $returnPath): ?ResponseInterface
    {
        if ($this->auth->inSudoMode($this->session($request))) {
            return null;
        }
        $this->flash($request, 'info', 'sudo.required');

        return $this->redirect($request, '/sudo?next=' . rawurlencode($returnPath));
    }
}
