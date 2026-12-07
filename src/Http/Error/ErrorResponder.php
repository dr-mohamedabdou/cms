<?php

declare(strict_types=1);

namespace Cms\Http\Error;

use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Validation\ValidationException;
use Cms\Foundation\Application;
use Cms\Http\Exception\HttpException;
use Cms\Http\RequestAttribute;
use Cms\Http\Response\Responses;
use Cms\Http\Routing\BasePath;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Converts exceptions into responses.
 *
 *  - API requests (/api/... or JSON clients) get RFC 9457 problem+json.
 *  - Everything else gets a minimal, accessible HTML page.
 *  - Internal details (class, message, trace) are shown only when debug is enabled,
 *    and never in production unless the client IP is in app.debug_ips.
 *  - Server errors are logged with the request ID; the ID is shown to the user so
 *    support can correlate reports with logs.
 */
final class ErrorResponder
{
    public function __construct(
        private readonly Application $app,
        private readonly Responses $responses,
        private readonly LoggerInterface $logger,
    ) {}

    public function respond(\Throwable $error, ServerRequestInterface $request): ResponseInterface
    {
        $status = match (true) {
            $error instanceof HttpException => $error->statusCode(),
            $error instanceof AuthorizationException => 403,
            $error instanceof ValidationException => 422,
            default => 500,
        };
        $requestId = $request->getAttribute(RequestAttribute::REQUEST_ID);
        $requestId = is_string($requestId) ? $requestId : null;

        $this->log($error, $status, $request);

        $title = self::reasonPhrase($status);
        $detail = $error instanceof HttpException && $error->getMessage() !== ''
            ? $error->getMessage()
            : ($status >= 500 ? 'An unexpected error occurred. Please try again later.' : null);

        $debug = $this->shouldExposeDetails($request) ? self::debugData($error) : null;

        if ($this->wantsJson($request)) {
            $extensions = ['instance' => BasePath::routePath($request)];
            if ($requestId !== null) {
                $extensions['request_id'] = $requestId;
            }
            if ($error instanceof ValidationException) {
                $extensions['errors'] = $error->errors;
            }
            if ($debug !== null) {
                $extensions['debug'] = $debug;
            }
            $response = $this->responses->problem($status, $title, $detail, 'about:blank', $extensions);
        } else {
            $response = $this->responses->html($this->renderHtml($status, $title, $detail, $requestId, $debug), $status);
        }

        if ($error instanceof HttpException) {
            foreach ($error->headers() as $name => $value) {
                $response = $response->withHeader($name, $value);
            }
        }

        return $response->withHeader('Cache-Control', 'no-store');
    }

    private function log(\Throwable $error, int $status, ServerRequestInterface $request): void
    {
        $context = [
            'exception' => $error,
            'status' => $status,
            'method' => $request->getMethod(),
            'path' => $request->getUri()->getPath(),
        ];
        if ($status >= 500) {
            $this->logger->error('Unhandled {status} error: ' . $error::class, $context);
        } else {
            unset($context['exception']);
            $this->logger->debug('HTTP {status} for {method} {path}', $context);
        }
    }

    /** API paths, and clients that ask for JSON rather than HTML. */
    public static function wantsJson(ServerRequestInterface $request): bool
    {
        $path = BasePath::routePath($request);
        if ($path === '/api' || str_starts_with($path, '/api/')) {
            return true;
        }
        $accept = strtolower($request->getHeaderLine('Accept'));

        return (str_contains($accept, 'application/json') || str_contains($accept, '+json'))
            && !str_contains($accept, 'text/html');
    }

    private function shouldExposeDetails(ServerRequestInterface $request): bool
    {
        if (!$this->app->isDebug()) {
            return false;
        }
        if (!$this->app->environment()->isProduction()) {
            return true;
        }
        $ip = $request->getServerParams()['REMOTE_ADDR'] ?? null;

        return is_string($ip) && in_array($ip, $this->app->config->stringList('app.debug_ips'), true);
    }

    /**
     * @return array{class: string, message: string, file: string, line: int, trace: list<string>}
     */
    private static function debugData(\Throwable $error): array
    {
        return [
            'class' => $error::class,
            'message' => $error->getMessage(),
            'file' => $error->getFile(),
            'line' => $error->getLine(),
            'trace' => array_slice(explode("\n", $error->getTraceAsString()), 0, 30),
        ];
    }

    /**
     * @param array{class: string, message: string, file: string, line: int, trace: list<string>}|null $debug
     */
    private function renderHtml(int $status, string $title, ?string $detail, ?string $requestId, ?array $debug): string
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');

        $body = '<h1>' . $e((string) $status) . ' — ' . $e($title) . '</h1>';
        if ($detail !== null) {
            $body .= '<p>' . $e($detail) . '</p>';
        }
        if ($requestId !== null) {
            $body .= '<p class="ref">Reference: <code>' . $e($requestId) . '</code></p>';
        }
        if ($debug !== null) {
            $body .= '<section aria-label="Debug information"><h2>' . $e($debug['class']) . '</h2><p>' . $e($debug['message'])
                . '</p><p><code>' . $e($debug['file']) . ':' . $debug['line'] . '</code></p><pre>'
                . $e(implode("\n", $debug['trace'])) . '</pre></section>';
        }

        return <<<HTML
            <!DOCTYPE html>
            <html lang="en" dir="ltr">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="robots" content="noindex">
            <title>{$e((string) $status)} — {$e($title)}</title>
            <style>
            body{font-family:system-ui,-apple-system,"Segoe UI",Tahoma,sans-serif;margin:0;padding:3rem 1.5rem;color:#1f2328;background:#fff;line-height:1.5}
            main{max-width:48rem;margin-inline:auto}
            h1{font-size:1.75rem;margin-block:0 1rem}
            .ref{color:#57606a;font-size:.9rem}
            pre{overflow:auto;background:#f6f8fa;padding:1rem;font-size:.8rem}
            </style>
            </head>
            <body>
            <main id="main">{$body}</main>
            </body>
            </html>
            HTML;
    }

    private static function reasonPhrase(int $status): string
    {
        return match ($status) {
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            409 => 'Conflict',
            413 => 'Content Too Large',
            419 => 'Page Expired',
            422 => 'Unprocessable Content',
            429 => 'Too Many Requests',
            503 => 'Service Unavailable',
            default => $status >= 500 ? 'Internal Server Error' : 'Error',
        };
    }
}
