<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Content;

use Cms\Api\Content\ContentGateway;
use Cms\Content\Taxonomy\TermService;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Validation\ValidationException;
use Cms\Extension\Runtime\Services\ContentAccessService;
use Cms\Theme\PublicContent;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * ADR-040: a taxonomy's terms for plugins, and filtering a plugin query by
 * terms, for the documents module's categories.
 */
#[CoversClass(PublicContent::class)]
#[CoversClass(ContentGateway::class)]
#[CoversClass(ContentAccessService::class)]
final class PluginTermsTest extends ContentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs($this->createUser('editor@example.test', ['editor']));
    }

    public function testTermsComeInTreeOrder(): void
    {
        $terms = $this->service(TermService::class);
        $policies = $terms->create('category', 'en', ['name' => 'Policies', 'slug' => 'policies']);
        $terms->create('category', 'en', ['name' => 'Human resources', 'slug' => 'hr', 'parent' => $policies->uuid]);
        $terms->create('category', 'en', ['name' => 'Annual reports', 'slug' => 'reports']);
        $terms->create('category', 'ar', ['name' => 'سياسات', 'slug' => 'siyasat']);
        $access = new ContentAccessService('tester', true, false, $this->app);

        $list = $access->terms('category', 'en');
        self::assertSame([['Annual reports', 0, null], ['Policies', 0, null], ['Human resources', 1, $policies->uuid]], array_map(static fn(array $t): array => [$t['name'], $t['depth'], $t['parent']], $list));
        self::assertSame(['uuid', 'name', 'slug', 'parent', 'depth'], array_keys($list[0]));
        self::assertSame(['سياسات'], array_column($access->terms('category', 'ar'), 'name'));
        self::assertSame([], $access->terms('missing', 'en'));
        self::assertSame([], $access->terms('tag', 'en'));
    }

    public function testAQueryFiltersByTerms(): void
    {
        $terms = $this->service(TermService::class);
        $policies = $terms->create('category', 'en', ['name' => 'Policies', 'slug' => 'policies']);
        $hr = $terms->create('category', 'en', ['name' => 'Human resources', 'slug' => 'hr', 'parent' => $policies->uuid]);
        $reports = $terms->create('category', 'en', ['name' => 'Reports', 'slug' => 'reports']);
        $tag = $terms->create('tag', 'en', ['name' => 'Finance', 'slug' => 'finance']);
        $arabic = $terms->create('category', 'ar', ['name' => 'سياسات', 'slug' => 'siyasat']);
        $this->post('Leave policy', ['category' => [$hr->uuid], 'tag' => [$tag->uuid]]);
        $this->post('Code of conduct', ['category' => [$policies->uuid]]);
        $this->post('Annual report', ['category' => [$reports->uuid], 'tag' => [$tag->uuid]]);
        $this->post('Uncategorised');
        $this->content()->create('post', 'en', ['title' => 'Draft policy', 'terms' => ['category' => [$policies->uuid]]]);
        $access = new ContentAccessService('tester', true, false, $this->app);

        self::assertSame(['Code of conduct'], self::titles($access, ['taxonomy:category' => $policies->uuid]), 'One term; the draft is left out.');
        self::assertSame(['Code of conduct', 'Leave policy'], self::titles($access, ['taxonomy:category' => [$policies->uuid, strtoupper($hr->uuid)]]), 'Any of a list.');
        self::assertSame(['Annual report', 'Leave policy'], self::titles($access, ['taxonomy:category' => [$reports->uuid, $hr->uuid], 'taxonomy:tag' => $tag->uuid]), 'Taxonomies combine with AND.');
        self::assertSame(['Annual report'], self::titles($access, ['taxonomy:category' => [$reports->uuid, $policies->uuid], 'taxonomy:tag' => $tag->uuid]));
        self::assertSame(['Leave policy'], self::titles($access, ['taxonomy:category' => $hr->uuid]), 'A parent term does not include its children by itself.');

        foreach ([
            'unknown taxonomy' => ['post', ['taxonomy:missing' => $policies->uuid]],
            'taxonomy of another type' => ['page', ['taxonomy:category' => $policies->uuid]],
            'term of another taxonomy' => ['post', ['taxonomy:category' => $tag->uuid]],
            'term of another language' => ['post', ['taxonomy:category' => $arabic->uuid]],
            'unknown term' => ['post', ['taxonomy:category' => '01890000-0000-7000-8000-000000000000']],
            'not a UUID' => ['post', ['taxonomy:category' => 'policies']],
            'not a string' => ['post', ['taxonomy:category' => [42]]],
            'empty list' => ['post', ['taxonomy:category' => []]],
            'too many terms' => ['post', ['taxonomy:category' => array_fill(0, 51, $policies->uuid)]],
        ] as $case => [$type, $where]) {
            try {
                $access->query($type, 'en', $where);
                self::fail($case . ' was accepted.');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('where.' . array_key_first($where), $e->errors, $case);
            }
        }
    }

    /**
     * @param array<string, list<string>> $terms
     */
    private function post(string $title, array $terms = []): void
    {
        $item = $this->content()->create('post', 'en', ['title' => $title, 'terms' => $terms]);
        $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
    }

    /**
     * @param array<string, mixed> $where
     *
     * @return list<mixed>
     */
    private static function titles(ContentAccessService $access, array $where): array
    {
        return array_column($access->query('post', 'en', $where, 'title', 10)['items'], 'title');
    }
}
