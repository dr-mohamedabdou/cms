<?php

declare(strict_types=1);

namespace CmsDirectory;

use Cms\Extension\Api\PluginContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * A person's contact card (vCard 4.0, RFC 6350) at /directory/vcard/{person}:
 * only published, public profiles, and only the contact details the site
 * shows. Text is escaped and lines are folded at 75 octets.
 */
final class VCard
{
    public function person(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $uuid = strtolower($context->http()->parameter($request, 'person'));
        $item = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid) === 1 ? $context->content()->find($uuid) : null;
        if ($item === null || ($item['type'] ?? null) !== Schema::PERSON || ($item['status'] ?? null) !== 'published') {
            return $context->http()->html('', 404);
        }
        $person = PersonView::from($item, Privacy::of($context));
        $unit = null;
        if ($person->unit !== null) {
            $found = $context->content()->find($person->unit);
            $unit = $found !== null && ($found['type'] ?? null) === Schema::UNIT && ($found['status'] ?? null) === 'published' ? UnitView::from($found) : null;
        }

        return $context->http()->download('contact-' . substr($person->uuid, 0, 8) . '.vcf', 'text/vcard; charset=utf-8', $this->card($context, $person, $unit));
    }

    public function card(PluginContext $context, PersonView $person, ?UnitView $unit): string
    {
        [$family, $given] = $person->names();
        $lines = ['BEGIN:VCARD', 'VERSION:4.0', 'KIND:individual'];
        $lines[] = 'FN:' . self::text($person->title);
        $lines[] = 'N:' . self::text($family) . ';' . self::text($given) . ';;;';
        if ($person->language !== '') {
            $lines[] = 'LANG:' . self::text($person->language);
        }
        if ($person->position !== '') {
            $lines[] = 'TITLE:' . self::text($person->position);
        }
        $organization = $context->site()->name;
        if ($organization !== '' || $unit !== null) {
            $lines[] = 'ORG:' . self::text($organization) . ($unit !== null ? ';' . self::text($unit->title) : '');
        }
        if ($person->email !== '') {
            $lines[] = 'EMAIL;TYPE=work:' . self::text($person->email);
        }
        if ($person->dial() !== '') {
            $lines[] = 'TEL;VALUE=uri;TYPE=work,voice:tel:' . $person->dial();
        }
        if ($person->office !== '') {
            $lines[] = 'NOTE:' . self::text($person->office);
        }
        if ($person->url !== '') {
            $lines[] = 'URL:' . self::text($context->site()->url($person->url));
        }
        $lines[] = 'UID:urn:uuid:' . $person->uuid;
        $lines[] = 'END:VCARD';

        return implode("\r\n", array_map(self::fold(...), $lines)) . "\r\n";
    }

    /** Escapes a text value (RFC 6350 §3.4); control characters are dropped. */
    public static function text(string $value): string
    {
        $value = preg_replace('/\r\n?/', "\n", $value) ?? '';
        $value = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $value) ?? '';

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $value);
    }

    /** Folds a line at 75 octets without splitting a UTF-8 character (RFC 6350 §3.2). */
    public static function fold(string $line): string
    {
        $parts = [];
        $current = '';
        foreach (mb_str_split($line, 1, 'UTF-8') as $char) {
            if (strlen($current) + strlen($char) > ($parts === [] ? 75 : 74)) {
                $parts[] = $current;
                $current = '';
            }
            $current .= $char;
        }
        $parts[] = $current;

        return implode("\r\n ", $parts);
    }
}
