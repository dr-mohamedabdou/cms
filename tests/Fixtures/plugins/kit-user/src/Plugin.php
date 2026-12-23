<?php

declare(strict_types=1);

namespace KitUser;

// The test kit outside tests/ is refused.
final class Plugin
{
    public function helper(): string
    {
        return \Cms\Testing\TestUser::PASSWORD;
    }
}
