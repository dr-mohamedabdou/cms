<?php

declare(strict_types=1);

namespace Cms\Content\Field\Type;

use Cms\Content\Markup\InlineMarkup;
use Cms\Contracts\Content\FieldContext;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Validation\ValidationException;

/**
 * A link target with optional text: `{"url": "...", "text": "..."}`. The
 * target follows the inline markup rules (https, http, mailto, tel, a
 * site-relative path or a fragment). Form input is `url` and `text`.
 */
final class LinkField extends AbstractFieldType
{
    public function name(): string
    {
        return 'link';
    }

    public function normalize(mixed $input, FieldDefinition $field, FieldContext $context): mixed
    {
        if ($input === null || $input === '') {
            return null;
        }
        if (!is_array($input)) {
            throw ValidationException::single('', 'validation.invalid');
        }
        $url = self::string($input['url'] ?? null);
        $text = self::string($input['text'] ?? null);
        self::assertPrintable($text, false);
        if ($url === '' && $text === '') {
            return null;
        }
        if ($url === '' || !InlineMarkup::isAllowedTarget($url)) {
            throw ValidationException::single('url', 'validation.content.link_target');
        }
        if (mb_strlen($text) > 191) {
            throw ValidationException::single('text', 'validation.too_long');
        }

        return ['url' => $url, 'text' => $text];
    }
}
