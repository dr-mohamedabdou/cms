<?php

declare(strict_types=1);

namespace Cms\Logging;

use Cms\Foundation\RequestContext;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

final class RequestIdProcessor implements ProcessorInterface
{
    public function __construct(private readonly RequestContext $context) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        $id = $this->context->requestId();
        if ($id === null) {
            return $record;
        }

        return $record->with(extra: [...$record->extra, 'request_id' => $id]);
    }
}
