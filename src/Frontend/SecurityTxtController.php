<?php

declare(strict_types=1);

namespace Cms\Frontend;

use Cms\Http\Exception\NotFoundHttpException;
use Cms\Http\Response\Responses;
use Psr\Http\Message\ResponseInterface;

/**
 * Serves {@see SecurityTxt}, or 404 when the site publishes none. A physical
 * public/.well-known/security.txt is served by the web server instead.
 */
final readonly class SecurityTxtController
{
    public function __construct(
        private SecurityTxt $securityTxt,
        private Responses $responses,
    ) {}

    public function __invoke(): ResponseInterface
    {
        $text = $this->securityTxt->text();
        if ($text === null) {
            throw new NotFoundHttpException();
        }

        return $this->responses->text($text)
            ->withHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->withHeader('Cache-Control', 'max-age=3600');
    }
}
