<?php

declare(strict_types=1);

namespace Cms\Media\Field;

use Cms\Content\Field\Type\AbstractFieldType;
use Cms\Contracts\Content\FieldContext;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Content\IndexValue;
use Cms\Contracts\Validation\ValidationException;
use Cms\Media\MediaLookup;
use Cms\Media\Upload\FileType;

/**
 * An ordered list of images, stored as UUIDs. The form sends one UUID per
 * line. Config: `max` (1 to 100, default 50). Only public images are
 * accepted (ADR-026).
 */
final class GalleryField extends AbstractFieldType
{
    public const int DEFAULT_MAX = 50;

    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public function __construct(private readonly MediaLookup $lookup) {}

    public function name(): string
    {
        return 'gallery';
    }

    public function normalize(mixed $input, FieldDefinition $field, FieldContext $context): mixed
    {
        if ($input === null || $input === '') {
            return [];
        }
        if (is_string($input)) {
            $input = preg_split('/[\s,]+/u', self::string($input), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        if (!is_array($input)) {
            throw ValidationException::single('', 'validation.media.reference');
        }
        $uuids = [];
        foreach ($input as $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            if (!is_string($value) || preg_match(self::UUID, strtolower($value)) !== 1) {
                throw ValidationException::single('', 'validation.media.reference');
            }
            $uuids[strtolower($value)] = true;
        }
        $uuids = array_keys($uuids);
        if (count($uuids) > self::intConfig($field->config, 'max', self::DEFAULT_MAX)) {
            throw ValidationException::single('', 'validation.content.too_many');
        }
        if (!$this->lookup->allUsable($uuids, [FileType::IMAGE])) {
            throw ValidationException::single('', 'validation.media.reference');
        }

        return $uuids;
    }

    public function indexValues(mixed $value, FieldDefinition $field): array
    {
        return is_array($value) ? array_values(array_map(static fn(mixed $v): IndexValue => IndexValue::reference(is_string($v) ? $v : ''), $value)) : [];
    }

    public function validateConfig(array $config): array
    {
        $errors = [];
        self::checkInt($config, 'max', 1, 100, $errors);

        return $errors;
    }
}
