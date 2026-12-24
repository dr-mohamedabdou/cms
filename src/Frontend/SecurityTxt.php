<?php

declare(strict_types=1);

namespace Cms\Frontend;

use Cms\Contracts\Site\SiteContext;
use Cms\Foundation\Config\Config;
use Cms\Foundation\Config\ConfigException;
use Psr\Clock\ClockInterface;

/**
 * The site's `/.well-known/security.txt` (RFC 9116), built from the
 * operator's `security.disclosure` configuration: where to report a
 * vulnerability in this site. It is not the CMS vendor's address, which is in
 * docs/SECURITY.md §14. With no contact, or once the expiry date has passed,
 * there is no file: an out-of-date one would send reports nowhere. A malformed
 * entry is a configuration error, not something to drop quietly.
 *
 * @internal
 */
final readonly class SecurityTxt
{
    public const string PATH = '/.well-known/security.txt';

    private const string CONFIG = 'security.disclosure';

    /** Values RFC 9116 allows for Contact (§2.5.3). */
    private const string CONTACT = '#^(mailto:[^\s@]+@[^\s@]+|https://[^\s]+|tel:\+?[0-9 ()-]{3,40})$#Di';

    private const string HTTPS = '#^https://[^\s]+$#Di';

    public function __construct(
        private Config $config,
        private ClockInterface $clock,
        private SiteContext $site,
    ) {}

    /**
     * The file's text, or null when the site publishes none.
     *
     * @throws ConfigException when an entry is malformed
     */
    public function text(): ?string
    {
        $contacts = $this->config->stringList(self::CONFIG . '.contact');
        if ($contacts === []) {
            return null;
        }
        $expires = $this->expires();
        if ($expires <= $this->clock->now()) {
            return null;
        }

        $lines = [];
        foreach ($contacts as $contact) {
            if (preg_match(self::CONTACT, $contact) !== 1) {
                throw new ConfigException(sprintf('Config "%s.contact" holds "%s", which is not a mailto:, https:// or tel: address.', self::CONFIG, $contact));
            }
            $lines[] = 'Contact: ' . $contact;
        }
        $lines[] = 'Expires: ' . $expires->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        foreach (['encryption' => 'Encryption', 'policy' => 'Policy', 'acknowledgments' => 'Acknowledgments'] as $key => $field) {
            $value = $this->config->string(self::CONFIG . '.' . $key);
            if ($value === '') {
                continue;
            }
            if (preg_match(self::HTTPS, $value) !== 1) {
                throw new ConfigException(sprintf('Config "%s.%s" must be an https:// address.', self::CONFIG, $key));
            }
            $lines[] = $field . ': ' . $value;
        }
        $languages = $this->config->string(self::CONFIG . '.preferred_languages');
        if ($languages !== '') {
            if (preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})*(, ?[a-z]{2,3}(-[A-Za-z0-9]{2,8})*)*$/D', $languages) !== 1) {
                throw new ConfigException(sprintf('Config "%s.preferred_languages" must be language tags separated by commas, such as "en, ar".', self::CONFIG));
            }
            $lines[] = 'Preferred-Languages: ' . $languages;
        }
        $lines[] = 'Canonical: ' . $this->site->url(self::PATH);

        return implode("\n", $lines) . "\n";
    }

    private function expires(): \DateTimeImmutable
    {
        $value = $this->config->string(self::CONFIG . '.expires');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            throw new ConfigException(sprintf('Config "%s.expires" must be a date (YYYY-MM-DD) when a contact is set; RFC 9116 requires it.', self::CONFIG));
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new ConfigException(sprintf('Config "%s.expires" is not a real date.', self::CONFIG));
        }

        // Valid through the whole day named.
        return $date->modify('+1 day');
    }
}
