<?php

declare(strict_types=1);

namespace Cms\Http\Response;

use Psr\Http\Message\ResponseInterface;

/**
 * Sends a PSR-7 response through the PHP SAPI.
 */
final class ResponseEmitter
{
    private const int CHUNK_SIZE = 8192;

    public function emit(ResponseInterface $response, bool $withBody = true): void
    {
        if (headers_sent($file, $line)) {
            throw new \RuntimeException(sprintf('Headers already sent in %s:%d.', $file, $line));
        }
        if (ob_get_level() > 0 && ob_get_length() > 0) {
            throw new \RuntimeException('Output was produced before the response was emitted.');
        }

        // Do not advertise the PHP version (expose_php can only be changed in php.ini).
        header_remove('X-Powered-By');

        $status = $response->getStatusCode();
        header(sprintf(
            'HTTP/%s %d%s',
            $response->getProtocolVersion(),
            $status,
            $response->getReasonPhrase() !== '' ? ' ' . $response->getReasonPhrase() : '',
        ), true, $status);

        foreach ($response->getHeaders() as $name => $values) {
            $replace = strcasecmp($name, 'Set-Cookie') !== 0;
            foreach ($values as $value) {
                header($name . ': ' . $value, $replace, $status);
                $replace = false;
            }
        }

        if (!$withBody || in_array($status, [204, 304], true) || ($status >= 100 && $status < 200)) {
            return;
        }

        $body = $response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        while (!$body->eof()) {
            echo $body->read(self::CHUNK_SIZE);
            if (connection_status() !== CONNECTION_NORMAL) {
                break;
            }
        }
    }
}
