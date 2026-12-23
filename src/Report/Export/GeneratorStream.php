<?php

declare(strict_types=1);

namespace Cms\Report\Export;

use Psr\Http\Message\StreamInterface;

/**
 * A read-only response body fed by a generator of string chunks, so an
 * export is written as it is read and never held in memory (ADR-036).
 *
 * @internal
 */
final class GeneratorStream implements StreamInterface
{
    private string $buffer = '';
    private int $position = 0;
    private bool $started = false;

    /**
     * @param \Generator<int, string> $chunks
     */
    public function __construct(private ?\Generator $chunks) {}

    public function __toString(): string
    {
        return $this->getContents();
    }

    public function close(): void
    {
        $this->chunks = null;
        $this->buffer = '';
    }

    public function detach()
    {
        $this->close();

        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        $this->fill(1);

        return $this->buffer === '';
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new \RuntimeException('This stream cannot seek.');
    }

    public function rewind(): void
    {
        if ($this->position !== 0) {
            throw new \RuntimeException('This stream cannot rewind.');
        }
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new \RuntimeException('This stream is read-only.');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        $this->fill($length);
        $out = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, strlen($out));
        $this->position += strlen($out);

        return $out;
    }

    public function getContents(): string
    {
        $out = '';
        while (!$this->eof()) {
            $out .= $this->read(65536);
        }

        return $out;
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }

    private function fill(int $length): void
    {
        while (strlen($this->buffer) < $length && $this->chunks !== null) {
            if ($this->started) {
                $this->chunks->next();
            }
            $this->started = true;
            if (!$this->chunks->valid()) {
                $this->chunks = null;

                return;
            }
            $this->buffer .= $this->chunks->current();
        }
    }
}
