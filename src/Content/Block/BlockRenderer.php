<?php

declare(strict_types=1);

namespace Cms\Content\Block;

use Psr\Log\LoggerInterface;
use Twig\Environment;
use Twig\Markup;

/**
 * Renders stored blocks to HTML with each block type's template. Templates
 * receive `block` (the stored block), `attrs`, `inner` (rendered children,
 * safe HTML) and `language`. Unknown block types are skipped and logged, so
 * removing an extension never breaks a page.
 *
 * @internal
 */
final readonly class BlockRenderer
{
    private const int MAX_REUSABLE_DEPTH = 3;

    public function __construct(
        private BlockTypeRegistry $types,
        private Environment $twig,
        private ReusableBlockSource $reusable,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param array<mixed> $blocks stored blocks
     */
    public function render(array $blocks, string $language, bool $preview = false): string
    {
        return $this->renderList($blocks, $language, $preview, []);
    }

    /**
     * @param array<mixed> $blocks
     * @param list<string> $trail reusable block UUIDs being rendered, to stop cycles
     */
    private function renderList(array $blocks, string $language, bool $preview, array $trail): string
    {
        $html = '';
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $name = is_string($block['type'] ?? null) ? $block['type'] : '';
            if (!$this->types->has($name)) {
                $this->logger->warning('Skipped a block of unknown type.', ['type' => $name]);

                continue;
            }
            $children = is_array($block['children'] ?? null) ? $block['children'] : [];
            $inner = $this->renderList($children, $language, $preview, $trail);
            $attrs = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
            if ($name === 'reusable_block') {
                $inner = $this->renderReusable($attrs, $language, $preview, $trail);
                if ($inner === '') {
                    continue;
                }
            }
            $html .= $this->twig->render($this->types->get($name)->template(), [
                'block' => $block,
                'attrs' => $attrs,
                'inner' => new Markup($inner, 'UTF-8'),
                'language' => $language,
                'preview' => $preview,
            ]);
        }

        return $html;
    }

    /**
     * @param array<mixed> $attrs
     * @param list<string> $trail
     */
    private function renderReusable(array $attrs, string $language, bool $preview, array $trail): string
    {
        $uuid = is_array($attrs['ref'] ?? null) && is_string($attrs['ref'][0] ?? null) ? $attrs['ref'][0] : null;
        if ($uuid === null || in_array($uuid, $trail, true) || count($trail) >= self::MAX_REUSABLE_DEPTH) {
            return '';
        }
        $blocks = $this->reusable->blocks($uuid, $preview);

        return $blocks === null ? '' : $this->renderList($blocks, $language, $preview, [...$trail, $uuid]);
    }
}
