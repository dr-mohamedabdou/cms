<?php

declare(strict_types=1);

namespace Cms\Contracts\Mail;

/**
 * A plain-text email. HTML mail is added when templates need it.
 */
final readonly class MailMessage
{
    public function __construct(
        public string $to,
        public string $subject,
        public string $text,
        public ?string $toName = null,
    ) {
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Invalid recipient address.');
        }
        if (preg_match('/[\r\n]/', $subject . ($toName ?? '')) === 1) {
            throw new \InvalidArgumentException('Header values must not contain line breaks.');
        }
    }
}
