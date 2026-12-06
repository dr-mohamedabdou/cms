<?php

declare(strict_types=1);

namespace Cms\Mail;

use Cms\Contracts\Mail\MailerInterface;
use Cms\Foundation\Application;
use Cms\Foundation\Config\Config;
use Cms\Foundation\Config\ConfigException;
use Cms\Foundation\Environment;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Address;

final class MailerFactory
{
    private function __construct() {}

    public static function create(Config $config, Application $app, LoggerInterface $logger): MailerInterface
    {
        $dsn = $config->string('mail.dsn', 'native://default');
        if (str_starts_with($dsn, 'log://')) {
            if ($app->environment() === Environment::Production) {
                throw new ConfigException('mail.dsn "log://" is not allowed in production: it would write password-reset links to the log.');
            }

            return new LogMailer($logger);
        }

        $from = $config->string('mail.from_address');
        if ($from === '') {
            $host = parse_url($config->string('app.url'), PHP_URL_HOST);
            $from = 'no-reply@' . (is_string($host) && $host !== '' ? $host : 'localhost');
        }

        return new SymfonyMailer(Transport::fromDsn($dsn), new Address($from, $config->string('mail.from_name', $config->string('app.name', 'CMS'))));
    }
}
