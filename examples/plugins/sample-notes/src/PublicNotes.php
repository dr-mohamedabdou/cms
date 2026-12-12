<?php

declare(strict_types=1);

namespace SampleNotes;

use Cms\Extension\Api\PluginContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** The public page at /sample-notes, as JSON to keep the example short. */
final class PublicNotes
{
    public function index(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $titles = array_map(
            static fn(array $row): string => is_string($row['title'] ?? null) ? $row['title'] : '',
            $context->database()->table('notes')->select('title')->orderBy('id')->limit(100)->get(),
        );

        return $context->http()->json(['heading' => $context->settings()->get('heading'), 'notes' => $titles]);
    }
}
