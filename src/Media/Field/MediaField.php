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
 * One media item, stored as its UUID (rule 4). Config: `kinds` (image,
 * document, audio, video; default all). Only public items are accepted
 * (ADR-026).
 */
final class MediaField extends AbstractFieldType
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public function __construct(private readonly MediaLookup $lookup) {}

    public function name(): string
    {
        return 'media';
    }

    public function normalize(mixed $input, FieldDefinition $field, FieldContext $context): mixed
    {
        if (is_array($input) && array_is_list($input) && count($input) <= 1) {
            $input = $input[0] ?? null;
        }
        $uuid = strtolower(self::string($input));
        if ($uuid === '') {
            return null;
        }
        if (preg_match(self::UUID, $uuid) !== 1 || !$this->lookup->allUsable([$uuid], self::kinds($field->config))) {
            throw ValidationException::single('', 'validation.media.reference');
        }

        return $uuid;
    }

    public function indexValues(mixed $value, FieldDefinition $field): array
    {
        return is_string($value) ? [IndexValue::reference($value)] : [];
    }

    public function validateConfig(array $config): array
    {
        return self::checkKinds($config);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return list<string>
     */
    public static function kinds(array $config): array
    {
        $kinds = [];
        foreach (is_array($config['kinds'] ?? null) ? $config['kinds'] : [] as $kind) {
            if (is_string($kind) && in_array($kind, FileType::KINDS, true)) {
                $kinds[] = $kind;
            }
        }

        return $kinds === [] ? FileType::KINDS : $kinds;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, string>
     */
    public static function checkKinds(array $config): array
    {
        if (!array_key_exists('kinds', $config)) {
            return [];
        }
        $kinds = $config['kinds'];
        if (!is_array($kinds) || $kinds === [] || !array_is_list($kinds)) {
            return ['kinds' => 'validation.media.kinds'];
        }
        foreach ($kinds as $kind) {
            if (!is_string($kind) || !in_array($kind, FileType::KINDS, true)) {
                return ['kinds' => 'validation.media.kinds'];
            }
        }

        return [];
    }
}
