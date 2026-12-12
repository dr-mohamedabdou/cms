<?php

declare(strict_types=1);

namespace Cms\Api\Http;

use Cms\Contracts\Site\SiteContext;
use Cms\Http\Exception\HttpException;
use Cms\I18n\LanguageRepository;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Request helpers shared by the API controllers: language, cursor
 * pagination, route parameters and JSON bodies (API_DOCUMENTATION.md §1).
 */
final readonly class ApiRequest
{
    public const int DEFAULT_LIMIT = 20;
    public const int MAX_LIMIT = 50;
    public const int MAX_BODY = 1048576;

    public function __construct(private LanguageRepository $languages, private SiteContext $site) {}

    /**
     * `?lang=`, else the best enabled match of Accept-Language, else the
     * site's default language.
     */
    public function language(ServerRequestInterface $request): string
    {
        $enabled = array_map(static fn($language): string => $language->code, $this->languages->enabled());
        $requested = $this->query($request, 'lang');
        if ($requested !== '') {
            if (!in_array($requested, $enabled, true)) {
                throw new HttpException(400, 'The language is not enabled on this site.');
            }

            return $requested;
        }
        foreach (self::acceptedLanguages($request->getHeaderLine('Accept-Language')) as $candidate) {
            foreach ([$candidate, explode('-', $candidate)[0]] as $code) {
                if (in_array($code, $enabled, true)) {
                    return $code;
                }
            }
        }

        return $this->site->defaultLanguage;
    }

    /**
     * @return array{limit: int, offset: int}
     */
    public function page(ServerRequestInterface $request): array
    {
        $limit = $this->query($request, 'limit');
        if ($limit !== '' && (preg_match('/^[0-9]{1,3}$/D', $limit) !== 1 || (int) $limit < 1 || (int) $limit > self::MAX_LIMIT)) {
            throw new HttpException(400, sprintf('limit must be between 1 and %d.', self::MAX_LIMIT));
        }
        $cursor = $this->query($request, 'cursor');
        $offset = 0;
        if ($cursor !== '') {
            $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
            if ($decoded === false || preg_match('/^o:([0-9]{1,7})$/D', $decoded, $m) !== 1) {
                throw new HttpException(400, 'The cursor is not valid.');
            }
            $offset = (int) $m[1];
        }

        return ['limit' => $limit === '' ? self::DEFAULT_LIMIT : (int) $limit, 'offset' => $offset];
    }

    /**
     * The cursor of the next page, or null after the last one.
     */
    public static function nextCursor(int $offset, int $limit, int $total): ?string
    {
        $next = $offset + $limit;

        return $next >= $total ? null : rtrim(strtr(base64_encode('o:' . $next), '+/', '-_'), '=');
    }

    public function parameter(ServerRequestInterface $request, string $name): string
    {
        $value = $request->getAttribute($name);

        return is_string($value) ? $value : '';
    }

    public function query(ServerRequestInterface $request, string $name): string
    {
        $value = $request->getQueryParams()[$name] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    /**
     * The JSON object in the request body.
     *
     * @return array<string, mixed>
     */
    public function body(ServerRequestInterface $request): array
    {
        $type = strtolower($request->getHeaderLine('Content-Type'));
        if (!str_starts_with($type, 'application/json')) {
            throw new HttpException(415, 'The request body must be JSON (application/json).');
        }
        $stream = $request->getBody();
        if ($stream->getSize() !== null && $stream->getSize() > self::MAX_BODY) {
            throw new HttpException(413, 'The request body is too large.');
        }
        $raw = $stream->read(self::MAX_BODY + 1);
        if (strlen($raw) > self::MAX_BODY) {
            throw new HttpException(413, 'The request body is too large.');
        }
        try {
            $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpException(400, 'The request body is not valid JSON.');
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new HttpException(400, 'The request body must be a JSON object.');
        }
        $object = [];
        foreach ($data as $key => $value) {
            $object[(string) $key] = $value;
        }

        return $object;
    }

    /**
     * The revision number in an `If-Match` header (`"7"` or `W/"7"`).
     */
    public function ifMatch(ServerRequestInterface $request): int
    {
        $header = trim($request->getHeaderLine('If-Match'));
        if ($header === '') {
            throw new HttpException(428, 'If-Match with the revision ETag is required.');
        }
        if (preg_match('/^(?:W\/)?"([0-9]{1,9})"$/D', $header, $m) !== 1) {
            throw new HttpException(412, 'The If-Match header does not name a revision.');
        }

        return (int) $m[1];
    }

    public static function etag(int $revision): string
    {
        return '"' . $revision . '"';
    }

    /**
     * @return list<string> language tags, most preferred first
     */
    private static function acceptedLanguages(string $header): array
    {
        $tags = [];
        foreach (array_slice(explode(',', $header), 0, 20) as $index => $part) {
            if (preg_match('/^\s*([A-Za-z]{1,8}(?:-[A-Za-z0-9]{1,8})*)\s*(?:;\s*q\s*=\s*([01](?:\.[0-9]{0,3})?))?\s*$/D', $part, $m) !== 1) {
                continue;
            }
            $quality = isset($m[2]) ? (float) $m[2] : 1.0;
            if ($quality > 0) {
                $tags[] = ['tag' => strtolower($m[1]), 'q' => $quality, 'i' => $index];
            }
        }
        usort($tags, static fn(array $a, array $b): int => [$b['q'], $a['i']] <=> [$a['q'], $b['i']]);

        return array_column($tags, 'tag');
    }
}
