<?php

declare(strict_types=1);

namespace Cms\Management\Http;

use Cms\Http\Response\Responses;
use Cms\Management\ManagementException;
use Cms\Management\PairingService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * POST /api/manage/v1/pairing: the platform presents the one-time code and
 * its public key (API_DOCUMENTATION.md §4.2). ManagementMiddleware answers
 * 404 unless a code is waiting, and limits attempts per address.
 *
 * @internal
 */
final readonly class PairingController
{
    public function __construct(private PairingService $pairing, private Responses $responses) {}

    public function pair(ServerRequestInterface $request): ResponseInterface
    {
        $body = (string) $request->getBody();
        $input = strlen($body) <= 8192 ? json_decode($body, true) : null;
        if (!is_array($input)) {
            return $this->responses->problem(422, 'Unprocessable Content', 'The body must be a JSON object.', 'about:blank', ['code' => 'validation.management.body']);
        }
        try {
            return $this->responses->json($this->pairing->pair($input), 201);
        } catch (ManagementException $e) {
            return match (true) {
                str_starts_with($e->key, 'validation.') => $this->responses->problem(422, 'Unprocessable Content', $e->getMessage(), 'about:blank', ['code' => $e->key]),
                $e->key === 'management.error.already_paired' => $this->responses->problem(409, 'Conflict', $e->getMessage(), 'about:blank', ['code' => $e->key]),
                // No detail: a wrong, used or expired code all look the same.
                default => $this->responses->problem(401, 'Unauthorized', 'Pairing was refused.'),
            };
        }
    }
}
