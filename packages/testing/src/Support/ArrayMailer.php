<?php

declare(strict_types=1);

namespace Cms\Testing\Support;

use Cms\Contracts\Mail\MailerInterface;
use Cms\Contracts\Mail\MailMessage;

/**
 * Test double: keeps sent messages in memory.
 *
 * @internal the core's own test support; a plugin's tests use PluginTestCase
 */
final class ArrayMailer implements MailerInterface
{
    /** @var list<MailMessage> */
    public array $sent = [];

    public function send(MailMessage $message): void
    {
        $this->sent[] = $message;
    }

    public function last(): ?MailMessage
    {
        return $this->sent === [] ? null : $this->sent[array_key_last($this->sent)];
    }

    /**
     * The first 64-hex token found in a link in the last message.
     */
    public function lastToken(): ?string
    {
        $last = $this->last();

        return $last !== null && preg_match('#/([a-f0-9]{64})\b#', $last->text, $m) === 1 ? $m[1] : null;
    }
}
