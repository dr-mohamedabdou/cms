<?php

declare(strict_types=1);

namespace Cms\Session;

/**
 * The session and route path of the request being handled, for services
 * that are not handed the request, such as the plugin visitor (ADR-033).
 * SessionMiddleware sets it and clears it when the request ends; outside a
 * web request it holds nothing.
 */
final class CurrentSession
{
    private ?Session $session = null;
    private string $path = '';
    private string $basePath = '';

    /** @var array<array-key, mixed> */
    private array $query = [];

    /**
     * @param array<array-key, mixed> $query the request's query parameters
     */
    public function set(?Session $session, string $path = '', string $basePath = '', array $query = []): void
    {
        $this->session = $session;
        $this->path = $session === null ? '' : $path;
        $this->basePath = $session === null ? '' : $basePath;
        $this->query = $session === null ? [] : $query;
    }

    /**
     * A query parameter of the request (ADR-039): its value when it is a
     * single string, otherwise "".
     */
    public function query(string $name): string
    {
        $value = $this->query[$name] ?? '';

        return is_string($value) ? $value : '';
    }

    public function session(): ?Session
    {
        return $this->session;
    }

    /** The directory the site is served from ("" at the domain root, "/cms" in a subdirectory). */
    public function basePath(): string
    {
        return $this->basePath;
    }

    /** The request's route path, without the base path; "" outside a request. */
    public function path(): string
    {
        return $this->path;
    }
}
