<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

/**
 * Downloads over HTTPS with PHP's own stream wrapper (no cURL needed, so it
 * works on shared hosting): certificates are verified, redirects are not
 * followed, the connection gives up after 10 seconds of silence, and the
 * body is cut off past the limit.
 *
 * @internal
 */
final class HttpRegistryTransport implements RegistryTransport
{
    public const int TIMEOUT = 10;

    public function download(string $url, string $target, int $maxBytes): void
    {
        if (!str_starts_with($url, 'https://')) {
            throw new \RuntimeException('only https addresses are fetched');
        }
        if (!in_array('https', stream_get_wrappers(), true)) {
            throw new \RuntimeException('this server cannot make https requests (the openssl extension is missing)');
        }
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => self::TIMEOUT,
                'follow_location' => 0,
                'max_redirects' => 0,
                'ignore_errors' => true,
                'user_agent' => 'CMS registry client',
                'header' => "Accept: application/json, application/zip\r\n",
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $in = @fopen($url, 'rb', false, $context);
        if ($in === false) {
            $error = error_get_last();

            throw new \RuntimeException('the request failed' . ($error === null ? '' : ': ' . mb_substr($error['message'], 0, 200)));
        }
        try {
            $meta = stream_get_meta_data($in);
            $status = 0;
            foreach (is_array($meta['wrapper_data'] ?? null) ? $meta['wrapper_data'] : [] as $header) {
                if (is_string($header) && preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m) === 1) {
                    $status = (int) $m[1];
                }
            }
            if ($status !== 200) {
                throw new \RuntimeException('the server answered with status ' . $status);
            }
            $out = @fopen($target, 'xb');
            if ($out === false) {
                throw new \RuntimeException('the download cannot be written');
            }
            try {
                $written = 0;
                while (!feof($in)) {
                    $chunk = fread($in, 65536);
                    if ($chunk === false) {
                        throw new \RuntimeException('the download was interrupted');
                    }
                    $written += strlen($chunk);
                    if ($written > $maxBytes) {
                        throw new \RuntimeException('the file is larger than expected');
                    }
                    fwrite($out, $chunk);
                    if (($meta = stream_get_meta_data($in))['timed_out']) {
                        throw new \RuntimeException('the download timed out');
                    }
                }
            } catch (\RuntimeException $e) {
                fclose($out);
                @unlink($target);

                throw $e;
            }
            fclose($out);
        } finally {
            fclose($in);
        }
    }
}
