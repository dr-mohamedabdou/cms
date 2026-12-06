<?php

declare(strict_types=1);

namespace Cms\Mail;

use Cms\Contracts\Mail\MailerInterface;
use Cms\Contracts\Mail\MailException;
use Cms\Contracts\Mail\MailMessage;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * @internal
 */
final readonly class SymfonyMailer implements MailerInterface
{
    public function __construct(private TransportInterface $transport, private Address $from) {}

    public function send(MailMessage $message): void
    {
        $email = (new Email())
            ->from($this->from)
            ->to(new Address($message->to, $message->toName ?? ''))
            ->subject($message->subject)
            ->text($message->text);

        try {
            $this->transport->send($email);
        } catch (TransportExceptionInterface $e) {
            throw new MailException('The email could not be sent.', 0, $e);
        }
    }
}
