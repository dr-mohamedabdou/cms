<?php

declare(strict_types=1);

namespace Cms\Health;

/**
 * @internal
 */
enum HealthStatus: string
{
    case Ok = 'ok';
    case Warn = 'warn';
    case Fail = 'fail';

    public function severity(): int
    {
        return match ($this) {
            self::Ok => 0,
            self::Warn => 1,
            self::Fail => 2,
        };
    }

    public function worse(self $other): self
    {
        return $other->severity() > $this->severity() ? $other : $this;
    }
}
