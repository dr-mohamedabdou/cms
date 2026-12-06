<?php

declare(strict_types=1);

namespace Cms\Auth;

use Cms\Auth\User\User;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Mail\MailerInterface;
use Cms\Contracts\Mail\MailException;
use Cms\Contracts\Mail\MailMessage;
use Cms\Contracts\Site\SiteContext;
use Psr\Log\LoggerInterface;

/**
 * Account emails, in the recipient's language. A failure to send is logged,
 * never shown to the visitor (it would reveal whether an account exists).
 */
final readonly class AuthMailer
{
    public function __construct(
        private MailerInterface $mailer,
        private TranslatorInterface $translator,
        private SiteContext $site,
        private LoggerInterface $logger,
    ) {}

    public function accountLocked(User $user, int $minutes): bool
    {
        return $this->send($user, 'mail.locked.subject', 'mail.locked.body', [
            'minutes' => $minutes,
            'reset_url' => $this->site->url('/password/forgot'),
        ]);
    }

    public function passwordReset(User $user, string $token): bool
    {
        return $this->send($user, 'mail.reset.subject', 'mail.reset.body', [
            'url' => $this->site->url('/password/reset/' . $token),
            'minutes' => 60,
        ]);
    }

    public function invitation(User $user, string $token, string $inviter): bool
    {
        return $this->send($user, 'mail.invite.subject', 'mail.invite.body', [
            'url' => $this->invitationUrl($token),
            'inviter' => $inviter,
            'days' => 7,
        ]);
    }

    public function invitationUrl(string $token): string
    {
        return $this->site->url('/invite/' . $token);
    }

    /**
     * @param array<string, string|int|float> $parameters
     */
    private function send(User $user, string $subjectKey, string $bodyKey, array $parameters): bool
    {
        $locale = $this->translator->supports($user->adminLocale) ? $user->adminLocale : $this->site->defaultLanguage;
        $parameters += ['site' => $this->site->name, 'name' => $user->displayName];
        try {
            $this->mailer->send(new MailMessage(
                $user->email,
                $this->translator->translate($subjectKey, $parameters, $locale),
                $this->translator->translate($bodyKey, $parameters, $locale),
                $user->displayName,
            ));

            return true;
        } catch (MailException | \InvalidArgumentException $e) {
            $this->logger->warning('Account email {type} could not be sent: {error}', ['type' => $subjectKey, 'error' => $e->getMessage(), 'user' => $user->uuid]);

            return false;
        }
    }
}
