<?php

declare(strict_types=1);

namespace Cms\Http\Response;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Convenience factory for common responses.
 */
final class Responses
{
    public const int JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(
        private readonly ResponseFactoryInterface $responses,
        private readonly StreamFactoryInterface $streams,
    ) {}

    public function html(string $html, int $status = 200): ResponseInterface
    {
        return $this->responses->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withBody($this->streams->createStream($html));
    }

    public function text(string $text, int $status = 200): ResponseInterface
    {
        return $this->responses->createResponse($status)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withBody($this->streams->createStream($text));
    }

    public function json(mixed $data, int $status = 200): ResponseInterface
    {
        return $this->responses->createResponse($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withBody($this->streams->createStream(json_encode($data, self::JSON_FLAGS)));
    }

    /**
     * RFC 9457 problem details.
     *
     * @param array<string, mixed> $extensions
     */
    public function problem(int $status, string $title, ?string $detail = null, string $type = 'about:blank', array $extensions = []): ResponseInterface
    {
        $body = ['type' => $type, 'title' => $title, 'status' => $status];
        if ($detail !== null && $detail !== '') {
            $body['detail'] = $detail;
        }
        $body += $extensions;

        return $this->responses->createResponse($status)
            ->withHeader('Content-Type', 'application/problem+json; charset=utf-8')
            ->withBody($this->streams->createStream(json_encode($body, self::JSON_FLAGS)));
    }

    public function redirect(string $location, int $status = 302): ResponseInterface
    {
        if (!in_array($status, [301, 302, 303, 307, 308], true)) {
            throw new \InvalidArgumentException('Invalid redirect status.');
        }
        if (preg_match('/[\r\n]/', $location) === 1) {
            throw new \InvalidArgumentException('Invalid redirect location.');
        }

        return $this->responses->createResponse($status)->withHeader('Location', $location);
    }

    public function empty(int $status = 204): ResponseInterface
    {
        return $this->responses->createResponse($status);
    }
}
