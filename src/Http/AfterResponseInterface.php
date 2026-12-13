<?php

declare(strict_types=1);

namespace Cms\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Work done after the response has been sent to the client (the pseudo-cron,
 * ADR-030). It runs only from {@see HttpKernel::run()}, never in tests that
 * call handle(). It must be cheap to decide and must not throw.
 *
 * @internal
 */
interface AfterResponseInterface
{
    /** Decided before the connection is closed; keep it cheap (no database query). */
    public function shouldRun(ServerRequestInterface $request, ResponseInterface $response): bool;

    public function run(ServerRequestInterface $request, ResponseInterface $response): void;
}
