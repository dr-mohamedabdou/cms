<?php

declare(strict_types=1);

namespace Cms\Foundation;

enum Environment: string
{
    case Production = 'production';
    case Staging = 'staging';
    case Development = 'development';
    case Testing = 'testing';

    public static function fromConfig(string $value): self
    {
        return self::tryFrom(strtolower(trim($value))) ?? self::Production;
    }

    public function isProduction(): bool
    {
        return $this === self::Production;
    }
}
