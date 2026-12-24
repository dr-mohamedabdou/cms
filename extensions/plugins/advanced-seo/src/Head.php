<?php

declare(strict_types=1);

namespace CmsAdvancedSeo;

use Cms\Extension\Api\PluginContext;
use CmsAdvancedSeo\Blocks\FaqBlock;

/**
 * What the module adds to public pages (ADR-041): canonical addresses
 * (seo.head), the sitemap without pages whose canonical address is
 * elsewhere (sitemap.entries), FAQPage structured data and the search
 * engines' verification codes (theme.head).
 */
final class Head
{
    /** Search engines whose verification codes are kept, with their meta tag names. */
    public const array VERIFICATION = ['google' => 'google-site-verification', 'bing' => 'msvalidate.01', 'yandex' => 'yandex-verification'];
    public const string CODE = '/^[A-Za-z0-9_-]{1,100}$/D';
    private const int MAX_QUESTIONS = 50;

    /**
     * Filter seo.head: a mapped item's canonical address.
     *
     * @param array<string, mixed> $head
     * @param array{uuid: string, type: string, language: string, url: string} $item
     *
     * @return array<string, mixed>
     */
    public function head(array $head, PluginContext $context, array $item): array
    {
        $canonicals = new Canonicals($context);
        $mapping = $canonicals->forItem($item['uuid']);
        $address = $mapping === null ? null : $canonicals->address($mapping);
        if ($address !== null) {
            $head['canonical'] = $address;
        }

        return $head;
    }

    /**
     * Filter sitemap.exclude: pages whose canonical address is elsewhere
     * leave the sitemaps, while that address is valid.
     *
     * @param list<string> $excluded
     *
     * @return list<string>
     */
    public function sitemap(array $excluded, PluginContext $context): array
    {
        $canonicals = new Canonicals($context);
        foreach ($canonicals->all() as $mapping) {
            if ($canonicals->address($mapping) !== null) {
                $excluded[] = $mapping['item'];
            }
        }

        return $excluded;
    }

    /**
     * Filter seo.structured_data: the page's FAQ blocks as one FAQPage.
     *
     * @param list<array<string, mixed>> $nodes
     * @param array{uuid: string, type: string, language: string, url: string} $item
     *
     * @return list<array<string, mixed>>
     */
    public function structuredData(array $nodes, PluginContext $context, array $item): array
    {
        $live = $context->content()->live($item['uuid']);
        $questions = [];
        self::questions(is_array($live['blocks'] ?? null) ? $live['blocks'] : [], $questions);
        if ($questions === []) {
            return $nodes;
        }
        $nodes[] = [
            '@type' => 'FAQPage',
            'url' => $item['url'],
            'inLanguage' => $item['language'],
            'mainEntity' => array_map(static fn(array $faq): array => [
                '@type' => 'Question',
                'name' => $faq['question'],
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $faq['answer']],
            ], array_slice($questions, 0, self::MAX_QUESTIONS)),
        ];

        return $nodes;
    }

    /**
     * Hook theme.head: the verification codes, on every page (search
     * engines look for them on the home page).
     *
     * @param array<string, mixed> $vars
     */
    public function verification(array $vars, PluginContext $context): string
    {
        $html = '';
        foreach (self::VERIFICATION as $engine => $name) {
            $code = $context->settings()->get('verify_' . $engine);
            if (is_string($code) && preg_match(self::CODE, $code) === 1) {
                $html .= '<meta name="' . $name . '" content="' . htmlspecialchars($code, ENT_QUOTES | ENT_HTML5, 'UTF-8') . "\">\n";
            }
        }

        return $html;
    }

    /**
     * @param array<mixed> $blocks
     * @param list<array{question: string, answer: string}> $questions
     */
    private static function questions(array $blocks, array &$questions): void
    {
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $attrs = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
            if (($block['type'] ?? null) === FaqBlock::NAME && is_string($attrs['question'] ?? null) && is_string($attrs['answer'] ?? null)) {
                $question = trim($attrs['question']);
                $answer = trim(Checks::plain($attrs['answer']));
                if ($question !== '' && $answer !== '') {
                    $questions[] = ['question' => $question, 'answer' => $answer];
                }
            }
            if (is_array($block['children'] ?? null)) {
                self::questions($block['children'], $questions);
            }
        }
    }
}
