<?php

declare(strict_types=1);

namespace Cms\Health\WebRoot;

use Cms\Foundation\Paths;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Runs the web-root check during a web request and keeps the result
 * (security review SR-09). Only a web request knows the document root and
 * this server's address, so the console, the scheduled snapshot and the
 * management API report the last stored result.
 *
 * System → Health checks on every view. The dashboard checks when the last
 * result is a day old or the document root has changed, so a site that was
 * moved is checked by the first administrator who signs in afterwards.
 *
 * @internal
 */
final readonly class WebRootMonitor
{
    public const int MAX_AGE_SECONDS = 86400;

    public function __construct(private WebRootExposure $exposure, private Paths $paths, private ClockInterface $clock) {}

    public function observe(ServerRequestInterface $request, bool $force = false): Exposure
    {
        $documentRoot = WebRootExposure::realDocumentRoot(ServerEnvironment::documentRoot($request));
        $last = $this->last();
        if (!$force && $last !== null && $last['document_root'] === $documentRoot
            && $this->clock->now()->getTimestamp() - $last['checked_at']->getTimestamp() < self::MAX_AGE_SECONDS) {
            return $last['exposure'];
        }

        $exposure = $this->exposure->detect($documentRoot, ServerEnvironment::requestOrigin($request), ServerEnvironment::probeOrigin($request));
        $this->save($exposure, $documentRoot);

        return $exposure;
    }

    /**
     * @return array{exposure: Exposure, document_root: string|null, checked_at: \DateTimeImmutable}|null
     */
    public function last(): ?array
    {
        $file = $this->file();
        $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        if (!is_array($data) || !is_string($data['exposure'] ?? null) || !is_string($data['checked_at'] ?? null)) {
            return null;
        }
        $exposure = Exposure::tryFrom($data['exposure']);
        $at = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $data['checked_at']);
        $root = $data['document_root'] ?? null;
        if ($exposure === null || $at === false || ($root !== null && !is_string($root))) {
            return null;
        }

        return ['exposure' => $exposure, 'document_root' => $root, 'checked_at' => $at];
    }

    private function save(Exposure $exposure, ?string $documentRoot): void
    {
        $file = $this->file();
        $directory = dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            return;
        }
        $data = [
            'exposure' => $exposure->value,
            'document_root' => $documentRoot,
            'checked_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
        ];
        $temporary = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temporary, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) === false || !@rename($temporary, $file)) {
            @unlink($temporary);
        }
    }

    private function file(): string
    {
        return $this->paths->storage('health/webroot.json');
    }
}
