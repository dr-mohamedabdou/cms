<?php

declare(strict_types=1);

namespace Cms\Mail;

use Cms\Contracts\Mail\MailerInterface;
use Cms\Contracts\Mail\MailMessage;
use Psr\Log\LoggerInterface;

/**
 * Development only ("log://default"): writes messages to the log instead of
 * sending them. Refused in production, because messages contain reset links.
 *
 * @internal
 */
final readonly class LogMailer implements MailerInterface
{
    public function __construct(private LoggerInterface $logger) {}

    public function send(MailMessage $message): void
    {
        $this->logger->info('Mail (log transport) to {to}: {subject}', ['to' => $message->to, 'subject' => $message->subject, 'body' => $message->text]);
    }
}
