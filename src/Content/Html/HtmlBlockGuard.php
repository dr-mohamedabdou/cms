<?php

declare(strict_types=1);

namespace Cms\Content\Html;

use Cms\Content\Block\Type\HtmlBlock;
use Cms\Content\ContentPermissions;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Auth\AuthorizerInterface;

/**
 * Only holders of `content.html_raw` may add or change `html` blocks
 * (ADR-032). Anyone who may edit the item can keep, move or remove the ones
 * already there: every `html` block in the new tree must match one in the
 * old tree, counted, so one block cannot be duplicated either. The services
 * call this, so the admin, the content API and plugins meet the same rule.
 *
 * @internal
 */
final readonly class HtmlBlockGuard
{
    public function __construct(private AuthorizerInterface $authorizer) {}

    /**
     * @param array<mixed> $before stored blocks
     * @param array<mixed> $after normalized new blocks
     *
     * @throws AuthorizationException
     */
    public function assertAllowed(array $before, array $after): void
    {
        $added = self::htmlOf($after);
        if ($added === [] || $this->authorizer->isAllowed(ContentPermissions::HTML_RAW)) {
            return;
        }
        $kept = self::htmlOf($before);
        foreach ($added as $html) {
            $index = array_search($html, $kept, true);
            if ($index === false) {
                throw new AuthorizationException(ContentPermissions::HTML_RAW);
            }
            unset($kept[$index]);
        }
    }

    /**
     * Whether a block list holds an html block at any depth.
     *
     * @param array<mixed> $blocks
     */
    public static function contains(array $blocks): bool
    {
        return self::htmlOf($blocks) !== [];
    }

    /**
     * @param array<mixed> $blocks
     *
     * @return list<string>
     */
    private static function htmlOf(array $blocks): array
    {
        $html = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            if (($block['type'] ?? null) === HtmlBlock::NAME) {
                $attrs = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
                $html[] = is_string($attrs['html'] ?? null) ? $attrs['html'] : '';
            }
            if (is_array($block['children'] ?? null)) {
                array_push($html, ...self::htmlOf($block['children']));
            }
        }

        return $html;
    }
}
