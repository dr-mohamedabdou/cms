<?php

declare(strict_types=1);

namespace Cms\Extension\Api\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Responses for plugin routes. Templates are named "@{slug}/…" and live in
 * the plugin's views/ directory. Auto-escaping is always on.
 *
 * @api
 */
interface Responder
{
    /**
     * Renders an admin page. The template should extend "admin/layout.html.twig"
     * and set `page_title` to a translation key.
     *
     * @param array<string, mixed> $context
     */
    public function admin(ServerRequestInterface $request, string $template, array $context = [], int $status = 200): ResponseInterface;

    /**
     * Renders a template to a string (for hooks and blocks).
     *
     * @param array<string, mixed> $context
     */
    public function render(string $template, array $context = []): string;

    /**
     * A JSON response.
     *
     * @param array<string, mixed>|list<mixed> $data
     */
    public function json(array $data, int $status = 200): ResponseInterface;

    /** An HTML response; the HTML must already be escaped. */
    public function html(string $html, int $status = 200): ResponseInterface;

    /** Redirects to a site-relative path; the base path is added. */
    public function redirect(ServerRequestInterface $request, string $path, int $status = 303): ResponseInterface;

    /** A flash message shown on the next admin page. */
    public function flash(ServerRequestInterface $request, string $level, string $key): void;

    /** A form field or query value as a string ("" when absent or not a string). */
    public function input(ServerRequestInterface $request, string $name): string;

    /**
     * A list field ("name[]", such as a group of checkboxes) as strings;
     * values that are not strings are left out, and so is everything after
     * the first 100.
     *
     * @return list<string>
     */
    public function inputList(ServerRequestInterface $request, string $name): array;

    /**
     * A file download (Content-Disposition: attachment). The file name is
     * reduced to letters, digits, ".", "-" and "_"; the response is not
     * cached and not sniffed.
     */
    public function download(string $filename, string $contentType, string $body): ResponseInterface;

    /** A route placeholder's value. */
    public function parameter(ServerRequestInterface $request, string $name): string;
}
