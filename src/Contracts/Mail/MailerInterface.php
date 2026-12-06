<?php

declare(strict_types=1);

namespace Cms\Contracts\Mail;

interface MailerInterface
{
    /**
     * @throws MailException when the message could not be handed to the transport
     */
    public function send(MailMessage $message): void;
}
