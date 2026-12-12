<?php

declare(strict_types=1);

namespace Cms\Seo;

use Cms\Contracts\Validation\ValidationException;
use Cms\Media\MediaRepository;
use Cms\Settings\SettingsService;

/**
 * Reads and saves the site SEO settings (ADR-028). SettingsService
 * authorizes (system.settings.manage), audits and announces the change,
 * which flushes the page cache. The logo and default image are recorded as
 * media in use, so they cannot be deleted while set.
 */
final readonly class SeoSettingsService
{
    public const string MEDIA_SUBJECT = 'seo_setting';

    public function __construct(
        private SettingsService $settings,
        private MediaRepository $media,
    ) {}

    public function current(): SiteSeo
    {
        $type = $this->settings->string(SeoSettings::NAMESPACE, 'organization_type');
        $profiles = $this->settings->get(SeoSettings::NAMESPACE, 'profiles');

        return new SiteSeo(
            $this->settings->string(SeoSettings::NAMESPACE, 'organization_name'),
            in_array($type, SeoSettings::ORGANIZATION_TYPES, true) ? $type : 'Organization',
            $this->settings->string(SeoSettings::NAMESPACE, 'organization_logo'),
            is_array($profiles) ? array_values(array_filter($profiles, static fn(mixed $p): bool => is_string($p) && self::isProfileUrl($p))) : [],
            $this->settings->string(SeoSettings::NAMESPACE, 'default_image'),
            $this->settings->get(SeoSettings::NAMESPACE, 'discourage_indexing') === true,
            $this->settings->string(SeoSettings::NAMESPACE, 'robots_extra'),
        );
    }

    /**
     * @param array<string, mixed> $input organization_name, organization_type, organization_logo, profiles (one URL per line), default_image, discourage_indexing, robots_extra
     *
     * @throws ValidationException
     */
    public function save(array $input): void
    {
        $text = static fn(string $key): string => is_string($input[$key] ?? null) ? trim(str_replace(["\r\n", "\r"], "\n", $input[$key])) : '';
        $errors = [];
        $name = $text('organization_name');
        if (mb_strlen($name) > 191 || preg_match('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $name) === 1) {
            $errors['organization_name'] = 'validation.too_long';
        }
        $type = $text('organization_type');
        if (!in_array($type, SeoSettings::ORGANIZATION_TYPES, true)) {
            $errors['organization_type'] = 'validation.invalid';
        }
        $images = [];
        foreach (['organization_logo', 'default_image'] as $key) {
            $uuid = strtolower($text($key));
            if ($uuid !== '' && $this->media->existing([$uuid], ['image'], true) === []) {
                $errors[$key] = 'validation.media.reference';
            }
            $images[$key] = $uuid;
        }
        $profiles = [];
        foreach (explode("\n", $text('profiles')) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!self::isProfileUrl($line)) {
                $errors['profiles'] = 'validation.seo.profiles';
                break;
            }
            $profiles[] = $line;
        }
        $profiles = array_values(array_unique($profiles));
        if (count($profiles) > SeoSettings::MAX_PROFILES) {
            $errors['profiles'] = 'validation.seo.profiles';
        }
        $robots = $text('robots_extra');
        if (mb_strlen($robots) > SeoSettings::MAX_ROBOTS) {
            $errors['robots_extra'] = 'validation.too_long';
        } elseif (!self::isRobotsText($robots)) {
            $errors['robots_extra'] = 'validation.seo.robots';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $this->settings->setMany(SeoSettings::NAMESPACE, [
            'organization_name' => $name,
            'organization_type' => $type,
            'organization_logo' => $images['organization_logo'],
            'profiles' => $profiles,
            'default_image' => $images['default_image'],
            'discourage_indexing' => in_array($input['discourage_indexing'] ?? null, [true, '1', 'on'], true),
            'robots_extra' => $robots,
        ]);
        $this->media->replaceUsage(self::MEDIA_SUBJECT, 0, 'settings', $this->media->idsOf(array_values(array_filter($images))));
    }

    /** An https URL without credentials, spaces or quotes, up to 512 characters. */
    public static function isProfileUrl(string $url): bool
    {
        if (strlen($url) > 512 || preg_match('/^https:\/\/[^\s"\'<>\\\\]+$/D', $url) !== 1) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts) && is_string($parts['host'] ?? null) && !isset($parts['user']) && !isset($parts['pass']);
    }

    /**
     * Extra robots.txt lines: comments or `Field: value` lines with the
     * fields crawlers know, so the file stays parseable.
     */
    public static function isRobotsText(string $text): bool
    {
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                if (preg_match('/[\p{Cc}]/u', $line) === 1) {
                    return false;
                }
                continue;
            }
            if (preg_match('/^(User-agent|Disallow|Allow|Crawl-delay|Sitemap|Host|Clean-param):[ \t]*[^\p{Cc}]*$/Diu', $line) !== 1) {
                return false;
            }
        }

        return true;
    }
}
