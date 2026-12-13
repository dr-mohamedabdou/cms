<?php

declare(strict_types=1);

namespace Cms\Content\Pattern;

use Cms\Content\Block\BlockTreeNormalizer;
use Cms\Content\Block\BlockTypeRegistry;
use Cms\Content\ContentPermissions;
use Cms\Content\Html\HtmlBlockGuard;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Foundation\Application;

/**
 * The block patterns that can be inserted into content (ADR-032). Each
 * pattern is validated as the blocks of a save would be; one that fails is
 * left out. A pattern is offered where all its top-level blocks may go, and
 * one holding an HTML block only to users who may add HTML blocks.
 *
 * Inserting copies the blocks: later changes to the source do not reach
 * content they were inserted into.
 */
final class PatternLibrary
{
    public const int MAX_PATTERNS = 200;

    /** @var array<string, list<BlockPattern>> language => valid patterns */
    private array $cache = [];

    public function __construct(
        private readonly Application $app,
        private readonly BlockTreeNormalizer $normalizer,
        private readonly BlockTypeRegistry $types,
        private readonly AuthorizerInterface $authorizer,
    ) {}

    /**
     * Every valid pattern for this language, whoever is asking.
     *
     * @return list<BlockPattern>
     */
    public function all(string $language): array
    {
        if (isset($this->cache[$language])) {
            return $this->cache[$language];
        }
        $utc = new \DateTimeZone('UTC');
        $patterns = [];
        foreach ($this->app->providersImplementing(PatternProviderInterface::class) as $provider) {
            foreach ($provider->patterns($this->app, $language) as $pattern) {
                if (isset($patterns[$pattern->id]) || count($patterns) >= self::MAX_PATTERNS || $pattern->blocks === []) {
                    continue;
                }
                try {
                    $blocks = $this->normalizer->normalize($pattern->blocks, $language, $utc);
                } catch (ValidationException) {
                    continue;
                }
                if ($blocks !== []) {
                    $patterns[$pattern->id] = $pattern->withBlocks($blocks);
                }
            }
        }

        return $this->cache[$language] = array_values($patterns);
    }

    /**
     * The patterns the current user may insert into the children of a block
     * of type $parent (null: the top level).
     *
     * @return list<BlockPattern>
     */
    public function available(string $language, ?string $parent): array
    {
        $allowed = $this->types->allowedIn($parent);
        $html = $this->authorizer->isAllowed(ContentPermissions::HTML_RAW);

        return array_values(array_filter($this->all($language), static function (BlockPattern $pattern) use ($allowed, $html): bool {
            foreach ($pattern->blocks as $block) {
                if (!in_array($block['type'] ?? null, $allowed, true)) {
                    return false;
                }
            }

            return $html || !HtmlBlockGuard::contains($pattern->blocks);
        }));
    }

    public function find(string $id, string $language, ?string $parent): ?BlockPattern
    {
        foreach ($this->available($language, $parent) as $pattern) {
            if ($pattern->id === $id) {
                return $pattern;
            }
        }

        return null;
    }
}
