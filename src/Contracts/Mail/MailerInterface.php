<?php

declare(strict_types=1);

namespace Cms\Contracts\Mail;

/** Sends mail through the site's configured transport. */
interface MailerInterface
{
    /**
     * Sends a message.
     *
     * @throws MailException when the message could not be handed to the transport
     */
    public function send(MailMessage $message): void;
}
