<?php

declare(strict_types=1);

namespace Cms\Console;

use Symfony\Component\Console\Command\Command;

/**
 * Implemented by service providers that contribute console commands.
 */
interface CommandProviderInterface
{
    /**
     * @return list<class-string<Command>>
     */
    public function commands(): array;
}
